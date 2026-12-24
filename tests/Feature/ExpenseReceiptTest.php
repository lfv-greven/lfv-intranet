<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\User;
use App\Services\ExpenseReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_transparent_receipts_print_on_white_and_keep_the_original(): void
    {
        config(['filesystems.default' => 'receipt-test', 'services.gotenberg' => ['url' => 'http://gotenberg.test']]);
        Storage::fake();
        Vite::shouldReceive('content')->andReturn('');
        Http::fake(['*' => Http::response("%PDF-1.7\n%%EOF", 200, ['Content-Type' => 'application/pdf'])]);

        $image = imagecreatetruecolor(2000, 1000);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 500, 250, 1500, 750, imagecolorallocate($image, 0, 0, 0));

        foreach (['png', 'webp'] as $format) {
            ob_start();
            ('image'.$format)($image);
            $original = ob_get_clean();
            $filename = "expenses/receipt.{$format}";
            Storage::put($filename, $original);
            $expense = Expense::withoutEvents(fn () => Expense::create([
                'user_id' => User::factory()->create()->id,
                'reason' => 'Material',
                'receipt_filename' => $filename,
            ]));

            app(ExpenseReportService::class)->generate($expense);

            $this->assertSame($filename, $expense->refresh()->receipt_filename);
            $this->assertSame($original, Storage::get($filename));
            $data = Str::between(Http::recorded()->last()[0]->body(), 'data:image/jpeg;base64,', '"');
            $print = imagecreatefromstring(base64_decode($data));
            $this->assertSame([1600, 800], [imagesx($print), imagesy($print)]);
            $this->assertSame(0xFFFFFF, imagecolorat($print, 10, 10));
            $this->assertSame(0, imagecolorat($print, 800, 400));
        }
    }
}
