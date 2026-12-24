<?php

namespace App\Jobs;

use Illuminate\Queue\SerializesModels;

class CompressExpenseImage
{
    use SerializesModels;

    public function handle(): void
    {
        // Drain jobs queued before the upgrade without changing the original receipt.
    }
}
