<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseReceiptController extends Controller
{
    public function __invoke(Request $request, Expense $expense): StreamedResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $path = $expense->receipt_filename;
        abort_unless(Storage::fileExists($path), 404);

        $mime = Storage::mimeType($path);
        $inline = in_array($mime, Expense::RECEIPT_MIME_TYPES, true);

        return Storage::response($path, headers: [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], disposition: $inline ? 'inline' : 'attachment');
    }
}
