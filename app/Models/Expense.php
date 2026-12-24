<?php

namespace App\Models;

use App\Enums\ExpenseStatus;
use App\Events\ExpenseCreated;
use App\Jobs\EnrichExpenseWithIban;
use App\Jobs\SendExpenseToAccounting;
use App\Notifications\Expense\NotifyUserAboutApproval;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Expense extends Model
{
    use HasFactory;
    use HasUlids;
    use Prunable;

    public const RECEIPT_MIME_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    protected $fillable = [
        'user_id',
        'reason',
        'receipt_filename',
    ];

    protected $dispatchesEvents = [
        'created' => ExpenseCreated::class,
    ];

    protected static function boot()
    {
        parent::boot();

        static::created(function (Expense $expense) {
            EnrichExpenseWithIban::dispatch($expense);
        });

        static::deleted(function (Expense $expense) {
            Storage::delete($expense->receipt_filename);
            if ($expense->expense_report_filename) {
                Storage::delete($expense->expense_report_filename);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'iban' => 'encrypted',
            'bic' => 'encrypted',
            'status' => ExpenseStatus::class,
        ];
    }

    public function scopeOpen($q)
    {
        $q->whereIn('status', [ExpenseStatus::OPEN, ExpenseStatus::FAILED, ExpenseStatus::VERIFY_DELIVERY]);
    }

    public function prunable()
    {
        return static::where('status', ExpenseStatus::REJECTED);
    }

    public function canApprove(): bool
    {
        return filled($this->iban) && $this->user_id && in_array($this->status, [ExpenseStatus::OPEN, ExpenseStatus::FAILED], true);
    }

    public function queueApproval(): void
    {
        DB::transaction(function () {
            $expense = self::lockForUpdate()->findOrFail($this->id);
            if (! $expense->canApprove()) {
                return;
            }

            $expense->status = ExpenseStatus::PROCESSING;
            $expense->save();
            SendExpenseToAccounting::dispatch($expense)->onConnection('database')->beforeCommit();
        });
    }

    public function canReviewDelivery(): bool
    {
        // Never allow a manual resend while the worker may still be sending.
        return $this->status === ExpenseStatus::VERIFY_DELIVERY
            && $this->updated_at->lte(now()->subSeconds(SendExpenseToAccounting::TIMEOUT));
    }

    public function confirmDelivery(): void
    {
        DB::transaction(function () {
            $expense = self::lockForUpdate()->findOrFail($this->id);
            if ($expense->status !== ExpenseStatus::VERIFY_DELIVERY) {
                return;
            }

            $expense->status = ExpenseStatus::APPROVED;
            $expense->save();
            $expense->user->notify((new NotifyUserAboutApproval($expense))->onConnection('database')->beforeCommit());
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
