<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Tasalio\Laravel\Tasalio;

class E2eJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $id)
    {
    }

    public function handle(): void
    {
        Log::info('e2e job ran', ['id' => $this->id]);
        Tasalio::track('e2e_job_ran', ['id' => $this->id]);
    }
}
