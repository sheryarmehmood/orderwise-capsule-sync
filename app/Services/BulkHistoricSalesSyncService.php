<?php

namespace App\Services;

use App\Services\Api\OrderwiseApiService;
use App\Services\Api\CapsuleApiService;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Throwable;

class BulkHistoricSalesSyncService
{
    protected OrderwiseApiService $orderwise;
    protected CapsuleApiService $capsule;

    protected array $orderwiseUsers = [];
    protected array $capsuleUsers = [];

    public function __construct(OrderwiseApiService $orderwise, CapsuleApiService $capsule)
    {
        $this->orderwise = $orderwise;
        $this->capsule   = $capsule;
    }

    //Live capusle account miletone mapping
    // protected function mapOrderStatusToMilestoneId(int $orderStatusId): ?int
    // {
    //     // Mapping OrderWise orderStatus IDs to Capsule milestone IDs
    //     $mapping = [
    //         1  => 2093806, // Awaiting despatch → New
    //         2  => 2093807, // Picking note printed but not picked → Qualified
    //         3  => 2093808, // On hold → Meeting
    //         4  => 2093809, // Partially despatched → Proposal
    //         5  => 2093810, // Invoice waiting to be printed → Negotiation
    //         6  => 2093811, // Completed → Contract
    //         7  => 2093813, // Cancelled → Lost
    //         8  => 2093808, // Scheduled → Meeting
    //         9  => 2093809, // Awaiting conversion → Proposal
    //         10 => 2093810, // Paused → Negotiation
    //         11 => 2093807, // Pre-auth pending → Qualified
    //     ];

    //     // Default to “New” milestone if no match
    //     return $mapping[$orderStatusId] ?? 2093806;
    // }


    //Test Account milestone mapping
    protected function mapOrderStatusToMilestoneId(int $orderStatusId): ?int
    {
        $mapping = [
            1  => 2763401,
            2  => 2763402,
            3  => 2763404,
            4  => 2763405,
            5  => 2763406,
            6  => 2763407,
            7  => 2763408,
            8  => 2763403,
            9  => 2763404,
            10 => 2763405,
            11 => 2763402,
        ];
        return $mapping[$orderStatusId] ?? 2763401;
    }

    public function syncAllCustomers(int $startYear, int $endYear): void
    {
        $limit = 100;
        $lastId = null;
        $batch = 1;
        $totalProcessed = 0;
        $notFoundCount = 0;

        Log::info("🚀 Starting Bulk Historic Sales + Quotes Sync for years {$startYear} → {$endYear}");

        // 🔹 Fetch Orderwise + Capsule users once
        $this->orderwiseUsers = $this->safeApiCall(fn() =>
            $this->orderwise->getValueLists(12),
            'Fetching Orderwise Users List'
        ) ?? [];
        $this->capsuleUsers = $this->safeApiCall(fn() =>
            $this->capsule->getUsers(),
            'Fetching Capsule Users'
        )['users'] ?? [];

        Log::info('✅ Loaded Orderwise and Capsule users', [
            'orderwiseCount' => count($this->orderwiseUsers),
            'capsuleCount'   => count($this->capsuleUsers)
        ]);

        while (true) {
            Log::info("📦 Fetching batch {$batch} of {$limit} customers...", ['lastId' => $lastId]);

            $customers = $this->safeApiCall(fn() =>
                $this->orderwise->getCustomers($limit, $lastId),
                "Fetching customers batch {$batch}"
            );

            if (empty($customers)) {
                Log::info("✅ No more customers. Sync complete.");
                break;
            }

            foreach ($customers as $customer) {
                try {
                    $result = $this->processCustomer($customer, $startYear, $endYear);
                    if (!$result) $notFoundCount++;
                    $totalProcessed++;
                    $lastId = $customer['customerInfo']['id'] ?? $lastId;
                } catch (Throwable $e) {
                    Log::error("❌ Error syncing customer", [
                        'customer' => $customer['customerInfo']['statementName'] ?? 'Unknown',
                        'error' => $e->getMessage()
                    ]);
                }
            }

            Log::info("✅ Finished batch {$batch}", [
                'totalProcessed' => $totalProcessed,
                'notFoundCount' => $notFoundCount,
                'lastProcessedId' => $lastId
            ]);

            $batch++;
            if (count($customers) < $limit) break;
        }

        Log::info("🎯 Sync completed. Total processed: {$totalProcessed}, Not found in Capsule: {$notFoundCount}");
    }

    protected function processCustomer(array $customer, int $startYear, int $endYear): bool
    {
        $customerId = $customer['customerInfo']['id'] ?? null;
        $customerName = $customer['customerInfo']['statementName'] ?? 'Unknown Customer';
        if (!$customerId) return true;

        Log::info("📦 Processing {$customerName} (Orderwise ID: {$customerId})");

        // $orders = $this->safeApiCall(fn() =>
        //     $this->orderwise->get("/sales/orders", [
        //         'customer_id' => $customerId,
        //         'date_from'   => '2020-01-01',
        //         'date_to'     => Carbon::now()->format('Y-m-d'),
        //     ]),
        //     "Fetching sales/orders for {$customerName}"
        // );



        // 🔹 Fetch sales/orders in paginated batches (limit=100)
$limit = 100;
$lastId = 0;
$orders = [];
$batch = 1;

Log::info("📦 Fetching sales orders for {$customerName} ({$customerId})...");

while (true) {
    $batchOrders = $this->safeApiCall(fn() =>
        $this->orderwise->get("/sales/orders", [
            'customer_id' => $customerId,
            'date_from'   => '2020-01-01',
            'date_to'     => Carbon::now()->format('Y-m-d'),
            'limit'       => $limit,
            'last_id'     => $lastId,
        ]),
        "Fetching sales orders batch {$batch} for {$customerName}"
    );

    if (empty($batchOrders)) {
        Log::info("✅ No more orders found for {$customerName} after batch {$batch}.");
        break;
    }

    $count = count($batchOrders);
    Log::info("📥 Retrieved {$count} orders in batch {$batch} for {$customerName}");
    $orders = array_merge($orders, $batchOrders);

    // Update last_id for pagination
    $lastOrder = end($batchOrders);
    $lastId = $lastOrder['orderHeader']['id'] ?? $lastId;

    if ($count < $limit) break;
    $batch++;
}

Log::info("📊 Total orders fetched for {$customerName}: " . count($orders));


        if (!$orders) return true;
        if (isset($orders['body'])) $orders = json_decode($orders['body'], true) ?: [];

        $yearlySales = [];
        $quotes = [];
        // $monthlyInvoices = [];

        foreach ($orders as $order) {
            $header = $order['orderHeader'] ?? [];
            $orderDate = substr($header['orderDate'] ?? '', 0, 10);
            if (!$orderDate) continue;

            $year = (int)date('Y', strtotime($orderDate));
            $systemOrderType = $header['systemOrderType'] ?? 0;
            $orderStatus = $header['orderStatus'] ?? 0;
            $net = (float)($header['orderNet'] ?? 0);
            // $month = date('Y-m', strtotime($orderDate));

            if ($systemOrderType == 2) {
                $quotes[] = [
                    'orderReference' => $header['orderReference'] ?? "Quote {$header['orderNumber']}",
                    'orderStatusId'  => $header['orderStatus'] ?? 1,
                    'orderDate'      => $orderDate,
                    'orderNet'       => $net,
                    'takenById'      => $header['takenById'] ?? null,
                ];
                continue;
            }

            // if ($systemOrderType == 1 && $orderStatus == 6 && $year >= $startYear && $year <= $endYear) {
            //     $yearlySales[$year] = ($yearlySales[$year] ?? 0) + $net;
            // }

             // ✅ Completed Sales (historic + monthly)
            if ($systemOrderType == 1 && $orderStatus == 6) {
                if ($year >= $startYear && $year <= $endYear) {
                    $yearlySales[$year] = ($yearlySales[$year] ?? 0) + $net;
                }
                // $monthlyInvoices[$month] = ($monthlyInvoices[$month] ?? 0) + $net;
            }
        }


        // 🧾 Log invoiced totals by month
        // if (!empty($monthlyInvoices)) {
        //     Log::info("🧾 Invoiced Values by Month for {$customerName}", $monthlyInvoices);
        // }

        // 📊 Log yearly sales totals
        // if (!empty($yearlySales)) {
        //     Log::info("📊 Yearly Sales Totals for {$customerName}", $yearlySales);
        // }

        
        $capsuleOrg = $this->safeApiCall(fn() =>
            $this->capsule->findOrganisation('', $customerName),
            "Finding organisation {$customerName}"
        );

        if (!$capsuleOrg) {
            Log::warning("⚠️ Organisation not found in Capsule for {$customerName}");
            return false;
        }


        // 🔹 Update monthly invoiced values (e.g., Invoiced Jan 2023)
// if (!empty($monthlyInvoices)) {
//     $customFields = [];

    // foreach ($monthlyInvoices as $month => $amount) {
    //     $date = Carbon::createFromFormat('Y-m', $month);
    //     $monthName = $date->format('M Y'); // e.g. Jan 2023
    //     $fieldName = "Invoiced {$monthName}";
    //     $customFields[$fieldName] = round($amount, 2);
    // }

    // Log::info("🧾 Updating monthly invoiced values for {$customerName}", ['fields' => $customFields]);

    // $payload = [
    //     'party' => [
    //         'fields' => array_map(
    //             fn($k, $v) => [
    //                 'definition' => ['name' => $k, 'tag' => null],
    //                 'value' => $v
    //             ],
    //             array_keys($customFields),
    //             $customFields
    //         ),
    //     ],
    // ];

    // $this->safeApiCall(fn() =>
    //     $this->capsule->updateOrganisation($capsuleOrg['id'], $payload),
    //     "Updating Capsule organisation with monthly invoices for {$customerName}"
    // );
// }



        // $capsuleOrg = $this->safeApiCall(fn() =>
        //     $this->capsule->findOrganisation('', $customerName),
        //     "Finding organisation {$customerName}"
        // );

        // if (!$capsuleOrg) {
        //     Log::warning("⚠️ Organisation not found in Capsule for {$customerName}");
        //     return false;
        // }

        // 🔹 Update yearly sales
        if (!empty($yearlySales)) {
            $customFields = [];
            foreach ($yearlySales as $year => $amount) {
                $customFields["Sales {$year}"] = $amount;
            }
Log::info("🔹 Updating yearly sales for {$customerName}", ['customFields' => $customFields]);
            $payload = [
                'party' => [
                    'fields' => array_map(
                        fn($k, $v) => ['definition' => ['name' => $k], 'value' => $v],
                        array_keys($customFields),
                        $customFields
                    ),
                ],
            ];

            $this->safeApiCall(fn() =>
                $this->capsule->updateOrganisation($capsuleOrg['id'], $payload),
                "Updating Capsule organisation {$customerName}"
            );
        }

        // 🔹 Fetch existing opportunities
        $existingOpps = $this->safeApiCall(fn() =>
            $this->capsule->getPartyOpportunities($capsuleOrg['id']),
            "Fetching existing opportunities for {$customerName}"
        );

        $existingList = $existingOpps['opportunities'] ?? $existingOpps ?? [];
        $existingByName = collect($existingList)->keyBy(function ($o) {
            return strtolower(trim(preg_replace('/\s+/', ' ', $o['name'] ?? '')));
        });

        // 🔹 Sync Quotes as Opportunities
        foreach ($quotes as $quote) {
            $oppName = trim(preg_replace('/\s+/', ' ', $quote['orderReference']));
            $lookupKey = strtolower($oppName);
            $milestoneId = $this->mapOrderStatusToMilestoneId($quote['orderStatusId']);

            // ✅ Determine correct owner dynamically
            $ownerId = $this->getCapsuleOwnerId($quote['takenById']);

            $payload = [
                'opportunity' => [
                    'name'            => $oppName,
                    'party'           => ['id' => $capsuleOrg['id']],
                    'value'           => [
                        'amount'   => (float)($quote['orderNet'] ?? 0.0),
                        'currency' => 'GBP',
                    ],
                    'expectedCloseOn' => substr($quote['orderDate'] ?? now()->toDateString(), 0, 10),
                    'milestone'       => ['id' => $milestoneId],
                ],
            ];

            if ($ownerId) {
                $payload['opportunity']['owner'] = ['id' => $ownerId];
                Log::info("👤 Assigned Capsule owner", ['quote' => $oppName, 'ownerId' => $ownerId]);
            } else {
                Log::info("⚙️ No owner match found, Capsule default will apply", ['quote' => $oppName]);
            }

            $existing = $existingByName->get($lookupKey);

            if ($existing) {
                $this->safeApiCall(
                    fn() => $this->capsule->updateOpportunity($existing['id'], $payload),
                    "Updating existing opportunity {$oppName} ({$customerName})"
                );
                Log::info("🔄 Updated existing opportunity", ['customer' => $customerName, 'quote' => $oppName]);
            } else {
                $this->safeApiCall(
                    fn() => $this->capsule->createOpportunity($payload),
                    "Creating new opportunity for {$oppName} ({$customerName})"
                );
                Log::info("🆕 Created new opportunity", ['customer' => $customerName, 'quote' => $oppName]);
            }
        }

        return true;
    }

    /**
     * 🧩 Match Orderwise user to Capsule user by name
     */
    protected function getCapsuleOwnerId(?int $orderwiseUserId): ?int
    {
        if (!$orderwiseUserId) {
            Log::info("⚠️ No takenById provided, skipping owner assignment");
            return null;
        }

        $owUser = collect($this->orderwiseUsers)->firstWhere('id', $orderwiseUserId);
        if (!$owUser) {
            Log::warning("⚠️ Orderwise user ID {$orderwiseUserId} not found in user list");
            return null;
        }

        $owName = strtolower(trim($owUser['name'] ?? ''));
        $capsuleUser = collect($this->capsuleUsers)->first(function ($user) use ($owName) {
            return strtolower(trim($user['username'] ?? '')) === $owName;
        });

        if ($capsuleUser) {
            Log::info("✅ Matched Orderwise user '{$owName}' to Capsule user '{$capsuleUser['username']}' (ID {$capsuleUser['id']})");
            return $capsuleUser['id'];
        }

        Log::warning("⚠️ No Capsule user match for Orderwise user '{$owName}'");
        return null;
    }

    private function safeApiCall(callable $callback, string $action)
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            Log::error("❌ {$action} failed", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }
}
