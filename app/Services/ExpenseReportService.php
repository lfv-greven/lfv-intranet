<?php

namespace App\Services;

use App\External\Gotenberg;
use App\Models\Expense;
use App\Rules\ReadableReceipt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;

class ExpenseReportService
{
    public function __construct(private readonly Gotenberg $gotenberg) {}

    public function generate(Expense $expense): string
    {
        $receipt = Storage::get($expense->receipt_filename);
        $mime = ReadableReceipt::mimeType($receipt);

        if (! $mime) {
            throw new RuntimeException('Expense receipt is missing, unreadable or unsupported.');
        }

        $receiptImage = $mime === 'application/pdf' ? null : $this->printImage($receipt, $mime);
        $report = $this->gotenberg->htmlToPdf(view('pdf.expense-report', compact('expense', 'receiptImage'))->render());

        if ($mime === 'application/pdf') {
            $report = $this->gotenberg->merge([$report, $receipt]);
        }

        $filename = 'expenses/'.$expense->id.'.pdf';
        if (! Storage::put($filename, $report)) {
            throw new RuntimeException('Expense PDF could not be stored.');
        }

        $expense->expense_report_filename = $filename;
        $expense->saveQuietly();

        return $report;
    }

    private function printImage(string $receipt, string $mime): string
    {
        [$width, $height] = getimagesizefromstring($receipt);
        if ($width <= 1600 && $height <= 2400) {
            return 'data:'.$mime.';base64,'.base64_encode($receipt);
        }

        // Chromium embeds full-size photos even when CSS scales them to A4.
        $file = tmpfile();
        if (! $file || fwrite($file, $receipt) !== strlen($receipt)) {
            throw new RuntimeException('Could not prepare receipt image.');
        }

        return Image::useImageDriver('gd')
            ->loadFile(stream_get_meta_data($file)['uri'])
            ->fit(Fit::Max, 1600, 2400)
            ->background('#ffffff')
            ->quality(90)
            ->base64();
    }
}
