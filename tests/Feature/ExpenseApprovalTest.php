<?php

namespace Tests\Feature;

use App\Enums\ExpenseStatus;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Jobs\SendExpenseToAccounting;
use App\Models\Expense;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExpenseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.7\nSynthetic receipt\n%%EOF\n";

    private Expense $expense;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datev.uploadmail_to' => 'accounting@example.test',
            'mail.default' => 'array',
            'services.gotenberg' => ['url' => 'http://gotenberg.test'],
        ]);
        Storage::fake();
        Http::preventStrayRequests();
        $this->expense = Expense::withoutEvents(fn () => Expense::forceCreate([
            'user_id' => User::factory()->create()->id,
            'reason' => 'Material',
            'iban' => 'DE89370400440532013000',
            'receipt_filename' => 'expenses/receipt.pdf',
        ]));
        Storage::put($this->expense->receipt_filename, self::PDF);
    }

    public function test_failed_enqueue_rolls_back_release_and_allows_one_new_attempt(): void
    {
        DB::statement("CREATE TRIGGER unavailable BEFORE INSERT ON jobs BEGIN SELECT RAISE(FAIL, 'queue offline'); END");

        Livewire::actingAs(User::factory()->create(['roles' => ['Intranet Admin']]))
            ->test(ManageExpenses::class)
            ->callAction(TestAction::make('approve')->table($this->expense))
            ->assertNotified('Freigabe konnte nicht gestartet werden. Bitte erneut versuchen.');

        $this->assertSame(ExpenseStatus::OPEN, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        DB::statement('DROP TRIGGER unavailable');

        $this->expense->queueApproval();
        $this->expense->queueApproval();
        $this->assertSame(ExpenseStatus::PROCESSING, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_missing_bank_details_prevent_release_and_rejection_can_be_undone(): void
    {
        $this->expense->iban = null;
        $this->expense->save();
        $this->expense->queueApproval();
        $this->assertSame(ExpenseStatus::OPEN, $this->expense->refresh()->status);

        $table = Livewire::actingAs(User::factory()->create(['roles' => ['Intranet Admin']]))
            ->test(ManageExpenses::class)
            ->assertActionHidden(TestAction::make('approve')->table($this->expense))
            ->callAction(TestAction::make('reject')->table($this->expense));
        $this->assertSame(ExpenseStatus::REJECTED, $this->expense->refresh()->status);
        $table->callAction(TestAction::make('reopen')->table($this->expense));
        $this->assertSame(ExpenseStatus::OPEN, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_pdf_generation_retries_before_mail_and_can_be_restarted_after_failure(): void
    {
        Http::fakeSequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)
            ->push(self::PDF, 200, ['Content-Type' => 'application/pdf'])
            ->push(self::PDF, 200, ['Content-Type' => 'application/pdf']);

        $this->expense->queueApproval();
        $this->work();
        $this->travel(10)->seconds();
        $this->work();
        $this->travel(30)->seconds();
        $this->work();

        $this->assertSame(ExpenseStatus::FAILED, $this->expense->refresh()->status);
        $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 0);

        $this->expense->queueApproval();
        $this->work();
        $this->assertSame(ExpenseStatus::APPROVED, $this->expense->refresh()->status);
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 1);
    }

    public static function failuresAfterMail(): array
    {
        return [
            'approval write' => ["BEFORE UPDATE OF status ON expenses WHEN NEW.status = 'approved'"],
            'member notification enqueue' => ["BEFORE INSERT ON jobs WHEN NEW.payload LIKE '%NotifyUserAboutApproval%'"],
        ];
    }

    #[DataProvider('failuresAfterMail')]
    public function test_failure_after_mail_requires_review_and_only_requeues_the_member_notification(string $condition): void
    {
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);
        $this->expense->queueApproval();
        DB::statement("CREATE TRIGGER unavailable {$condition} BEGIN SELECT RAISE(FAIL, 'db offline'); END");
        $this->work();
        DB::statement('DROP TRIGGER unavailable');

        $this->assertSame(ExpenseStatus::VERIFY_DELIVERY, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertTrue(Expense::open()->whereKey($this->expense->id)->exists());
        $this->assertFalse($this->expense->canReviewDelivery());

        SendExpenseToAccounting::dispatchSync($this->expense);
        $this->expense->queueApproval();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());

        $this->travel(SendExpenseToAccounting::TIMEOUT)->seconds();
        Livewire::actingAs(User::factory()->create(['roles' => ['Intranet Admin']]))
            ->test(ManageExpenses::class)
            ->assertActionHidden(TestAction::make('approve')->table($this->expense))
            ->callAction(TestAction::make('confirm_delivery')->table($this->expense));

        $this->expense->confirmDelivery();
        $this->assertSame(ExpenseStatus::APPROVED, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 1);
        $this->work();
        $this->assertDatabaseCount('jobs', 0);

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertSame(['accounting@example.test', $this->expense->user->email],
            $messages->map(fn ($mail) => $mail->getOriginalMessage()->getTo()[0]->getAddress())->all());
        Http::assertSentCount(2);
    }

    public function test_manual_reopening_needs_the_worker_timeout_and_does_not_send(): void
    {
        $this->expense->status = ExpenseStatus::VERIFY_DELIVERY;
        $this->expense->save();
        $table = Livewire::actingAs(User::factory()->create(['roles' => ['Intranet Admin']]))
            ->test(ManageExpenses::class);
        $table->assertActionHidden(TestAction::make('reopen')->table($this->expense))
            ->assertActionHidden(TestAction::make('confirm_delivery')->table($this->expense));

        $this->travel(SendExpenseToAccounting::TIMEOUT)->seconds();
        $table->callAction(TestAction::make('reopen')->table($this->expense));
        $this->assertSame(ExpenseStatus::OPEN, $this->expense->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    private function work(): void
    {
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
    }
}
