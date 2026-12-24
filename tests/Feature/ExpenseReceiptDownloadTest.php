<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\TestCase;

class ExpenseReceiptDownloadTest extends TestCase
{
    use RefreshDatabase;

    private TemporaryDirectory $directory;

    private Expense $expense;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = TemporaryDirectory::make()->deleteWhenDestroyed();
        config(['filesystems.default' => 'receipt-download']);
        Storage::set('receipt-download', Storage::build($this->directory->path()));
        $this->expense = Expense::withoutEvents(fn () => Expense::create([
            'user_id' => User::factory()->create()->id,
            'reason' => 'Material',
            'receipt_filename' => 'expenses/receipt.pdf',
        ]));
    }

    public function test_only_admins_can_open_the_receipt(): void
    {
        $url = route('expenses.receipt', $this->expense);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->expense->user)->get($url)->assertForbidden();
    }

    public function test_admin_can_view_a_local_receipt_without_temporary_urls(): void
    {
        $this->actingAs(User::factory()->create(['roles' => ['Intranet Admin']]));
        $url = route('expenses.receipt', $this->expense);
        $this->assertFalse(Storage::providesTemporaryUrls());
        $this->get($url)->assertNotFound();

        $pdf = "%PDF-1.7\nSynthetic receipt\n%%EOF\n";
        Storage::put($this->expense->receipt_filename, $pdf);
        $this->get('/admin/expenses')->assertOk()->assertSee($url, escape: false);
        $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeaderContains('Content-Disposition', 'inline')
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent($pdf);
    }

    public function test_unsupported_legacy_content_is_never_rendered_inline(): void
    {
        Storage::put($this->expense->receipt_filename, '<html><body>Test</body></html>');
        $this->actingAs(User::factory()->create(['roles' => ['Intranet Admin']]))
            ->get(route('expenses.receipt', $this->expense))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertDownload('receipt.pdf');
    }
}
