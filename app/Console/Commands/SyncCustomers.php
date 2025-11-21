<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\CustomerSyncService;

class SyncCustomers extends Command
{
    protected $signature = 'sync:customers';
    protected $description = 'Sync customers and contacts from Orderwise ERP to Capsule CRM';

    protected CustomerSyncService $syncService;

    public function __construct(CustomerSyncService $syncService)
    {
        parent::__construct();
        $this->syncService = $syncService;
    }

    public function handle()
    {
        $this->info('Starting customer sync...');
        $this->syncService->syncCustomers();
        $this->info('Customer sync completed.');
    }
}
