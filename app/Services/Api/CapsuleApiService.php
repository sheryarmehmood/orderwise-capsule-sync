<?php

namespace App\Services\Api;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CapsuleApiService
{
    protected string $baseUrl;
    protected string $token;
    protected bool $vssl = false;

    public function __construct()
    {
        $this->baseUrl = config('services.capsule.base_url');
        $this->token   = config('services.capsule.token');
    }

    private function client()
    {
        return Http::withToken($this->token)
        ->acceptJson()
        ->timeout(30)
        ->withOptions([
                'verify' => $this->vssl,
        ]);
    }

    /**
     * Search organisation by orderwise_id or name
     */
    public function findOrganisation(string $orderwiseId, string $name): ?array
    {
        $name = trim($name);

        // Log::info("Searching for party", ['name' => $name]);

        // Build query parameters
        $queryParams = [
            'q'       => $name,
            'embed'   => 'fields',
            'page'    => 1,
            'perPage' => 50
        ];

        // Use Http::withToken and pass query parameters properly
        $response = $this->client()->get("{$this->baseUrl}/parties/search", $queryParams);
        
        if ($response->failed()) {
            Log::error("Failed searching organisation", [
                'status' => $response->status(),
                'body'   => $response->body()
            ]);
            return null;
        }

        $orgs = $response->json()['parties'] ?? [];

        foreach ($orgs as $org) {
            // Capsule enforces unique org names, so a direct match on name is safe
            if (strcasecmp($org['name'], $name) === 0) {
                // Always return full org data (with fields, addresses, phones, etc.)
                return $org;
            }
    }

        return null;
    }



    public function createOrganisation(array $data): array
    {
        try {
            // Log::info("Creating organisation", ['payload' => $data]);
            $response = $this->client()->post("{$this->baseUrl}/parties", $data);

            if ($response->failed()) {
                Log::error("Failed creating organisation", [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
                return [];
            }

            // Log::info("Organisation created", ['response' => $response->json()]);
            
            return $response->json();

        } catch (\Exception $e) {
            Log::error("Exception while creating organisation", [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return [];
        }
    }


    public function updateOrganisation(int $orgId, array $data): array
{
    try {
        // Remove name so we don’t overwrite it
        if (isset($data['party']['name'])) {
            unset($data['party']['name']);
        }

        // Log::info("Updating organisation", ['orgId' => $orgId, 'payload' => $data]);

        $response = $this->client()->put("{$this->baseUrl}/parties/{$orgId}", $data);

        if ($response->failed()) {
            Log::error("Failed updating organisation", [
                'orgId' => $orgId,
                'status' => $response->status(),
                'body'   => $response->body()
            ]);
            return [];
        }

        // Log::info("Organisation updated", ['orgId' => $orgId, 'response' => $response->json()]);
        // exit;
        return $response->json();

    } catch (\Exception $e) {
        Log::error("Exception while updating organisation", [
            'orgId'   => $orgId,
            'message' => $e->getMessage(),
            'trace'   => $e->getTraceAsString()
        ]);
        return [];
    }
}


    /**
     * Get people in an organisation
     */
    public function getOrganisationPeople(int $orgId): array
    {
        $response = $this->client()->get("{$this->baseUrl}/parties/{$orgId}/people", [
            'embed' => 'fields',
        ]);

        return $response->json()['parties'] ?? [];
    }

    /**
     * Create a contact under organisation
     */
    public function createContact(array $data): array
    {
        $response = $this->client()->post("{$this->baseUrl}/parties", $data);
        return $response->json();
    }

    public function updateContact(int $contactId, array $data): array
    {
        try {
            $response = $this->client()->put("{$this->baseUrl}/parties/{$contactId}", $data);

            if ($response->failed()) {
                Log::error("❌ Failed updating contact", [
                    'contactId' => $contactId,
                    'status'    => $response->status(),
                    'body'      => $response->body()
                ]);
                return [];
            }

            Log::info("✅ Contact updated successfully", [
                'contactId' => $contactId,
                'response'  => $response->json()
            ]);

            return $response->json();
        } catch (\Exception $e) {
            Log::error("❌ Exception while updating contact", [
                'contactId' => $contactId,
                'message'   => $e->getMessage(),
            ]);
            return [];
        }
    }



    /**
 * Fetch all Capsule users (owners)
 */
    public function getUsers(): array
    {
        try {
            // Log::info("Fetching Capsule users");

            $response = $this->client()->get("{$this->baseUrl}/users");

            if ($response->failed()) {
                Log::error("❌ Failed fetching Capsule users", [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return [];
            }

            $data = $response->json();
            // Log::info("✅ Capsule users fetched successfully", [
            //     'count' => count($data['users'] ?? []),
            // ]);

            return $data;
        } catch (\Exception $e) {
            Log::error("❌ Exception while fetching Capsule users", [
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }


 public function createOpportunity(array $data): array
{
    try {
        $url = "https://api.capsulecrm.com/api/v2/opportunities";
        Log::info("Creating opportunity", ['payload' => $data]);
        Log::info("POST URL", ['url' => $url]);

        $response = $this->client()->post($url, $data);

        if ($response->failed()) {
            Log::error("❌ Failed creating opportunity", [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return [];
        }

        return $response->json();
    } catch (\Exception $e) {
        Log::error("❌ Exception while creating opportunity", [
            'message' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
        return [];
    }
}



    /**
     * Fetch all opportunities for a given party (organisation)
     */
    public function getPartyOpportunities(int $partyId): array
    {
        try {
            $url = "{$this->baseUrl}/parties/{$partyId}/opportunities";
            $response = $this->client()->get($url);

            if ($response->failed()) {
                Log::error("❌ Failed fetching opportunities for party", [
                    'partyId' => $partyId,
                    'status'  => $response->status(),
                    'body'    => $response->body(),
                ]);
                return [];
            }

            $data = $response->json();
            Log::info("✅ Fetched opportunities for party", [
                'partyId' => $partyId,
                'count'   => count($data['opportunities'] ?? []),
            ]);

            return $data['opportunities'] ?? [];
        } catch (\Exception $e) {
            Log::error("❌ Exception while fetching opportunities", [
                'partyId' => $partyId,
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Update an existing opportunity in Capsule
     */
    public function updateOpportunity(int $opportunityId, array $data): array
    {
        try {
            $url = "{$this->baseUrl}/opportunities/{$opportunityId}";
            Log::info("Updating opportunity", [
                'opportunityId' => $opportunityId,
                'payload'       => $data
            ]);

            $response = $this->client()->put($url, $data);

            if ($response->failed()) {
                Log::error("❌ Failed updating opportunity", [
                    'opportunityId' => $opportunityId,
                    'status'        => $response->status(),
                    'body'          => $response->body(),
                ]);
                return [];
            }

            Log::info("✅ Opportunity updated successfully", [
                'opportunityId' => $opportunityId,
                'response'      => $response->json(),
            ]);

            return $response->json();
        } catch (\Exception $e) {
            Log::error("❌ Exception while updating opportunity", [
                'opportunityId' => $opportunityId,
                'message'       => $e->getMessage(),
            ]);
            return [];
        }
    }



}
