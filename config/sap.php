<?php

return [

    /*
    | Which SapGateway implementation is bound.
    |
    | "fake": in-memory simulator. Refused when APP_ENV=production.
    | "service_layer": SAP Business One Service Layer. Production receipts
    | and production order lookups go to SAP; stock transfers are not
    | connected yet and are refused (see docs/conector-sap.md).
    */
    'driver' => env('SAP_DRIVER', 'fake'),

    /*
    | Warehouse codes. 04 and 05 come from the business definition and
    | still have to be checked against the real SAP company (DP-09).
    */
    'warehouses' => [
        'production_receipt' => env('SAP_RECEIPT_WAREHOUSE', '04'),
        'transfer_from' => env('SAP_TRANSFER_FROM_WAREHOUSE', '04'),
        'transfer_to' => env('SAP_TRANSFER_TO_WAREHOUSE', '05'),
        // Non-conforming warehouse: where quality sends the pallets it holds (from 04).
        'non_conforming' => env('SAP_NON_CONFORMING_WAREHOUSE', '11C'),
    ],

    /*
    | Reconciliation of documents whose outcome is unknown. Nothing is sent
    | again on its own: a person retries it (Reintentar envío), and only after
    | SAP proved it does not exist AND resend_after_minutes passed since the
    | last send (longer than the SAP timeout, so a slow original cannot still
    | land). max_send_attempts is no longer used.
    */
    'reconciliation' => [
        'resend_after_minutes' => (int) env('SAP_RESEND_AFTER_MINUTES', 10),
        'max_send_attempts' => (int) env('SAP_MAX_SEND_ATTEMPTS', 3),
        'stale_sending_minutes' => (int) env('SAP_STALE_SENDING_MINUTES', 5),
        'requeue_after_minutes' => (int) env('SAP_REQUEUE_AFTER_MINUTES', 2),
        'check_every_minutes' => (int) env('SAP_CHECK_EVERY_MINUTES', 5),
    ],

    /*
    | Service Layer. The credentials come from SAP_API_URL_<ENV>,
    | SAP_COMPANY_<ENV>, SAP_USER_<ENV> and SAP_PASSWORD_<ENV>, where <ENV>
    | is SAP_ENVIRONMENT (DEV by default). Secrets only from the environment,
    | never logged. The URL is the Service Layer root, e.g.
    | https://servidor:50000/b1s/v1
    */
    'environment' => strtoupper((string) env('SAP_ENVIRONMENT', 'DEV')),

    'service_layer' => [
        'base_url' => env('SAP_API_URL_'.strtoupper((string) env('SAP_ENVIRONMENT', 'DEV'))),
        'company_db' => env('SAP_COMPANY_'.strtoupper((string) env('SAP_ENVIRONMENT', 'DEV'))),
        'username' => env('SAP_USER_'.strtoupper((string) env('SAP_ENVIRONMENT', 'DEV'))),
        'password' => env('SAP_PASSWORD_'.strtoupper((string) env('SAP_ENVIRONMENT', 'DEV'))),
        'verify_tls' => (bool) env('SAP_SL_VERIFY_TLS', true),
        'timeout_seconds' => (int) env('SAP_SL_TIMEOUT', 30),
    ],

    /*
    | Production receipt (InventoryGenEntries) fixed values.
    |
    | correlation_field: header field that carries the request_uuid, so a
    | receipt can be found after a timeout and is never created twice. It
    | must exist in SAP (a user field on the receipt header, alphanumeric
    | 36). If it does not, SAP rejects the receipt and nothing is created.
    */
    /*
    | Production orders are only brought for finished products: the ones
    | whose item code (ItemNo) starts with this prefix.
    */
    'order_item_prefix' => env('SAP_ORDER_ITEM_PREFIX', 'PT'),

    /*
    | Items.BarCode holds the unit's EAN-13. The box label prints an EAN-14
    | made from it: this indicator digit (1 to 8), the first 12 digits of the
    | EAN-13 and a new check digit. A code that already has 14 digits is used
    | as it is.
    */
    'box_gtin_indicator' => (int) env('SAP_BOX_GTIN_INDICATOR', 1),

    'receipt' => [
        'correlation_field' => env('SAP_RECEIPT_CORRELATION_FIELD', 'U_TRZ_UUID'),
        'costing_code' => env('SAP_RECEIPT_COSTING_CODE', 'PCC'),
        'costing_code2' => env('SAP_RECEIPT_COSTING_CODE2', 'PRODUCCI'),
        'costing_code3' => env('SAP_RECEIPT_COSTING_CODE3', 'ANTIOQUI'),
    ],

    /*
    | Stock transfer 04 → 05 (StockTransfers). Always the same business
    | partner and distribution rules; the warehouses come from
    | sap.warehouses.
    */
    'transfer' => [
        'card_code' => env('SAP_TRANSFER_CARD_CODE', 'P811022882'),
        'distribution_rule' => env('SAP_TRANSFER_DISTRIBUTION_RULE', 'PCC'),
        'distribution_rule2' => env('SAP_TRANSFER_DISTRIBUTION_RULE2', 'PRODUCCI'),
        'distribution_rule3' => env('SAP_TRANSFER_DISTRIBUTION_RULE3', 'ANTIOQUI'),
    ],

];
