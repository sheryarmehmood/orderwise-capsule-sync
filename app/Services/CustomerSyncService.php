<?php

namespace App\Services;

use App\Services\Api\OrderwiseApiService;
use App\Services\Api\CapsuleApiService;
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Support\Facades\Cache;

class CustomerSyncService
{
    protected OrderwiseApiService $orderwise;
    protected CapsuleApiService $capsule;

    protected int $totalContacts = 0;


    public function __construct(OrderwiseApiService $orderwise, CapsuleApiService $capsule)
    {
        $this->orderwise = $orderwise;
        $this->capsule   = $capsule;
    }

    /**
     * Sync customers from ERP to Capsule
     */
    public function syncCustomers()
    {
        $limitPerPage = 50;
        $maxTotal = 50000;
        $lastId = null;
        $totalFetched = 0;



        // Fetch Orderwise Region list once
        $regionList = $this->safeApiCall(fn() => $this->orderwise->getValueLists(195), 'Fetching Orderwise Region List');
        $regionList = is_array($regionList) ? $regionList : [];
        // Log::info('✅ Fetched Orderwise region list', ['count' => count($regionList)]);

        $orderwiseUsers = $this->safeApiCall(fn() => $this->orderwise->getValueLists(12), 'Fetching Orderwise Users List');
        $orderwiseUsers = is_array($orderwiseUsers) ? $orderwiseUsers : [];
        Log::info('✅ Fetched Orderwise users list', $orderwiseUsers);

        
        // Fetch Capsule users list once
        $capsuleUsers = $this->safeApiCall(fn() => $this->capsule->getUsers(), 'Fetching Capsule Users');
        $capsuleUsers = $capsuleUsers['users'] ?? [];
        // Log::info('✅ Fetched Capsule users list', ['count' => count($capsuleUsers)]);
        Log::info('✅ Fetched Capsule users list', $capsuleUsers);
        

        while ($totalFetched < $maxTotal) {
            $remaining = $maxTotal - $totalFetched;
            $limit = min($limitPerPage, $remaining);

            // $customers = $this->orderwise->getCustomers($limit, $lastId);
            $customers = $this->safeApiCall(
    fn() => $this->orderwise->getCustomers($limit, $lastId),
    "Fetching customers from Orderwise",
    ['lastId' => $lastId, 'limit' => $limit]
);

            if (empty($customers)) {
                Log::info("✅ Finished early. Total fetched: {$totalFetched}");
                break;
            }

            $count = count($customers);
            $totalFetched += $count;

            foreach ($customers as $customer) {
                try {
                   Log::info('Orderwise org ID', ['id' => $customer['customerInfo']['id']]);
                    $this->syncSingleCustomer($customer, $regionList, $capsuleUsers, $orderwiseUsers);
                } catch (Throwable $e) {
                    Log::error("❌ Unexpected error syncing customer", [
                        'customer' => $customer['customerInfo']['statementName'] ?? 'Unknown',
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
            }

            $lastId = end($customers)['customerInfo']['id'];

            if ($totalFetched >= $maxTotal) {
                Log::info("✅ Reached max of {$maxTotal} customers.");
                break;
            }
        }
    }

    /**
     * Sync single customer and contacts
     */
    protected function syncSingleCustomer(array $customer, $regionList, $capsuleUsers, $orderwiseUsers)
    {
        $custInfo = $customer['customerInfo'] ?? [];
        $custFinancials = $customer['customerFinancials'] ?? [];
        $custProfile = $customer['customerProfile'] ?? [];

        $org = $this->safeApiCall(
    fn() => $this->capsule->findOrganisation($custInfo['id'] ?? null, $custInfo['statementName'] ?? null),
    "Finding organisation in Capsule",
    ['customerId' => $custInfo['id'], 'customerName' => $custInfo['statementName'] ?? '']
);
        // $org = $this->capsule->findOrganisation($custInfo['id'] ?? null, $custInfo['statementName'] ?? null);

        // Prepare orderwise_id field only if not exists in Capsule
        $fields = [];
        
        $existingFieldNames = array_map(
            fn($f) => $f['definition']['name'],
            $org['fields'] ?? []
        );

        if (!in_array('orderwise_id', $existingFieldNames, true) && !empty($custInfo['id'])) {
            $fields[] = [
                'definition' => ['name' => 'orderwise_id'],
                'value' => $custInfo['id']
            ];
        }


        // Match territoryId to region name
        if (!in_array('Orderwise Region', $existingFieldNames, true) && !empty($custProfile['territoryId'])) {
            $territoryId = (int)$custProfile['territoryId'];
            $regionName = null;

            if (!empty($regionList)) {
                $matchedRegion = collect($regionList)->firstWhere('id', $territoryId);
                $regionName = $matchedRegion['name'] ?? null;
            }

            if ($regionName) {
                $fields[] = [
                    'definition' => ['name' => 'Orderwise Region'],
                    'value' => $regionName
                ];
                Log::info("✅ Matched region '{$regionName}' for territoryId {$territoryId}");
            } else {
                Log::warning("⚠️ No matching region found or list unavailable for territoryId {$territoryId}");
            }
        }


        $orgPayload = [
            'party' => [
                'type' => 'organisation',
                'name' => $custInfo['statementName'] ?? '',
                'addresses' => array_values(array_filter([[ 
                    'type' => 'Office',
                    'street' => trim(($custInfo['statementAddress1'] ?? '') . ' ' . ($custInfo['statementAddress2'] ?? '') . ' ' . ($custInfo['statementAddress3'] ?? '')),
                    'city' => $custInfo['statementTown'] ?? '',
                    'state' => $custInfo['statementCounty'] ?? '',
                    'zip' => $custInfo['statementPostcode'] ?? '',
                    'country' => $custInfo['statementCountry'] ?? '',
                ]], fn($a) => !empty(trim($a['street'].$a['city'].$a['zip'].$a['country'])))),
                'phoneNumbers' => array_values(array_filter([
                    !empty($custInfo['statementTelephone']) ? ['type' => 'Work', 'number' => $custInfo['statementTelephone']] : null,
                    !empty($custInfo['statementFax']) ? ['type' => 'Fax', 'number' => $custInfo['statementFax']] : null,
                ])),
                'emailAddresses' => array_values(array_filter([
                    $this->cleanEmail($custInfo['statementEmail'] ?? null)
                        ? ['type' => 'Work', 'address' => $this->cleanEmail($custInfo['statementEmail'])]
                        : null,
                ])),
                'fields' => $fields,
                'websites' => array_values(array_filter([
                    !empty($custInfo['statementWebsite']) ? ['service' => 'URL', 'address' => $custInfo['statementWebsite']] : null,
                ], fn($w) => !empty($w['address']))),
            ],
        ];



            // ✅ Map Orderwise SalesRep to Capsule Owner
            // if (!empty($custProfile['salesRep']) && !empty($orderwiseUsers) && !empty($capsuleUsers)) {
            //     $salesRepId = (int) $custProfile['salesRep'];

            //     // 1️⃣ Get salesRep name from Orderwise user list
            //     $orderwiseUser = collect($orderwiseUsers)->firstWhere('id', $salesRepId);
            //     $orderwiseName = trim($orderwiseUser['name'] ?? '');

            //     if ($orderwiseName !== '') {
            //         // 2️⃣ Match with Capsule username (case-insensitive)
            //         $matchedOwner = collect($capsuleUsers)
            //             ->first(fn($u) => strcasecmp($u['username'], $orderwiseName) === 0);

            //         if ($matchedOwner) {
            //             // ✅ Assign as owner in Capsule
            //             $orgPayload['party']['owner'] = ['id' => $matchedOwner['id']];
            //             // Log::info('✅ Assigned Capsule owner', [
            //             //     'customer' => $custInfo['statementName'] ?? null,
            //             //     'salesRepId' => $salesRepId,
            //             //     'orderwiseSalesRep' => $orderwiseName,
            //             //     'capsuleOwnerUsername' => $matchedOwner['username'],
            //             //     'capsuleOwnerId' => $matchedOwner['id'],
            //             // ]);
                    
            //             // exit;
            //         } else {
            //             // Log::warning('⚠️ No Capsule match for Orderwise SalesRep', [
            //             //     'customer' => $custInfo['statementName'] ?? null,
            //             //     'salesRepId' => $salesRepId,
            //             //     'orderwiseSalesRep' => $orderwiseName,
            //             // ]);
            //         }
            //     } else {
            //         // Log::warning('⚠️ Orderwise SalesRep name not found for ID', [
            //         //     'customer' => $custInfo['statementName'] ?? null,
            //         //     'salesRepId' => $salesRepId,
            //         // ]);
            //     }
            // } else {
            //     // Log::debug('ℹ️ Skipped owner mapping (missing salesRep or user lists)', [
            //     //     'customer' => $custInfo['statementName'] ?? null,
            //     //     'hasSalesRep' => !empty($custProfile['salesRep']),
            //     //     'hasOrderwiseUsers' => !empty($orderwiseUsers),
            //     //     'hasCapsuleUsers' => !empty($capsuleUsers),
            //     // ]);
            // }



            // ✅ Determine intended Owner (from OW -> Capsule OR default i.holland)
$intendedOwner = $this->resolveOwner($custProfile['salesRep'] ?? null, $orderwiseUsers, $capsuleUsers);

if ($intendedOwner) {
    $orgPayload['party']['owner'] = ['id' => $intendedOwner['id']];
}



        if ($org) {

             // Compare existing owner vs intended owner
    $existingOwnerId = $org['owner']['id'] ?? null;
    $newOwnerId = $intendedOwner['id'] ?? null;

    if ($newOwnerId && $existingOwnerId !== $newOwnerId) {
        $updatePayload['party']['owner'] = ['id' => $newOwnerId];
        Log::info("🔄 Updating organisation owner", [
            'orgId' => $org['id'],
            'oldOwner' => $existingOwnerId,
            'newOwner' => $newOwnerId
        ]);
    }

            $updatePayload = $this->buildUpdatePayload($orgPayload['party'], $org, $fields);
            if (!empty($updatePayload['party'])) {
                $this->safeApiCall(fn() => $this->capsule->updateOrganisation($org['id'], $updatePayload), "Updating organisation", $org);
                Log::info('Updated Capsule org', ['orgId' => $org['id'], 'name' => $org['name'] ?? '']);
            } else {
                Log::info("⏭️ Skipping unchanged organisation", ['orgId' => $org['id'], 'name' => $org['name'] ?? '']);
            }
            $orgId = $org['id'];
        } else {
            $createdOrg = $this->safeApiCall(fn() => $this->capsule->createOrganisation($orgPayload), "Creating organisation", $custInfo);
            Log::info('Created Capsule org', ['response' => $createdOrg]);
            $orgId = $createdOrg['party']['id'] ?? null;
            if (!$orgId) {
                Log::error("❌ Failed creating organisation, skipping contacts", ['customer' => $custInfo['statementName']]);
                return;
            }
        }

        if (!$orgId) {
            Log::warning("⚠️ No valid orgId found, skipping contacts", ['customer' => $custInfo['statementName']]);
            return;
        }

        // Sync contacts
        // $contacts = $this->orderwise->getCustomerContacts($custInfo['id']);
        // Log::info('✅ Fetched contacts from Orderwise', ['customerId' => $custInfo['id'], 'count' => count($contacts)]);

        $contacts = $this->safeApiCall(
    fn() => $this->orderwise->getCustomerContacts($custInfo['id']),
    "Fetching contacts from Orderwise",
    ['customerId' => $custInfo['id'], 'customerName' => $custInfo['statementName'] ?? '']
);

        // $contactCount = count($contacts);
$contactCount = is_countable($contacts) ? count($contacts) : 0;

    // Increment total contacts counter
    $this->totalContacts += $contactCount;

Log::info('✅ Fetched contacts from Orderwise', [
    'customerId' => $custInfo['id'],
    'customerName' => $custInfo['statementName'] ?? '',
    'count' => $contactCount,
    'totalSoFar' => $this->totalContacts,
]);
        // $existingPeople = $this->capsule->getOrganisationPeople($orgId);
        $existingPeople = $this->safeApiCall(
    fn() => $this->capsule->getOrganisationPeople($orgId),
    "Fetching existing people from Capsule",
    ['orgId' => $orgId]
);

        foreach ($contacts as $erpContact) {
            try {
                $names = explode(' ', trim($erpContact['name'] ?? ''), 2);
                $erpFirstName = $names[0] ?? '';
                $erpLastName  = $names[1] ?? '';

                $matchedPerson = null;
                foreach ($existingPeople as $person) {
                    if (strcasecmp($person['firstName'] ?? '', $erpFirstName) === 0 &&
                        strcasecmp($person['lastName'] ?? '', $erpLastName) === 0) {
                        $matchedPerson = $person;
                        break;
                    }
                }

                if ($matchedPerson) {
                    $updatePayload = $this->buildUpdatePayloadForPerson($erpContact, $matchedPerson);

                    $existingContactOwnerId = $matchedPerson['owner']['id'] ?? null;
$newOwnerId = $intendedOwner['id'] ?? null;

if ($newOwnerId && $existingContactOwnerId !== $newOwnerId) {
    $updatePayload['party']['owner'] = ['id' => $newOwnerId];
    Log::info("🔄 Updating contact owner", [
        'contactId' => $matchedPerson['id'],
        'oldOwner' => $existingContactOwnerId,
        'newOwner' => $newOwnerId
    ]);
}

                    if (!empty($updatePayload['party'])) {
                        $this->safeApiCall(fn() => $this->capsule->updateContact($matchedPerson['id'], $updatePayload), "Updating contact", $matchedPerson);
                    }
                    else {
                        // ✅ Log skipped contact
                        Log::info("⏭️ Skipping unchanged contact", [
                            'contactId' => $matchedPerson['id'],
                            'name' => $matchedPerson['firstName'] . ' ' . $matchedPerson['lastName'],
                            'orgId' => $orgId,
                        ]);
                    }
                } else {
                    $contactPayload = [
                        'party' => [
                            'type' => 'person',
                            'firstName' => $erpFirstName,
                            'lastName' => $erpLastName,
                            'organisation' => ['id' => $orgId],
                            'owner' => ['id' => $intendedOwner['id'] ?? null],
                            'jobTitle' => $erpContact['position'] ?? null,
                            'emailAddresses' => array_values(array_filter([
                                !empty($erpContact['email']) ? ['type' => 'Work', 'address' => strtolower($erpContact['email'])] : null
                            ])),
                            'phoneNumbers' => array_values(array_filter([
                                !empty($erpContact['telephone']) ? ['type' => 'Work', 'number' => $erpContact['telephone']] : null,
                                !empty($erpContact['fax']) ? ['type' => 'Fax', 'number' => $erpContact['fax']] : null,
                                !empty($erpContact['mobile']) ? ['type' => 'Mobile', 'number' => $erpContact['mobile']] : null,
                            ])),
                            'fields' => !empty($erpContact['id']) ? [[
                                'definition' => ['name' => 'orderwise_contact_id'],
                                'value' => $erpContact['id']
                            ]] : [],
                        ]
                    ];

                    $this->safeApiCall(fn() => $this->capsule->createContact($contactPayload), "Creating contact", $erpContact);
                }
            } catch (Throwable $e) {
                Log::error("❌ Error syncing contact", [
                    'contact' => $erpContact['name'] ?? 'Unknown',
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
        }
    }

    private function safeApiCall(callable $callback, string $action, array $context = [])
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            Log::error("❌ {$action} failed", [
                'context' => $context,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function cleanEmail(?string $email): ?string
    {
        if (!$email) return null;
        $email = trim(str_ireplace('mailto:', '', $email));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;
    }


    /**
 * Resolve intended owner for Organisation & Contacts
 * 1. Try match OrderWise SalesRep -> Capsule username
 * 2. Else fallback to Capsule user: username = "i.holland"
 */
private function resolveOwner(?int $salesRepId, array $orderwiseUsers, array $capsuleUsers): ?array
{
    $intendedOwner = null;

    // 1️⃣ Try match using existing logic
    if (!empty($salesRepId) && !empty($orderwiseUsers) && !empty($capsuleUsers)) {
        $orderwiseUser = collect($orderwiseUsers)->firstWhere('id', $salesRepId);
        $orderwiseName = trim($orderwiseUser['name'] ?? '');

        if ($orderwiseName !== '') {
            $matched = collect($capsuleUsers)
                ->first(fn($u) => strcasecmp($u['username'], $orderwiseName) === 0);

            if ($matched) {
                $intendedOwner = $matched;
            }
        }
    }

    // 2️⃣ Fallback to default owner (i.holland)
    if (!$intendedOwner) {
        $defaultOwner = collect($capsuleUsers)
            ->first(fn($u) => strcasecmp($u['username'], 'i.holland') === 0);

        if ($defaultOwner) {
            $intendedOwner = $defaultOwner;
            Log::info("✅ Assigned default owner i.holland for organisation/contact.");
        } else {
            Log::error("❌ Default owner i.holland not found in Capsule users list.");
            return null;
        }
    }

    return $intendedOwner;
}


    // buildUpdatePayload() and buildUpdatePayloadForPerson() remain unchanged

     private function buildUpdatePayload(array $erpData, array $capsuleData, array $fields = []): array
    {
        $payload = ['party' => []];

        // Emails
        $existingEmails = array_map(fn($e) => strtolower($e['address']), $capsuleData['emailAddresses'] ?? []);
        foreach ($erpData['emailAddresses'] ?? [] as $email) {
            if (!in_array(strtolower($email['address']), $existingEmails, true)) {
                $payload['party']['emailAddresses'][] = $email;
            }
        }

        // Phones
        $existingPhones = [];
        foreach ($capsuleData['phoneNumbers'] ?? [] as $ph) {
            $existingPhones[strtolower($ph['type'])][] = $ph['number'];
        }
        foreach ($erpData['phoneNumbers'] ?? [] as $ph) {
            $type = strtolower($ph['type']);
            if (empty($existingPhones[$type]) || !in_array($ph['number'], $existingPhones[$type], true)) {
                $payload['party']['phoneNumbers'][] = $ph;
            }
        }

        // Addresses
        $existingAddresses = [];
        foreach ($capsuleData['addresses'] ?? [] as $addr) {
            $existingAddresses[strtolower($addr['type'])][] = strtolower(trim($addr['street'] . ' ' . $addr['city'] . ' ' . $addr['zip']));
        }
        foreach ($erpData['addresses'] ?? [] as $addr) {
            $key = strtolower(trim($addr['street'] . ' ' . $addr['city'] . ' ' . $addr['zip']));
            if (!in_array($key, $existingAddresses[strtolower($addr['type'])] ?? [], true)) {
                $payload['party']['addresses'][] = $addr;
            }
        }

        // Websites
        $existingSites = array_map(fn($w) => strtolower($w['address']), $capsuleData['websites'] ?? []);
        foreach ($erpData['websites'] ?? [] as $site) {
            if (!in_array(strtolower($site['address']), $existingSites, true)) {
                $payload['party']['websites'][] = $site;
            }
        }

        // Custom fields
        if ($fields) $payload['party']['fields'] = $fields;

        return $payload;
    }

    private function buildUpdatePayloadForPerson(array $erpContact, array $capsulePerson): array
    {
        $payload = ['party' => []];
        $names = explode(' ', trim($erpContact['name'] ?? ''), 2);
        $erpFirst = $names[0] ?? '';
        $erpLast  = $names[1] ?? '';

        if ($erpFirst && $erpFirst !== ($capsulePerson['firstName'] ?? null)) $payload['party']['firstName'] = $erpFirst;
        if ($erpLast && $erpLast !== ($capsulePerson['lastName'] ?? null)) $payload['party']['lastName'] = $erpLast;
        if (!empty($erpContact['position']) && $erpContact['position'] !== ($capsulePerson['jobTitle'] ?? null)) {
            $payload['party']['jobTitle'] = $erpContact['position'];
        }

        $existingEmails = array_map(fn($e) => strtolower($e['address']), $capsulePerson['emailAddresses'] ?? []);
        if (!empty($erpContact['email']) && !in_array(strtolower($erpContact['email']), $existingEmails, true)) {
            $payload['party']['emailAddresses'][] = ['type' => 'Work', 'address' => strtolower($erpContact['email'])];
        }

        $existingPhones = [];
        foreach ($capsulePerson['phoneNumbers'] ?? [] as $ph) {
            $existingPhones[strtolower($ph['type'])][] = $ph['number'];
        }
        foreach (['telephone' => 'Work', 'fax' => 'Fax', 'mobile' => 'Mobile'] as $erpKey => $type) {
            if (!empty($erpContact[$erpKey])) {
                $val = $erpContact[$erpKey];
                if (empty($existingPhones[strtolower($type)]) || !in_array($val, $existingPhones[strtolower($type)], true)) {
                    $payload['party']['phoneNumbers'][] = ['type' => $type, 'number' => $val];
                }
            }
        }

        return $payload;
    }
}
