# rrq/artajasa

Laravel package for the ArtaJasa **New Gate bersamaPayment** API: a signed
HTTP client and the billers RRQ sells.

| Biller | billerId | APIs (AJ appendix) | `recovery()` |
|---|---|---|---|
| PLN Postpaid | `45040` | inquiry, payment | `none` |
| PLN Non Taglis | `45041` | inquiry, payment | `none` |
| PLN Prepaid (token) | `45039` | inquiry, payment, advice | `advice` |
| BPJS Kesehatan ("BPJS Keluarga") | `45006` | inquiry, payment | `none` |

There is **no status API** for these billers, and **no reversal** for BPJS
(both confirmed by AJ). `recovery()`
says what the host can do with a payment that got no clear answer: resend it
to `advice`, or nothing (`none`: settle it from AJ or the H+1
reconciliation report). Advice only settles a bill on RC 00; any other answer,
05 included, leaves it unknown.

The package is protocol only: signing, transId, request bodies per biller,
reading billInfo, receipts and response-code verdicts. Orders, persistence,
recovery scheduling and the customer-facing flow live in the host
application (`rrq-topup`).

## Install

```json
"repositories": {
    "artajasa": { "type": "vcs", "url": "https://github.com/Qeon-Digital-House/artajasa.git" }
},
"require": { "rrq/artajasa": "^2.0" }
```

The service provider is auto-discovered. Publish the config if the app needs
its own copy:

```bash
php artisan vendor:publish --tag=artajasa-config
```

## Configuration (`config/artajasa.php`)

| Key | Env | Notes |
|---|---|---|
| `base_url` | `ARTAJASA_BASE_URL` | gateway host from AJ (sandbox / production) |
| `path_prefix` | `ARTAJASA_PATH_PREFIX` | path prefix from AJ, per acquirer; the API name is appended (`…/inquiry`) |
| `acquirer_id`, `secret_key` | `ARTAJASA_ACQUIRER_ID`, `ARTAJASA_SECRET_KEY` | **never commit the secret** |
| `signature_encoding` | `ARTAJASA_SIGNATURE_ENCODING` | `hex` (lowercase, what AJ accepts) |
| `term_id` | `ARTAJASA_TERM_ID` | fallback when the end-user's mobile number is unusable |
| `channel_ids.web` / `.app` | `ARTAJASA_CHANNEL_ID_WEB` / `_APP` | channelId per origin, from AJ; empty sends none |
| `sub_acq_id_enabled`, `sub_acq_id` | | aggregators only; off |
| `inquiry_timeout`, `timeout`, `connect_timeout` | | seconds |
| `redis_connection` | `ARTAJASA_REDIS_CONNECTION` | STAN / RRN counters, default connection when empty |
| `pln_prepaid_denominations` | `ARTAJASA_PLN_PREPAID_DENOMINATIONS` | registered denominations, for `PlnPrepaid::assertRegistered()` |

Host, path prefix, channel IDs, acquirer ID and secret are given by AJ and are
**not public**: keep them in the host application's environment, never in this
repository. AJ only answers whitelisted egress IPs; any other source is reset
after the TLS handshake.

## Usage

```php
use Rrq\ArtaJasa\Billers\Billers;
use Rrq\ArtaJasa\Client;
use Rrq\ArtaJasa\ResponseCode;
use Rrq\ArtaJasa\TermId;

$client = app(Client::class);
$biller = Billers::fromProviderCode('45039:50000'); // product_group.provider_code
$termId = TermId::fromMobile('081234567890');        // 6281234567890, or null → config term_id

$inquiry = $client->inquiry([
    'billerId' => $biller->billerId(),
    'transId' => $client->newTransId('web', $termId),
    'transData' => $biller->inquiryTransData('512345678901', '1'),
]);

if (ResponseCode::inquirySucceeded($inquiry)) {
    $amounts = $biller->amounts($inquiry['body']);   // bill_amount, admin_fee, total_amount
    $details = $biller->details($inquiry['body']['billInfo'] ?? []);

    $body = $biller->paymentBody($inquiry['body'], $client->newTransId('web', $termId));
    $payment = $client->payment($body);               // store $body first: recovery repeats it

    switch (ResponseCode::paymentVerdict($payment)) {
        case ResponseCode::VERDICT_SUCCESS: $receipt = $biller->receipt($payment['body']); break;
        case ResponseCode::VERDICT_FAILED:  /* refund */ break;
        default:                            /* suspect: see $biller->recovery() */
    }
}
```

Every call returns the same envelope and never throws:

```php
['ok' => bool, 'http' => ?int, 'respCode' => ?string, 'body' => ?array, 'timeout' => bool, 'error' => ?string]
```

`timeout` (no answer, reset, HTTP 504, unreadable 5xx) on a payment is a
**suspect**, never a failure: the bill may be paid. `ResponseCode::UNCERTAIN`
(68, 89, 91, 92, 96) is a suspect too.

### Billers

- `inquiryTransData()`: billKey1 per biller (PLN Prepaid: `0` meter / `1` ID
  pelanggan, from the length when absent; BPJS: months `01`..`12`).
- `paymentBody()`: the inquiry answer echoed, with a fresh transId and the
  inquiry's authKey; PLN Prepaid sends the denomination and `billKey2 = "0"`.
- `value()` / `details()`: billInfo is found by the **spec field name** first,
  the ID only as a fallback (the sandbox leaves fields out and renumbers).
- `receipt()`: `additionalInfo1` lines and `footer`; PLN Prepaid adds the
  token, kWh and charges. The token is a voucher code: keep it off public
  payloads.
- `wording()`: customer-facing messages per RC, after AJ's negative-case tables.
- `PlnPrepaid::assertRegistered($denominations)`: inquiry ignores the amount,
  so an unregistered denomination only fails at payment (RC 13). Check before
  the customer pays. Below 20.000 is always refused (RC 41).

### Logging

Every call fires `Rrq\ArtaJasa\Events\RequestCompleted` (api, url, body,
status, response, error, timeout, duration). Headers are never included. The
body holds the customer number and billInfo the customer name: store the log
accordingly.

## Tests

```bash
docker compose run --rm php vendor/bin/phpunit
# or, with PHP 8.1+ locally
composer install && vendor/bin/phpunit
```

Redis is faked in tests (`tests/FakeRedis.php`).
