<?php

namespace App\Console\Commands;

use App\Services\HomeAnalyticsService;
use Illuminate\Console\Command;

class CacheDataCommand extends Command
{
    protected $signature = 'analytics:cache';
    protected $description = 'Warm cache analytics homepage';

    public function handle(HomeAnalyticsService $analytics): int
    {
        $this->info('Generating analytics cache...');

        $analytics->refresh();

        $this->info('Analytics cache updated!');

        return self::SUCCESS;
    }
}
