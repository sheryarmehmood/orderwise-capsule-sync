<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\BulkHistoricSalesSyncService;
use Illuminate\Support\Facades\Log;

class BulkHistoricSalesSync extends Command
{
    protected $signature = 'sync:bulk-historic-sales 
                            {--startYear=2023 : The start year for sales calculation}
                            {--endYear=2025 : The end year for sales calculation}';

    protected $description = 'Sync historic (annual) sales values for all customers in bulk (fetch once, calculate per year)';

    public function handle(BulkHistoricSalesSyncService $service)
    {
        $startYear = (int)$this->option('startYear');
        $endYear   = (int)$this->option('endYear');

        Log::info("🚀 Starting bulk historic sales sync for years {$startYear}-{$endYear}...");

        $service->syncAllCustomers($startYear, $endYear);

        Log::info("✅ Bulk historic sales sync completed successfully!");
    }
}
