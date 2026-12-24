<?php

namespace Tests\Feature;

use App\Enums\ExpenseStatus;
use App\External\Gotenberg;
use App\Http\Controllers\DepartmentController;
use App\Jobs\SendExpenseToAccounting;
use App\Models\Department;
use App\Models\Expense;
use App\Models\User;
use App\Services\ExpenseReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class GotenbergIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = getenv('GOTENBERG_TEST_URL') ?: '';
        if ($this->url === '') {
            $this->markTestSkipped('Set GOTENBERG_TEST_URL to an isolated Gotenberg 9 instance.');
        }
        config(['services.gotenberg.url' => $this->url, 'services.gotenberg.username' => null, 'services.gotenberg.password' => null]);
        Storage::fake();
    }

    public function test_real_conversion_merge_and_application_templates(): void
    {
        $client = app(Gotenberg::class);
        $this->assertStringStartsWith('9.', Http::get($this->url.'/version')->throw()->body());
        $cover = $client->htmlToPdf('<html lang="de"><h1>Deckblatt Eins</h1><h1 style="break-before:page">Deckblatt Zwei</h1></html>');
        $receipt = $client->htmlToPdf('<html lang="de"><h1>Beleg Drei</h1></html>');
        $merged = $client->merge([$cover, $receipt]);
        $info = Http::attach('files', $merged, 'report.pdf')->post($this->url.'/forms/pdf/info')->throw()->json();
        $this->assertSame(3, $info['report.pdf']['pages']);

        $coverInfo = Http::attach('files', $cover, 'cover.pdf')->post($this->url.'/forms/pdf/info')->throw()->json();
        $this->assertTrue($coverInfo['cover.pdf']['tagged']);

        Department::create(['name' => 'Werkstatt', 'description' => '<p>Wartung unserer Flugzeuge und Unterstützung der Mitglieder.</p>', 'max_members' => 10]);
        $teamPdf = (new DepartmentController)->teamDescriptions($client)->getContent();
        $this->assertStringStartsWith('%PDF-', $teamPdf);

        $expense = Expense::withoutEvents(fn () => Expense::create([
            'user_id' => User::factory()->create(['firstname' => 'Erika', 'lastname' => 'Musterfrau'])->id,
            'reason' => 'Material für die Werkstatt',
            'receipt_filename' => 'expenses/receipt.pdf',
        ]));
        Storage::put($expense->receipt_filename, $receipt);
        app(ExpenseReportService::class)->generate($expense);
        $expensePdf = Storage::get($expense->refresh()->expense_report_filename);
        $expenseInfo = Http::attach('files', $expensePdf, 'expense.pdf')->post($this->url.'/forms/pdf/info')->throw()->json();
        $this->assertSame(2, $expenseInfo['expense.pdf']['pages']);

        $directory = storage_path('framework/testing/gotenberg');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/merged.pdf', $merged);
        File::put($directory.'/teams.pdf', $teamPdf);
        File::put($directory.'/expense.pdf', $expensePdf);

        $image = imagecreatetruecolor(600, 300);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagestring($image, 5, 30, 40, 'Testbeleg: Werkstattmaterial 42,00 EUR', imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        Storage::put($expense->receipt_filename, ob_get_clean());
        app(ExpenseReportService::class)->generate($expense);
        $imagePdf = Storage::get($expense->refresh()->expense_report_filename);
        $imageInfo = Http::attach('files', $imagePdf, 'image.pdf')->post($this->url.'/forms/pdf/info')->throw()->json();
        $this->assertSame(2, $imageInfo['image.pdf']['pages']);
        File::put($directory.'/expense-image.pdf', $imagePdf);
    }

    public function test_signed_receipt_stays_unapproved_and_the_original_is_preserved(): void
    {
        Notification::fake();
        config(['datev.uploadmail_to' => 'accounting@example.test']);
        $receipt = app(Gotenberg::class)->htmlToPdf('<p>Testbeleg</p>');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'Test'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 1);
        openssl_pkcs12_export($certificate, $p12, $key, 'test');
        $signed = Http::attach('files', $receipt, 'receipt.pdf')
            ->attach('files', $p12, 'test.p12')
            ->post($this->url.'/forms/pdf/sign', ['certificate' => 'test.p12', 'certificatePassword' => 'test'])
            ->throw()->body();

        $expense = Expense::withoutEvents(fn () => Expense::create([
            'user_id' => User::factory()->create()->id,
            'reason' => 'Signierter Beleg',
            'receipt_filename' => 'expenses/signed.pdf',
        ]));
        Storage::put($expense->receipt_filename, $signed);
        try {
            $expense->status = ExpenseStatus::PROCESSING;
            $expense->save();
            SendExpenseToAccounting::dispatchSync($expense);
            $this->fail('Signed PDF must not be rewritten.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
        }

        $this->assertSame(ExpenseStatus::FAILED, $expense->refresh()->status);
        $this->assertNull($expense->expense_report_filename);
        $this->assertSame($signed, Storage::get($expense->receipt_filename));
        $this->assertEmpty(Mail::mailer('array')->getSymfonyTransport()->messages());
        Notification::assertNothingSent();
    }

    public function test_missing_asset_is_rejected_by_chromium(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 409');
        app(Gotenberg::class)->htmlToPdf('<img src="missing.png">');
    }
}
