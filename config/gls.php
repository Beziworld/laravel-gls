<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Every connection is one ADE-Plus account: the WebAPI user name and
    | password issued by GLS Poland (access to WebAPI is enabled per user by
    | the GLS sales representative or IT department). "integrator" is the
    | optional integrator key; when set, adeLoginIntegrator is used instead
    | of adeLogin. The test environment (ade-test.gls-poland.com) has
    | separate accounts.
    |
    | Use Gls::connection('name') for another account and Gls::using([...])
    | for credentials stored at runtime, for example per tenant. Options
    | below "connections" are shared by every connection and can be
    | overridden in a connection.
    |
    */

    'default' => env('GLS_CONNECTION', 'default'),

    'connections' => [

        'default' => [
            'username' => env('GLS_USERNAME'),
            'password' => env('GLS_PASSWORD'),
            'integrator' => env('GLS_INTEGRATOR'),
        ],

        // 'second-account' => [
        //     'username' => env('GLS_SECOND_USERNAME'),
        //     'password' => env('GLS_SECOND_PASSWORD'),
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Environment and transport
    |--------------------------------------------------------------------------
    |
    | "sandbox" switches to https://ade-test.gls-poland.com. "endpoint"
    | overrides the address requests are posted to (for example a proxy);
    | the SOAP namespace still follows "sandbox". Calls are never retried
    | after connection errors.
    |
    */

    'sandbox' => (bool) env('GLS_SANDBOX', false),

    'endpoint' => env('GLS_ENDPOINT'),

    'timeout' => (int) env('GLS_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Documents
    |--------------------------------------------------------------------------
    |
    | Default label mode: roll_160x100_pdf, roll_160x100_vertical_pdf,
    | roll_160x100_zebra (ZPL), roll_160x100_zebra_300 (ZPL 300 dpi),
    | roll_160x100_datamax (DPL), one_label_on_a4_pdf,
    | one_label_on_a4_lt_pdf, one_label_on_a4_rt_pdf,
    | one_label_on_a4_lb_pdf, one_label_on_a4_rb_pdf, four_labels_on_a4_pdf
    | or four_labels_on_a4_right_pdf. Default pickup receipt mode:
    | with_barcodes, condensed or condensed_description_of_pickup.
    |
    */

    'label_mode' => env('GLS_LABEL_MODE', 'roll_160x100_pdf'),

    'receipt_mode' => env('GLS_RECEIPT_MODE', 'condensed'),

    /*
    |--------------------------------------------------------------------------
    | Session
    |--------------------------------------------------------------------------
    |
    | ADE sessions stay valid for 30 minutes after the last call and one user
    | can hold at most 10 of them. By default the session identifier is kept
    | in memory for the lifetime of the process, because the GLS guidelines
    | ask not to persist it. Set "session_store" to a cache store (for
    | example "redis") to share one session between workers; it is kept for
    | "session_ttl" seconds. Expired sessions are renewed transparently.
    |
    */

    'session_store' => env('GLS_SESSION_STORE'),

    'session_ttl' => (int) env('GLS_SESSION_TTL', 1500),

    // Time zone of the dates returned by ADE (pickup confirmation creation time).
    'timezone' => env('GLS_TIMEZONE', 'Europe/Warsaw'),

    /*
    |--------------------------------------------------------------------------
    | Retries and logging
    |--------------------------------------------------------------------------
    |
    | Connection errors, HTTP 429 and 5xx responses without a SOAP fault are
    | retried with an exponential delay for logins, reads, labels, receipts
    | and dictionaries (attempts is the total number of tries, 1 disables
    | retrying; "retry" can be overridden per connection). Adding and deleting
    | consignments, pickup confirmations and courier orders are never
    | retried.
    |
    | Set a log channel to record the method, URL, status and duration of
    | every request of every connection. SOAP bodies, sessions and
    | credentials are never logged.
    |
    */

    'retry' => [
        'attempts' => (int) env('GLS_RETRY_ATTEMPTS', 3),
        'sleep' => (int) env('GLS_RETRY_SLEEP', 200),
    ],

    'log' => [
        'channel' => env('GLS_LOG_CHANNEL'),
    ],

];
