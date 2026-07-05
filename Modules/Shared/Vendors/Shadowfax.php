<?php

namespace Modules\Shared\Vendors;

use Modules\Shared\Vendors\VendorParent;
use Illuminate\Support\Facades\Http;
use Barryvdh\Debugbar\Facades\Debugbar;
use Modules\B2C\Models\Shipment;
use Modules\B2C\Models\ShipmentVendorSync;
use Modules\B2C\Models\WarehouseLocation;
use Modules\Shared\Helpers\Helper as SharedHelper;
use Modules\B2C\Helpers\Helper as B2CHelper;

class Shadowfax extends VendorParent
{
    public function __construct($vendorId)
    {
        parent::__construct($vendorId);

        // Shadowfax uses static Token authentication. The staging/production API
        // keys are shared by the Shadowfax team and stored in the environment.
        $this->config = [
            'SHADOWFAX_BASE_URL' => $this->isLocal
                ? env('SHADOWFAX_STAGE_BASE_URL', 'https://dale.staging.shadowfax.in/api')
                : env('SHADOWFAX_PROD_BASE_URL', 'https://dale.shadowfax.in/api'),
            'SHADOWFAX_TOKEN' => $this->isLocal ? env('SHADOWFAX_STAGE_TOKEN') : env('SHADOWFAX_PROD_TOKEN'),
        ];
    }

    /**
     * Shadowfax authenticates with a static Token issued by their team, so there
     * is no token generation/refresh flow (unlike vendors with an auth endpoint).
     */
    public function getToken()
    {
        return $this->config['SHADOWFAX_TOKEN'];
    }

    protected function getAuthorizationHeader()
    {
        // The Authorization value itself must contain the word "Token".
        return [
            'Content-Type' => 'application/json',
            'Authorization' => 'Token ' . $this->getToken(),
        ];
    }

    protected function url(string $path): string
    {
        return rtrim($this->config['SHADOWFAX_BASE_URL'], '/') . '/' . ltrim($path, '/');
    }

    /**
     * Map a Shadowfax status_id to the internal shipment status code.
     * Statuses that only represent order creation / intermediate noise are mapped
     * to 'NP' so they are not persisted as showable history.
     */
    protected function mapStatus(string $statusId): string
    {
        $statusId = strtolower(trim($statusId));

        $map = [
            // Order created / not showable
            'new' => 'NP',
            'pincode_updated' => 'NP',
            'item_misrouted' => 'NP',

            // Pickup lifecycle
            'received_from_client_warehouse' => 'PKD',
            'picked' => 'PKD',
            'assigned_for_seller_pickup' => 'OFP',
            'assigned_for_pickup' => 'OFP',
            'ofp' => 'OFP',

            // Forward transit
            'recd_at_rev_hub' => 'INT',
            'item_manifested' => 'INT',
            'bag_in_transit' => 'INT',
            'bag_received' => 'INT',
            'bag_received_at_via' => 'INT',
            'recd_at_fwd_hub' => 'INT',
            'recd_at_fwd_dc' => 'RAB',
            'assigned_for_delivery' => 'INT',

            // Delivery
            'ofd' => 'OFD',
            'delivered' => 'DLV',

            // NDR / undelivered
            'cid' => 'UND',
            'nc' => 'UND',
            'na' => 'UND',
            'reopen_ndr' => 'UND',
            'cancelled_by_customer' => 'UND',
            'cancelled_by_seller' => 'UND',
            'seller_initiated_delay' => 'UND',
            'seller_not_contactable' => 'UND',
            'pickup_not_attempted' => 'UND',
            'on_hold' => 'UND',
            'pickup_on_hold' => 'UND',
            'lost' => 'UND',

            // Return to origin / seller
            'rts' => 'RTOSR',
            'rto' => 'RTOSR',
            'rts_in_process' => 'RTI',
            'rto_in_process' => 'RTI',
            'in_transit_return' => 'RTI',
            'recd_at_dc_rts' => 'RTI',
            'rts_ofd' => 'RTI',
            'rts_nd' => 'RTI',
            'rto_nd' => 'RTI',
            'rts_d' => 'RTD',
            'rto_d' => 'RTD',
        ];

        return $map[$statusId] ?? 'NP';
    }

    /**
     * Extract a human readable error message from a Shadowfax response body.
     */
    protected function normalizeShadowfaxError(array $json, string $default = 'Unknown Shadowfax error')
    {
        // Order create/update failures: {message: "Failure", errors: "..."|[...]|{...}}
        if (isset($json['errors']) && !empty($json['errors'])) {
            $errors = $json['errors'];
            if (is_string($errors)) {
                return $errors;
            }
            if (is_array($errors)) {
                $isList = array_keys($errors) === range(0, count($errors) - 1);
                if ($isList) {
                    return implode(', ', array_map(function ($e) {
                        return is_string($e) ? $e : json_encode($e);
                    }, $errors));
                }
                return json_encode($errors);
            }
        }

        // Cancel API: {responseMsg: "...", responseCode: ...}
        if (!empty($json['responseMsg']) && is_string($json['responseMsg'])) {
            return $json['responseMsg'];
        }

        // Auth/token errors: {detail: "Invalid token."}
        if (!empty($json['detail']) && is_string($json['detail'])) {
            return $json['detail'];
        }

        // Generic {message: "..."} (ignore the bare "Failure" marker)
        if (!empty($json['message']) && is_string($json['message']) && strtolower($json['message']) !== 'failure') {
            return $json['message'];
        }

        return $default;
    }

    public function getCouriers()
    {
        return [
            'success' => true,
            'data' => [
                [
                    'courierId' => 4,
                    'courierName' => 'Shadowfax',
                    'logoUrl' => 'https://b2ccore.onlinexpress.co.in/images/shadowfax.png'
                ]
            ]
        ];
    }

    public function addWarehouse(WarehouseLocation $warehouseData)
    {
        // Shadowfax does not expose a warehouse registration API; the warehouse is
        // described inline (address + unique_code) on every order request.
        Debugbar::info('[SHADOWFAX] addWarehouse called & skipped as API not present');
        return [
            'success' => true,
            'data' => null,
            'error' => null
        ];
    }

    public function updateWarehouse(WarehouseLocation $warehouseData, $fshipWarehouseId)
    {
        Debugbar::info('[SHADOWFAX] updateWarehouse called & skipped as API not present');
        return [
            'success' => true,
            'data' => null,
            'error' => null
        ];
    }

    public function createForwardOrder(Shipment $shipment, $fshipVendorId)
    {
        try {
            if (empty($this->getToken())) {
                return ['success' => false, 'error' => 'Shadowfax API token not configured', 'data' => null];
            }

            $buyer = $shipment->delivery_location;
            $pickupLocation = $shipment->pickup_location;

            if (!$buyer || !$pickupLocation) {
                return [
                    'success' => false,
                    'error' => 'Missing shipment pickup or delivery location',
                    'data' => null
                ];
            }

            $paymentMode = strtoupper($shipment->payment_type ?? 'PREPAID') === 'COD' ? 'COD' : 'Prepaid';
            $totalValue = $shipment->invoice_amount ?? $shipment->total_rate ?? 0;
            $codAmount = $paymentMode === 'COD' ? $totalValue : 0;

            // Shadowfax expects weights in grams.
            $actualWeightGrams = (float)($shipment->total_weight ?? 0.5) * 1000;
            if ($actualWeightGrams <= 0) {
                $actualWeightGrams = 500;
            }
            $length = (float)($shipment->dimensions->length ?? 0);
            $breadth = (float)($shipment->dimensions->width ?? 0);
            $height = (float)($shipment->dimensions->height ?? 0);
            $volumetricWeightGrams = ($length * $breadth * $height) > 0
                ? (($length * $breadth * $height) / 5000) * 1000
                : $actualWeightGrams;

            $products = [];
            if (method_exists($shipment, 'products') && $shipment->products()->exists()) {
                foreach ($shipment->products as $product) {
                    $products[] = [
                        'client_sku_id' => $product->sku ?? '',
                        'sku_name' => $product->product_name ?? ($product->sku ?? 'Product'),
                        'category' => $product->category ?? '',
                        'price' => (float)($product->unit_price ?? ($product->sale_price ?? 0)),
                    ];
                }
            }
            if (empty($products)) {
                $products[] = [
                    'client_sku_id' => '',
                    'sku_name' => $shipment->order_id ?? 'Product',
                    'category' => '',
                    'price' => (float)$totalValue,
                ];
            }

            $customerDetails = [
                'name' => $buyer->receiver ?? '',
                'contact' => (string)($buyer->mobile ?? ''),
                'alternate_contact' => (string)($buyer->office_mobile ?? ''),
                'address_line_1' => $buyer->address ?? '',
                'address_line_2' => $buyer->address_line2 ?? '',
                'city' => $buyer->city ?? '',
                'state' => $buyer->state ?? '',
                'pincode' => (int)($buyer->pin ?? 0),
                'latitude' => $buyer->latitude ?? null,
                'longitude' => $buyer->longitude ?? null,
            ];

            $pickupDetails = [
                'name' => $pickupLocation->receiver ?? $pickupLocation->warehouse_name ?? ($this->vendor->name ?? ''),
                'contact' => (string)($pickupLocation->mobile ?? ''),
                'address_line_1' => $pickupLocation->address_line1 ?? '',
                'address_line_2' => $pickupLocation->address_line2 ?? '',
                'city' => $pickupLocation->city ?? '',
                'state' => $pickupLocation->state ?? '',
                'pincode' => (int)($pickupLocation->pin ?? 0),
                'latitude' => $pickupLocation->latitude ?? null,
                'longitude' => $pickupLocation->longitude ?? null,
            ];

            // For a forward warehouse order the RTO location is the pickup warehouse.
            $rtoDetails = $pickupDetails;

            $payload = [
                'order_type' => 'warehouse',
                'order_details' => [
                    'client_order_id' => $shipment->order_id,
                    'actual_weight' => $actualWeightGrams,
                    'volumetric_weight' => $volumetricWeightGrams,
                    'product_value' => (float)$totalValue,
                    'payment_mode' => $paymentMode,
                    'cod_amount' => (float)$codAmount,
                    'total_amount' => (float)$totalValue,
                    'order_service' => 'regular',
                ],
                'customer_details' => $customerDetails,
                'pickup_details' => $pickupDetails,
                'rto_details' => $rtoDetails,
                'product_details' => $products,
            ];

            Debugbar::info('[SHADOWFAX] Create Order Request', ['url' => $this->url('/v3/clients/orders/'), 'payload' => $payload]);

            $response = Http::withHeaders($this->getAuthorizationHeader())
                ->post($this->url('/v3/clients/orders/'), $payload);

            $json = $response->json() ?: [];
            Debugbar::info('[SHADOWFAX] Create Order Response', ['status' => $response->status(), 'body' => $json]);

            if (!empty($json['message']) && strtolower($json['message']) === 'success' && !empty($json['data']['awb_number'])) {
                $awb = $json['data']['awb_number'];
                $shipResponse = $this->afterShipWork($shipment, $shipment->order_id, $awb);
                if (empty($shipResponse['success']) || !$shipResponse['success']) {
                    Debugbar::error('[SHADOWFAX] afterShipWork failed: ' . ($shipResponse['message'] ?? 'Unknown error'));
                    return [
                        'success' => false,
                        'error' => '[SHADOWFAX] afterShipWork failed: ' . ($shipResponse['message'] ?? 'Unknown error'),
                        'data' => $json
                    ];
                }

                return [
                    'success' => true,
                    'data' => $json,
                    'error' => null
                ];
            }

            return [
                'success' => false,
                'error' => $this->normalizeShadowfaxError($json, 'Failed to create Shadowfax shipment'),
                'data' => $json
            ];
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] Create Order Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null
            ];
        }
    }

    public function getShippingLabelData($fshipWaybillNumber)
    {
        return [
            'success' => false,
            'error' => 'Shadowfax does not expose a shipping label download API in the unified API',
            'data' => null
        ];
    }

    public function cancelOrder(string $fshipwaybill, string $reason)
    {
        try {
            if (empty($this->getToken())) {
                return ['success' => false, 'error' => 'Shadowfax API token not configured', 'data' => null];
            }

            $payload = [
                'request_id' => $fshipwaybill,
                'cancel_remarks' => $reason,
            ];

            Debugbar::info('[SHADOWFAX] Cancel Order Request', ['url' => $this->url('/v3/clients/orders/cancel/'), 'payload' => $payload]);

            $response = Http::withHeaders($this->getAuthorizationHeader())
                ->post($this->url('/v3/clients/orders/cancel/'), $payload);

            $json = $response->json() ?: [];
            Debugbar::info('[SHADOWFAX] Cancel Order Response', ['status' => $response->status(), 'body' => $json]);

            // 200 = cancelled, 304 = queued for cancellation (both treated as success).
            $responseCode = (int)($json['responseCode'] ?? $response->status());

            if (in_array($responseCode, [200, 304], true)) {
                $shipment = Shipment::where('vendor_tracking_no', $fshipwaybill)->first();
                if ($shipment) {
                    $requestData = [
                        'shipment_id' => $shipment->id,
                        'lr_no' => $shipment->lr_no,
                        'vendor_waybill' => $fshipwaybill,
                        'run_date' => now()->toDateString(),
                        'run_time' => now()->format('H:i:s'),
                        'status_code' => 'CNC',
                        'vendor_status' => $reason,
                        'vendor_id' => $this->vendorId,
                        'updated_by' => $this->userName,
                        'location' => '',
                        'receiver_name' => '',
                        'receiver_mobile' => '',
                        'isshowable' => true,
                    ];
                    $request = new \Illuminate\Http\Request($requestData);
                    $updateResponse = SharedHelper::updateShipmentStatus($request);
                    if (empty($updateResponse['success']) || !$updateResponse['success']) {
                        Debugbar::error('[SHADOWFAX] Cancellation status update failed: ' . ($updateResponse['message'] ?? 'Unknown error'));
                        return [
                            'success' => false,
                            'error'   => '[SHADOWFAX] Cancellation status update failed: ' . ($updateResponse['message'] ?? 'Unknown error')
                        ];
                    }
                }

                return [
                    'success' => true,
                    'data' => $json,
                    'error' => null
                ];
            }

            return [
                'success' => false,
                'error' => $this->normalizeShadowfaxError($json, 'Failed to cancel Shadowfax shipment'),
                'data' => $json
            ];
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] Cancel Order Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null
            ];
        }
    }

    public function shipOrder(int $apiOrderId, int $courierId)
    {
        // Shadowfax does not require an explicit ship call; the order is live on creation.
        return ['success' => true];
    }

    public function registerPickup($waybills, $pickupLocationId)
    {
        // Shadowfax auto-schedules pickups from the order's pickup details, so there
        // is no explicit pickup registration API. Record it locally.
        $pickupOrderId = 'PU' . time() . rand(1000, 9999);

        $this->afterRegisterPickupWork($waybills, $pickupOrderId, $pickupLocationId);

        return [
            'success' => true,
            'error' => null,
            'pickup_order_id' => $pickupOrderId,
            'data' => "Pickup registered with ID: {$pickupOrderId}"
        ];
    }

    public function trackingHistory(string $waybill)
    {
        try {
            if (empty($this->getToken())) {
                return ['success' => false, 'error' => 'Shadowfax API token not configured', 'data' => null];
            }

            $url = $this->url('/v4/clients/orders/' . $waybill . '/track/');
            Debugbar::info('[SHADOWFAX] Tracking Request', ['url' => $url]);

            $response = Http::withHeaders($this->getAuthorizationHeader())->get($url);

            $json = $response->json() ?: [];
            Debugbar::info('[SHADOWFAX] Tracking Response', ['status' => $response->status(), 'body' => $json]);

            $trackEvents = $json['tracking_details'] ?? [];

            if (!empty($json['message']) && strtolower($json['message']) === 'success' && !empty($trackEvents)) {
                $history = [];
                foreach ($trackEvents as $event) {
                    $history[] = [
                        'status' => $event['status'] ?? null,
                        'status_code' => $this->mapStatus($event['status_id'] ?? ''),
                        'location' => $event['location'] ?? null,
                        'remark' => $event['remarks'] ?? null,
                        'vendor_status' => $event['status_id'] ?? null,
                        'timestamp' => $event['created'] ?? null,
                        'raw' => $event
                    ];
                }

                usort($history, function ($a, $b) {
                    return strtotime($b['timestamp']) <=> strtotime($a['timestamp']);
                });

                return [
                    'success' => true,
                    'data' => [
                        'awb' => $waybill,
                        'current_status' => $history[0] ?? null,
                        'history' => $history,
                        'raw' => $json
                    ],
                    'error' => null
                ];
            }

            return [
                'success' => false,
                'error' => $this->normalizeShadowfaxError($json, 'No tracking data found'),
                'data' => $json
            ];
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] Tracking Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null
            ];
        }
    }

    public function statusSync(array $waybills)
    {
        $errorMessages = '';
        $successMessages = '';

        date_default_timezone_set('Asia/Kolkata');

        foreach ($waybills as $waybill) {
            $shipment = null;
            $syncStatus = 'error';
            $lastStatusCode = null;
            $error = null;
            $responseBody = null;
            $latestStatus = null;
            $incrementRetry = false;
            $normalizedHistory = [];

            try {
                $shipment = Shipment::where('vendor_tracking_no', $waybill)->first();
                if (!$shipment) {
                    $errorMessages .= "Shipment not found for waybill: {$waybill}\n";
                    continue;
                }

                if (empty($this->getToken())) {
                    throw new \Exception('Shadowfax API token not configured');
                }

                $url = $this->url('/v4/clients/orders/' . $waybill . '/track/');
                Debugbar::info('[SHADOWFAX] statusSync API Request', ['url' => $url]);

                $response = Http::withHeaders($this->getAuthorizationHeader())->get($url);
                $json = $response->json() ?: [];
                $responseBody = json_encode($json);

                $trackEvents = $json['tracking_details'] ?? [];

                if (empty($json['message']) || strtolower($json['message']) !== 'success' || empty($trackEvents)) {
                    $error = $this->normalizeShadowfaxError($json, 'No tracking data available');
                    $errorMessages .= "Failed for {$waybill}: {$error}\n";
                    $incrementRetry = true;
                    throw new \Exception($error);
                }

                foreach ($trackEvents as $event) {
                    $rawStatusId = trim((string)($event['status_id'] ?? ''));
                    $statusCode = $this->mapStatus($rawStatusId);
                    if ($statusCode === '') {
                        $statusCode = 'NP';
                    }

                    $timestamp = $event['created'] ?? null;
                    $date = date('Y-m-d');
                    $time = date('H:i');
                    if ($timestamp && strtotime($timestamp)) {
                        $date = date('Y-m-d', strtotime($timestamp));
                        $time = date('H:i', strtotime($timestamp));
                    }

                    $normalizedHistory[] = (object)[
                        'shipment_id' => $shipment->id,
                        'lr_no' => $shipment->lr_no,
                        'vendor_tracking_no' => $waybill,
                        'run_date' => $date,
                        'run_time' => $time,
                        'delivery_date' => $date,
                        'delivery_time' => $time,
                        'status_code' => $statusCode,
                        'reason' => $event['remarks'] ?? null,
                        'vendor_status' => $event['status'] ?? $rawStatusId,
                        'vendor_id' => $this->vendorId,
                        'updated_by' => $this->userName ?? 'System',
                        'location' => $event['location'] ?? null,
                        'receiver_name' => '',
                        'receiver_mobile' => '',
                        'isshowable' => $statusCode !== 'NP'
                    ];

                    if ($statusCode !== 'NP') {
                        $latestStatus = $statusCode;
                    }
                }

                $dbSyncResp = $this->syncNormalizedStatusHistory($normalizedHistory);
                if (!empty($dbSyncResp->successMessages)) {
                    $successMessages .= $dbSyncResp->successMessages;
                }
                if (!empty($dbSyncResp->errorMessages)) {
                    $errorMessages .= $dbSyncResp->errorMessages;
                }

                if ($latestStatus) {
                    $shipment->status_code = $latestStatus;
                    $shipment->save();
                    $syncStatus = 'success';
                    $lastStatusCode = $latestStatus;
                    $successMessages .= "Updated {$waybill}\n";
                } else {
                    $error = 'No valid mapped status';
                    $errorMessages .= "Failed for {$waybill}: {$error}\n";
                }
            } catch (\Exception $e) {
                $error = $error ?? $e->getMessage();
                $errorMessages .= "Error for {$waybill}: {$error}\n";
                Debugbar::error('[SHADOWFAX] statusSync Exception for ' . $waybill . ': ' . $error);
            }

            if ($shipment) {
                $syncRecord = ShipmentVendorSync::updateOrCreate(
                    ['shipment_id' => $shipment->id, 'vendor_id' => $this->vendorId],
                    [
                        'vendor_waybill' => $waybill,
                        'sync_status' => $syncStatus,
                        'last_sync_status_code' => $lastStatusCode,
                        'sync_error' => $error,
                        'last_vendor_response' => $responseBody,
                    ]
                );
                if ($incrementRetry) {
                    $syncRecord->increment('retry_count');
                }
            }
        }

        Debugbar::info('[SHADOWFAX] statusSync Completed', ['success' => $successMessages, 'error' => $errorMessages]);
        return 'SUCCESS: ' . $successMessages . ' ERRORS: ' . $errorMessages;
    }

    public function shipmentSummary(string $waybill)
    {
        if (empty($this->getToken())) {
            Debugbar::error('[SHADOWFAX] shipmentSummary Token unavailable');
            return [
                'success' => false,
                'error' => 'Shadowfax API token not configured',
                'data' => null
            ];
        }

        $url = $this->url('/v4/clients/orders/' . $waybill . '/track/');

        try {
            Debugbar::info('[SHADOWFAX] shipmentSummary API Request', ['url' => $url]);
            $response = Http::withHeaders($this->getAuthorizationHeader())->get($url);
            $json = $response->json() ?: [];
            Debugbar::info('[SHADOWFAX] shipmentSummary Response', ['status' => $response->status(), 'body' => $json]);

            $trackEvents = $json['tracking_details'] ?? [];

            if (!empty($json['message']) && strtolower($json['message']) === 'success' && !empty($trackEvents)) {
                $history = [];

                foreach ($trackEvents as $event) {
                    $history[] = [
                        'status' => $event['status'] ?? null,
                        'status_code' => $this->mapStatus($event['status_id'] ?? ''),
                        'location' => $event['location'] ?? null,
                        'remark' => $event['remarks'] ?? null,
                        'update_time' => $event['created'] ?? null,
                        'raw' => $event
                    ];
                }

                usort($history, function ($a, $b) {
                    return strtotime($b['update_time']) <=> strtotime($a['update_time']);
                });

                return [
                    'success' => true,
                    'data' => [
                        'awb' => $waybill,
                        'current_status' => $history[0] ?? null,
                        'history' => $history
                    ],
                    'error' => null
                ];
            }

            return [
                'success' => false,
                'error' => $this->normalizeShadowfaxError($json, 'No tracking data found'),
                'data' => $json
            ];
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] shipmentSummary Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null
            ];
        }
    }

    public function rateCalculator(array $params)
    {
        return [
            'success' => false,
            'error' => 'rateCalculator is not supported for Shadowfax',
            'data' => null
        ];
    }

    public function pincodeServiceability(string $sourcePincode, string $destinationPincode)
    {
        // Shadowfax exposes a real serviceability API. Only an explicit "not
        // serviceable" response yields No; API errors fall back to Yes since the
        // order create call performs the authoritative serviceability check.
        $delivery = $this->checkServiceability($destinationPincode, 'customer_delivery');
        $pickup = $this->checkServiceability($sourcePincode, 'warehouse_pickup');

        $deliveryServiceable = $delivery === false ? 'No' : 'Yes';
        $pickupServiceable = $pickup === false ? 'No' : 'Yes';

        return [
            'success' => true,
            'data' => [
                'Pickup' => $pickupServiceable,
                B2CHelper::getForwardOrderType() => $deliveryServiceable,
                B2CHelper::getCodPaymentType() => $deliveryServiceable
            ],
            'error' => null
        ];
    }

    /**
     * @return bool|null true if serviceable, false if explicitly not serviceable,
     *                   null if it could not be determined (API error / bad response).
     */
    protected function checkServiceability(string $pincode, string $service)
    {
        try {
            if (empty($this->getToken())) {
                return null;
            }

            $response = Http::withHeaders($this->getAuthorizationHeader())
                ->get($this->url('/v1/clients/serviceability/'), [
                    'service' => $service,
                    'page' => 1,
                    'count' => 25,
                    'pincodes' => $pincode,
                ]);

            $json = $response->json();
            Debugbar::info('[SHADOWFAX] Serviceability Response', ['service' => $service, 'pincode' => $pincode, 'body' => $json]);

            // Successful serviceability responses are a plain list of pincode objects.
            if (!is_array($json) || isset($json['message']) || isset($json['status'])) {
                return null;
            }

            foreach ($json as $entry) {
                if (is_array($entry) && isset($entry['code']) && (string)$entry['code'] === (string)$pincode) {
                    return !empty($entry['services']);
                }
            }

            return false;
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] Serviceability Exception: ' . $e->getMessage());
            return null;
        }
    }

    public function reattemptOrder(Shipment $shipment, $reattemptDate, $remarks)
    {
        try {
            if (empty($this->getToken())) {
                return ['success' => false, 'error' => 'Shadowfax API token not configured', 'data' => null];
            }

            $awb = $shipment->vendor_tracking_no;
            if (empty($awb)) {
                return ['success' => false, 'error' => 'Shipment does not have a Shadowfax waybill', 'data' => null];
            }

            $delivery = $shipment->delivery_location;

            // Re-open the NDR so the shipment is re-attempted for delivery.
            $payload = [
                'awb_number' => $awb,
                'status_update' => [
                    'status' => 'reopen_ndr'
                ]
            ];

            if ($delivery) {
                $payload['delivery_details'] = [
                    'contact' => (string)($delivery->mobile ?? $delivery->office_mobile ?? ''),
                    'alternate_contact' => (string)($delivery->office_mobile ?? ''),
                    'customer_address' => $delivery->address ?? '',
                    'pincode' => (int)($delivery->pin ?? 0),
                    'latitude' => $delivery->latitude ?? null,
                    'longitude' => $delivery->longitude ?? null,
                ];
            }

            Debugbar::info('[SHADOWFAX] Reattempt Request', ['url' => $this->url('/v3/clients/order_update/'), 'payload' => $payload, 'remarks' => $remarks]);

            $response = Http::withHeaders($this->getAuthorizationHeader())
                ->post($this->url('/v3/clients/order_update/'), $payload);

            $json = $response->json() ?: [];
            Debugbar::info('[SHADOWFAX] Reattempt Response', ['status' => $response->status(), 'body' => $json]);

            $message = $json['message'] ?? '';
            if ($response->successful() && is_string($message) && stripos($message, 'accept') !== false) {
                return ['success' => true, 'data' => $json, 'error' => null];
            }

            return [
                'success' => false,
                'error' => $this->normalizeShadowfaxError($json, 'Failed to initiate Shadowfax reattempt'),
                'data' => $json
            ];
        } catch (\Exception $e) {
            Debugbar::error('[SHADOWFAX] Reattempt Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null
            ];
        }
    }
}
