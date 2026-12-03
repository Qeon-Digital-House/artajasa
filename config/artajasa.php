<?php

/*
|--------------------------------------------------------------------------
| ArtaJasa (New Gate) — bersamaPayment
|--------------------------------------------------------------------------
|
| Every request is signed with HMAC-SHA256 over "{minified body}:{timestamp}",
| and AJ only answers whitelisted egress IPs: any other source is reset right
| after the TLS handshake. Never commit a secret key.
|
*/

return [
    // Gateway host and path prefix, given by AJ per acquirer. Not public:
    // set them in the environment, never here.
    'base_url' => env('ARTAJASA_BASE_URL', ''),
    'path_prefix' => env('ARTAJASA_PATH_PREFIX', ''),

    'acquirer_id' => env('ARTAJASA_ACQUIRER_ID', ''),
    'secret_key' => env('ARTAJASA_SECRET_KEY', ''),

    // hex (lowercase) is what AJ accepts; HEX and base64 are kept as fallbacks.
    'signature_encoding' => env('ARTAJASA_SIGNATURE_ENCODING', 'hex'),

    // Fallback transId.termId when the end-user's mobile number is unusable.
    'term_id' => env('ARTAJASA_TERM_ID', ''),

    // transId.channelId per origin of the transaction, values from AJ (not
    // public). Empty: no channelId is sent.
    'channel_ids' => [
        'web' => env('ARTAJASA_CHANNEL_ID_WEB', ''),
        'app' => env('ARTAJASA_CHANNEL_ID_APP', ''),
    ],

    // transId.subAcqId is only for an acquirer registered as an aggregator.
    'sub_acq_id_enabled' => filter_var(env('ARTAJASA_SUB_ACQ_ID_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'sub_acq_id' => env('ARTAJASA_SUB_ACQ_ID', ''),

    // Seconds. Inquiry is safe to repeat; a payment timeout that is too short
    // turns a paid bill into a suspect one.
    'inquiry_timeout' => (int) (env('ARTAJASA_INQUIRY_TIMEOUT') ?: 15),
    'timeout' => (int) (env('ARTAJASA_TIMEOUT') ?: 60),
    'connect_timeout' => (int) (env('ARTAJASA_CONNECT_TIMEOUT') ?: 10),

    // Redis connection holding the STAN and RRN counters (null: default).
    'redis_connection' => env('ARTAJASA_REDIS_CONNECTION') ?: null,

    // PLN Prepaid (45039) denominations registered at AJ, in rupiah, for
    // PlnPrepaid::assertRegistered(). Below 20.000 is refused anyway (RC 41).
    'pln_prepaid_denominations' => array_values(array_map('intval', array_filter(array_map('trim', explode(',', (string) env(
        'ARTAJASA_PLN_PREPAID_DENOMINATIONS',
        '20000,50000,100000,200000,500000,1000000,2500000,5000000,10000000,50000000'
    )))))),
];
