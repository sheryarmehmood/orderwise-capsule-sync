<?php

namespace App\Services\Api;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OrderwiseApiService
{
    protected string $baseUrl;
    protected string $token;

    public function __construct()
    {
        $this->baseUrl = config('services.orderwise.base_url');
        $this->token   = config('services.orderwise.token');
    }

    /**
     * Fetch customers in chunks
     */
    public function getCustomers(int $limit, ?int $lastId = null): array
{
    $query = ['limit' => $limit];
    if (!is_null($lastId)) {
        $query['last_id'] = $lastId;
    }

    $response = Http::withToken($this->token)
        ->withoutVerifying()
        ->timeout(30)
        ->get("{$this->baseUrl}/customers-detailed", $query);

    return $response->json() ?? [];
}


    public function getValueLists(int $num): array
    {
        try {
            // Make the API call
            $response = Http::withToken($this->token)
                ->withoutVerifying()
                ->timeout(30)
                ->get("{$this->baseUrl}/value-lists/{$num}");

            // Log the response for debugging
            // Log::info("Value List API Response", ['id' => $num, 'body' => $response->json()]);

            // Return the response as an array
            return $response->json() ?? [];
        } catch (\Throwable $e) {
            // Log any errors that occur
            Log::error("Error fetching value list {$num}", ['message' => $e->getMessage()]);
            return [];
        }
    }


    /**
     * Fetch contacts for a specific customer
     */
    public function getCustomerContacts(int $customerId): array
    {
        // Log::info("In getCustomerContacts $customerId");
        $response = Http::withToken($this->token)
        ->withoutVerifying() 
        ->timeout(30)
        ->get("{$this->baseUrl}/customers/{$customerId}/customer-contacts");
        // Log::info("Contact Api Response", ['body' => $response->json()]);
        return $response->json() ?? [];
    }


        /**
     * Fetch all sales orders for a customer in one range for bulk historic sales values sync
     */
    // public function getSalesOrders(int $customerId, string $dateFrom, string $dateTo): array
    // {
    //     Log::info("Fetching sales orders for customer {$customerId} from {$dateFrom} to {$dateTo}");
    //     Log::info("Token: {$this->token}");
    //     Log::info("Base URL: {$this->baseUrl}");
    //     $response = Http::withToken($this->token)
    //         ->withoutVerifying()
    //         ->get("{$this->baseUrl}/sales/orders", [
    //             'customer_id' => $customerId,
    //             'date_from' => $dateFrom,
    //             'date_to'   => $dateTo,
    //         ]);

    //     $data = $response->json();
    //     Log::info("Response Body", ['body' => $response->body()]);
    //     Log::info("✅ Fetched sales orders", [
    //         'customer_id' => $customerId,
    //         'date_from'   => $dateFrom,
    //         'date_to'     => $dateTo,
    //         'total_orders' => count($data['orders'] ?? []),
    //     ]);
    //     exit;
    //     return $data['orders'] ?? [];
    // }



    public function getSalesOrders(int $customerId, string $dateFrom, string $dateTo): array
{
    // Log::info("Fetching sales orders for customer {$customerId} from {$dateFrom} to {$dateTo}");
    // Log::info("Token: {$this->token}");
    // Log::info("Base URL: {$this->baseUrl}");

    $response = Http::withToken($this->token)
        ->withoutVerifying()
        ->timeout(30)
        ->get("{$this->baseUrl}/sales/orders", [
            'customer_id' => $customerId,
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
        ]);

    $data = $response->json();
    // Log::info("Response Body", ['body' => $response->body()]);

    $totalOrders = is_array($data) ? count($data) : 0;
    Log::info("✅ Fetched sales orders", [
        'customer_id' => $customerId,
        'date_from'   => $dateFrom,
        'date_to'     => $dateTo,
        'total_orders' => $totalOrders,
    ]);

    return $data;
}


    /**
     * Generic GET method for any endpoint with optional query parameters
     */
    public function get(string $endpoint, array $query = []): array
    {
        try {
            $response = Http::withToken($this->token)
                ->withoutVerifying()
                ->timeout(30)
                ->get("{$this->baseUrl}{$endpoint}", $query);

            $data = $response->json() ?? [];
            // Log::info("✅ Fetched data from Orderwise endpoint '{$endpoint}'", ['query' => $query, 'count' => count($data)]);
            return $data;
        } catch (Throwable $e) {
            Log::error("❌ Error fetching data from '{$endpoint}'", ['message' => $e->getMessage(), 'query' => $query]);
            return [];
        }
    }
}
