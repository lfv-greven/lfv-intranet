<?php

namespace App\Jobs;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Services\ExpenseReportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendExpenseToAccounting implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT = 120;

    public int $tries = 3;

    public int $timeout = self::TIMEOUT;

    public array $backoff = [10, 30];

    public function __construct(public Expense $expense) {}

    public function handle(ExpenseReportService $reports): void
    {
        $expense = $this->expense;
        if ($expense->status !== ExpenseStatus::PROCESSING) {
            return;
        }

        $pdf = $reports->generate($expense);
        $body = "Erstattung ID: {$expense->id}\nFür: {$expense->user->name}";

        // Commit before SMTP so a worker restart cannot repeat an uncertain delivery.
        if (! Expense::whereKey($expense->id)->where('status', ExpenseStatus::PROCESSING)
            ->update(['status' => ExpenseStatus::VERIFY_DELIVERY])) {
            return;
        }

        try {
            $sent = Mail::mailer(app()->isProduction() ? 'allinkl' : 'array')
                ->raw($body, function (Message $message) use ($expense, $pdf) {
                    $message->subject('Erstattung')
                        ->to(config('datev.uploadmail_to'))
                        ->attachData($pdf, basename($expense->expense_report_filename), ['mime' => 'application/pdf']);
                });

            if (! $sent) {
                throw new RuntimeException('Accounting mail was not sent.');
            }

            $expense->confirmDelivery();
        } catch (Throwable $exception) {
            $this->fail($exception);
        }
    }

    public function failed(): void
    {
        Expense::whereKey($this->expense->id)
            ->where('status', ExpenseStatus::PROCESSING)
            ->update(['status' => ExpenseStatus::FAILED]);
    }
}
