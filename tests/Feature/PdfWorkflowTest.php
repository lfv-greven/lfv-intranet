<?php

namespace Tests\Feature;

use App\Enums\ExpenseStatus;
use App\External\Gotenberg;
use App\Http\Controllers\DepartmentController;
use App\Jobs\SendExpenseToAccounting;
use App\Models\Expense;
use App\Models\User;
use App\Notifications\Expense\NotifyUserAboutApproval;
use App\Services\ExpenseReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use RuntimeException;
use Tests\TestCase;

class PdfWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.7\nTest PDF\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Notification::fake();
        config(['datev.uploadmail_to' => 'accounting@example.test', 'mail.default' => 'log']);
        Http::preventStrayRequests();
        Vite::shouldReceive('content')->andReturn('@page { size: A4; }');
        config(['services.gotenberg.url' => 'http://gotenberg.test', 'services.gotenberg.username' => null, 'services.gotenberg.password' => null]);
    }

    public function test_approval_sends_the_stored_merged_pdf_and_notifies_the_member(): void
    {
        $expense = $this->expense();
        $merged = "%PDF-1.7\nMerged\n%%EOF\n";
        Http::fakeSequence()->push(self::PDF, 200, ['Content-Type' => 'application/pdf'])
            ->push($merged, 200, ['Content-Type' => 'application/pdf']);

        SendExpenseToAccounting::dispatchSync($expense);

        $this->assertSame('expenses/'.$expense->id.'.pdf', $expense->refresh()->expense_report_filename);
        $this->assertSame($merged, Storage::get($expense->expense_report_filename));
        $this->assertSame(ExpenseStatus::APPROVED, $expense->status);
        Notification::assertSentTo($expense->user, NotifyUserAboutApproval::class);
        SendExpenseToAccounting::dispatchSync($expense);
        $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('accounting@example.test', $mail->getTo()[0]->getAddress());
        $this->assertCount(1, $mail->getAttachments());
        $attachment = $mail->getAttachments()[0];
        $this->assertSame($expense->id.'.pdf', $attachment->getFilename());
        $this->assertSame('application/pdf', $attachment->getMediaType().'/'.$attachment->getMediaSubtype());
        $this->assertSame($merged, $attachment->getBody());
        Http::assertSentCount(2);
    }

    public function test_cancelled_accounting_mail_does_not_confirm_reimbursement(): void
    {
        $expense = $this->expense();
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);
        Event::listen(MessageSending::class, fn () => false);

        SendExpenseToAccounting::dispatchSync($expense);
        $this->assertSame(ExpenseStatus::VERIFY_DELIVERY, $expense->refresh()->status);
        $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
        Notification::assertNothingSent();
    }

    public function test_image_receipt_is_embedded_without_a_merge_request(): void
    {
        $expense = $this->expense();
        $image = UploadedFile::fake()->image('receipt.png')->get();
        Storage::put($expense->receipt_filename, $image);
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);

        app(ExpenseReportService::class)->generate($expense);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'data:image/png;base64,'.base64_encode($image)));
        Http::assertSentCount(1);
        $this->assertNotNull($expense->refresh()->expense_report_filename);
    }

    public function test_failed_merge_does_not_overwrite_report_or_send_accounting_mail(): void
    {
        $expense = $this->expense();
        $filename = 'expenses/'.$expense->id.'.pdf';
        Storage::put($filename, 'previous report');
        Http::fakeSequence()->push(self::PDF, 200, ['Content-Type' => 'application/pdf'])->push('PRIVATE DATA', 400);

        try {
            SendExpenseToAccounting::dispatchSync($expense);
            $this->fail('Failed merge must stop accounting.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
            $this->assertNull($expense->refresh()->expense_report_filename);
            $this->assertSame('previous report', Storage::get($filename));
            $this->assertSame(ExpenseStatus::FAILED, $expense->status);
            $this->assertSame(self::PDF, Storage::get($expense->receipt_filename));
            $this->assertTrue(Expense::open()->whereKey($expense->id)->exists());
            $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
            Notification::assertNothingSent();
        }
    }

    public function test_damaged_image_in_storage_cannot_be_approved(): void
    {
        $expense = $this->expense();
        Storage::put($expense->receipt_filename, substr(UploadedFile::fake()->image('receipt.png')->get(), 0, 32));

        try {
            SendExpenseToAccounting::dispatchSync($expense);
            $this->fail('A damaged receipt must stop accounting.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unreadable', $exception->getMessage());
            $this->assertSame(ExpenseStatus::FAILED, $expense->refresh()->status);
            Http::assertNothingSent();
            $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
            Notification::assertNothingSent();
        }
    }

    public function test_missing_or_unsupported_receipt_stops_before_rendering(): void
    {
        $expense = $this->expense();
        Storage::put($expense->receipt_filename, 'plain text');

        try {
            app(ExpenseReportService::class)->generate($expense);
            $this->fail('Unsupported receipt must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unsupported', $exception->getMessage());
            Http::assertNothingSent();
            $this->assertNull($expense->refresh()->expense_report_filename);
        }
    }

    public function test_storage_failure_does_not_mark_the_report_as_generated(): void
    {
        $expense = $this->expense();
        Storage::shouldReceive('get')->once()->andReturn(self::PDF);
        Storage::shouldReceive('put')->once()->andReturn(false);
        Http::fake(['*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);

        try {
            SendExpenseToAccounting::dispatchSync($expense);
            $this->fail('Failed storage must stop generation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Expense PDF could not be stored.', $exception->getMessage());
            $this->assertNull($expense->refresh()->expense_report_filename);
            $this->assertSame(ExpenseStatus::FAILED, $expense->status);
            $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
            Notification::assertNothingSent();
        }
    }

    public function test_team_pdf_uploads_logo_and_caches_only_successful_results(): void
    {
        Http::fakeSequence()->push('error', 503)->push(self::PDF, 200, ['Content-Type' => 'application/pdf']);
        $controller = new DepartmentController;
        $gotenberg = app(Gotenberg::class);

        try {
            $controller->teamDescriptions($gotenberg);
            $this->fail('Failed conversion must not be cached.');
        } catch (RuntimeException) {
            $this->assertFalse(Cache::has('pdf:team-descriptions:v9'));
        }

        $this->assertSame(self::PDF, $controller->teamDescriptions($gotenberg)->getContent());
        $this->assertSame(self::PDF, $controller->teamDescriptions($gotenberg)->getContent());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasFile('files', file_get_contents(resource_path('images/logo/logo.svg')), 'logo.svg'));
    }

    private function expense(): Expense
    {
        $expense = Expense::withoutEvents(fn () => Expense::forceCreate([
            'status' => ExpenseStatus::PROCESSING,
            'iban' => 'DE89370400440532013000',
            'user_id' => User::factory()->create()->id,
            'reason' => 'Testbeleg',
            'receipt_filename' => 'expenses/receipt.pdf',
        ]));
        Storage::put($expense->receipt_filename, self::PDF);

        return $expense;
    }
}
