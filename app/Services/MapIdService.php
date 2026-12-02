<?php

namespace App\Services;

use App\Models\NAC\UploadHouses;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Creates a customer on MSMS and saves the returned MAP ID on the upload house.
 * Shared by the app:generatemapid / app:process-map-id commands and the
 * "Generate MAPID" button on the account details page.
 */
class MapIdService
{
    private const BASE_URL = 'https://msms.ibedc.com/api/v2/setup';

    // Our business hub names that differ from MSMS names (keys are normalized)
    private const BHUB_MAPPING = [
        'moweibafo' => 'Mowe-Ibafo',
        'ilesa' => 'Ilesha',
        'ileife' => 'Ileife',
    ];

    /**
     * @return array{success: bool, status: ?int, payload: ?array, response: mixed, message: string, map_id?: string, error?: string}
     */
    public function generate(int $id): array
    {
        $payload = null;
        $responseData = null;

        try {
            // TODO: add MSMS_API_KEY to .env, then remove this fallback
            $apiKey = env('MSMS_API_KEY', 'LIVEKEY_0XJLDYJZOQWF8UQ9XWVTH');

            $data = UploadHouses::with(['landlordinfo', 'account'])->findOrFail($id);

            if (!empty($data->map_id)) {
                return $this->result(false, null, null, null, "This house already has a MAP ID ({$data->map_id})");
            }

            if (empty($data->dss)) {
                return $this->result(false, null, null, null, 'DSS is required before a MAP ID can be generated');
            }

            // Fetch MSMS regions and business hubs
            $locationResponse = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Accept' => 'application/json',
            ])->get(self::BASE_URL . '/locations');

            if (!$locationResponse->successful()) {
                return $this->result(false, $locationResponse->status(), null, $locationResponse->json(), 'Failed to fetch locations');
            }

            $locations = $locationResponse->json();

            if (!isset($locations['data'])) {
                return $this->result(false, null, null, $locations, 'Invalid location response structure');
            }

            $regions = $locations['data']['Regions'] ?? [];
            $bhubs = $locations['data']['BusinessHubs'] ?? [];

            $normalize = fn($v) => strtolower(str_replace(['-', ' '], '', (string) $v));

            $normalizedInput = $normalize($data->business_hub);
            $businessHubName = self::BHUB_MAPPING[$normalizedInput] ?? $data->business_hub;

            $region = collect($regions)->firstWhere('name', ucwords((string) $data->region) . ' Region');
            $region_id = $region['id'] ?? null;

            $bhub = collect($bhubs)->firstWhere('name', $businessHubName)
                ?? collect($bhubs)->first(fn($item) => $normalize($item['name']) === $normalizedInput);
            $bhub_id = $bhub['id'] ?? null;

            if (!$bhub_id) {
                return $this->result(false, null, null, null, 'BHUB mapping failed for: ' . json_encode($data->business_hub));
            }

            $payload = [
                "tracking_id" => $data->id,
                "cust_name" => trim(($data->landlordinfo->landlord_surname ?? '') . ' ' . ($data->landlordinfo->landlord_othernames ?? '')),
                "address" => $data->full_address ?? '',
                "lga" => $data->lga ?? '',
                "city" => $businessHubName,
                "state" => $data->state ?? '',
                "premises_use" => $data->use_of_premise ?? '',
                "phone_no" => $data->landlordinfo->landlord_telephone ?? $data->account->phone ?? '',
                "email" => $data->landlordinfo->landlord_email ?? $data->account->email ?? '',
                "region_id" => $region_id,
                "bhub_id" => $bhub_id,
                "service_center" => $data->service_center ?? '',
                "dss_id" => $data->dss ?? '',
                "id_type" => $data->landlordinfo->landlord_personal_identification ?? '',
                "id_no" => $data->landlordinfo->nin_number ?? '',
                "contact_name" => trim(($data->account->surname ?? '') . ' ' . ($data->account->firstname ?? '') . ' ' . ($data->account->other_name ?? '')),
                "contact_phone" => $data->account->phone ?? $data->landlordinfo->landlord_telephone ?? '',
                "contact_email" => $data->account->email ?? $data->landlordinfo->landlord_email ?? '',
            ];

            $createResponse = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Accept' => 'application/json',
            ])->post(self::BASE_URL . '/create', $payload);

            $responseData = $createResponse->json();
            $mapId = $responseData['data']['MAP ID'] ?? null;

            if (!$createResponse->successful() || !$mapId) {
                return $this->result(false, $createResponse->status(), $payload, $responseData, $this->apiErrorMessage($createResponse->status(), $responseData));
            }

            UploadHouses::where('id', $id)->update(['map_id' => $mapId]);

            $this->notifyCustomer($data, $mapId);

            return $this->result(true, $createResponse->status(), $payload, $responseData, 'Success') + ['map_id' => $mapId];

        } catch (\Throwable $e) {
            return $this->result(false, null, $payload, $responseData, 'An exception occurred while syncing the account') + ['error' => $e->getMessage()];
        }
    }

    private function notifyCustomer(UploadHouses $data, string $mapId): void
    {
        $customerEmail = $data->account->email ?? null;
        if (!$customerEmail) {
            return;
        }

        $customerName = trim(($data->account->surname ?? '') . ' ' . ($data->account->firstname ?? ''));
        $landlordEmail = $data->landlordinfo->landlord_email ?? null;

        // A mail failure must not undo or hide a MAP ID that was already saved
        try {
            Mail::raw("Dear {$customerName},\n\nYour meter processing with tracking ID {$data->id} has been successfully validated.\n\nYour MAP ID is: {$mapId}\n\nPlease proceed to the MSMS portal to complete your payment.\n\nhttps://msms.ibedc.com/\n\nThank you.", function ($message) use ($customerEmail, $landlordEmail) {
                $message->to($customerEmail);

                if ($landlordEmail) {
                    $message->cc($landlordEmail);
                }

                $message->subject('Meter Process Validated');
            });
        } catch (\Throwable $e) {
            Log::error('Failed to send MAP ID email', [
                'id' => $data->id,
                'map_id' => $mapId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * MSMS sometimes returns `message` (or `errors`) as an array, e.g. validation errors per field.
     * Flatten whatever it sends into one readable line.
     */
    private function apiErrorMessage(int $status, $responseData): string
    {
        if (!is_array($responseData)) {
            return "API failed (HTTP {$status})";
        }

        $parts = [];
        foreach (['message', 'errors', 'error'] as $key) {
            if (!isset($responseData[$key])) {
                continue;
            }
            $value = $responseData[$key];
            if (is_array($value)) {
                foreach ($value as $field => $msg) {
                    $msg = is_array($msg) ? implode(', ', array_map(fn($m) => is_scalar($m) ? $m : json_encode($m), $msg)) : $msg;
                    $parts[] = is_string($field) ? "{$field}: {$msg}" : $msg;
                }
            } elseif ($value !== '') {
                $parts[] = (string) $value;
            }
        }

        if (empty($parts)) {
            // No MAP ID and no message: show the raw response so nothing is hidden
            return "API failed (HTTP {$status}): " . json_encode($responseData);
        }

        return "(HTTP {$status}) " . implode(' | ', array_unique($parts));
    }

    private function result(bool $success, ?int $status, ?array $payload, $response, string $message): array
    {
        return compact('success', 'status', 'payload', 'response', 'message');
    }
}
