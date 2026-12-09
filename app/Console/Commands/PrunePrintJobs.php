<?php

namespace App\Console\Commands;

use App\Services\PrintJobService;
use Illuminate\Console\Command;

class PrunePrintJobs extends Command
{
    protected $signature = 'print-jobs:prune {--days=7 : Delete printed/failed jobs older than this many days}';

    protected $description = 'Delete old printed/failed print jobs to free disk';

    public function handle(PrintJobService $printJobs): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = $printJobs->pruneOlderThanDays($days);
        $this->info("Deleted {$deleted} print job(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
