<?php

namespace Rrq\ArtaJasa;

use Carbon\Carbon;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Rrq\ArtaJasa\Events\RequestCompleted;

/**
 * ArtaJasa New Gate HTTP client (bersamaPayment).
 *
 * One path per API, one body shape for all billers; the biller is the
 * `billerId` in the body. Every request is signed:
 *
 *   signature = HMAC-SHA256(secret, minifiedBody . ':' . timestamp)
 *
 * so the body is encoded ONCE and that exact string is both signed and sent
 * (withBody) — letting the HTTP client re-encode an array could change key
 * order or number formatting and break the signature.
 *
 * Every call returns the same envelope instead of throwing:
 *   ['ok' => bool, 'http' => ?int, 'respCode' => ?string, 'body' => ?array,
 *    'timeout' => bool, 'error' => ?string]
 * `ok` means AJ answered with a readable JSON body; `timeout` means no
 * answer at all (connection error, reset, HTTP 504) — for a payment that is a
 * suspect, never a failure.
 *
 * Every call fires Events\RequestCompleted (body and answer, never the
 * headers) for the host application to log.
 */
class Client
{
    public const API_INQUIRY = 'inquiry';

    public const API_PAYMENT = 'payment';

    public const API_ADVICE = 'advice';

    public const API_STATUS = 'status';

    public const API_REVERSAL = 'reversal';

    protected $baseUrl;

    protected $pathPrefix;

    protected $acquirerId;

    protected $secretKey;

    protected $encoding;

    protected $termId;

    /** @var array{web: string, app: string} */
    protected $channelIds;

    protected $subAcqIdEnabled;

    protected $subAcqId;

    protected $inquiryTimeout;

    protected $timeout;

    protected $connectTimeout;

    /** Redis connection for the STAN / RRN counters; null = default. */
    protected $redisConnection;

    /** @var Dispatcher|null */
    protected $events;

    public function __construct(?array $config = null, ?Dispatcher $events = null)
    {
        $config = $config ?? config('artajasa', []);

        $this->baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $this->pathPrefix = trim((string) ($config['path_prefix'] ?? ''), '/');
        $this->acquirerId = (string) ($config['acquirer_id'] ?? '');
        $this->secretKey = (string) ($config['secret_key'] ?? '');
        $this->encoding = (string) ($config['signature_encoding'] ?? 'hex');
        $this->termId = (string) ($config['term_id'] ?? '');
        $this->channelIds = [
            'web' => (string) ($config['channel_ids']['web'] ?? ''),
            'app' => (string) ($config['channel_ids']['app'] ?? ''),
        ];
        $this->subAcqIdEnabled = (bool) ($config['sub_acq_id_enabled'] ?? false);
        $this->subAcqId = (string) ($config['sub_acq_id'] ?? '');
        $this->inquiryTimeout = (int) ($config['inquiry_timeout'] ?? 15);
        $this->timeout = (int) ($config['timeout'] ?? 60);
        $this->connectTimeout = (int) ($config['connect_timeout'] ?? 10);
        $this->redisConnection = $config['redis_connection'] ?? null;
        $this->events = $events ?? (function_exists('app') && app()->bound('events') ? app('events') : null);
    }

    /**
     * HMAC-SHA256 over "{body}:{timestamp}". $body must be the exact string sent.
     */
    public static function signature(string $body, string $timestamp, string $secret, string $encoding = 'hex'): string
    {
        $raw = hash_hmac('sha256', $body.':'.$timestamp, $secret, true);

        switch ($encoding) {
            case 'base64':
                return base64_encode($raw);
            case 'HEX':
                return strtoupper(bin2hex($raw));
            default:
                return bin2hex($raw);
        }
    }

    /**
     * ISO 8601 with offset, e.g. 2026-11-27T10:15:00+07:00.
     */
    public static function timestamp(?Carbon $at = null): string
    {
        return ($at ?? Carbon::now('Asia/Jakarta'))->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
    }

    /**
     * A fresh transId for an inquiry or a payment: STAN increases by 1 per
     * request, RRN is unique per end-user transaction.
     *
     * @param  string  $channel  'web' or 'app' (config channel_ids); anything else is web
     * @param  string|null  $termId  the end-user's terminal ID (TermId, from the
     *                               buyer's mobile number); null or '' falls back to config term_id
     * @return array{STAN: string, RRN: string, termId: string, channelId?: string, subAcqId?: string}
     */
    public function newTransId(string $channel = 'web', ?string $termId = null): array
    {
        $channelId = $this->channelIds[$channel] ?? $this->channelIds['web'];

        $transId = [
            'STAN' => $this->nextStan(),
            'RRN' => $this->nextRrn(),
            'termId' => $termId !== null && $termId !== '' ? $termId : $this->termId,
        ];

        if ($channelId !== '') {
            $transId['channelId'] = $channelId;
        }

        if ($this->subAcqIdEnabled && $this->subAcqId !== '') {
            $transId['subAcqId'] = $this->subAcqId;
        }

        return $transId;
    }

    /**
     * 6 digits, wrapping at 999999. 000000 is skipped.
     */
    protected function nextStan(): string
    {
        $value = (int) $this->redis()->incr('artajasa:stan') % 1000000;

        return str_pad((string) ($value === 0 ? 1 : $value), 6, '0', STR_PAD_LEFT);
    }

    /**
     * 12 digits: yymmdd + a 6-digit daily sequence.
     */
    protected function nextRrn(): string
    {
        $day = Carbon::now('Asia/Jakarta')->format('ymd');
        $key = 'artajasa:rrn:'.$day;
        $sequence = (int) $this->redis()->incr($key);
        if ($sequence === 1) {
            $this->redis()->expire($key, 172800);
        }

        return $day.str_pad((string) ($sequence % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function inquiry(array $body): array
    {
        return $this->send(self::API_INQUIRY, $body, $this->inquiryTimeout);
    }

    public function payment(array $body): array
    {
        return $this->send(self::API_PAYMENT, $body, $this->timeout);
    }

    /** PLN Prepaid only: same body as the payment it follows up. */
    public function advice(array $body): array
    {
        return $this->send(self::API_ADVICE, $body, $this->timeout);
    }

    /**
     * Generic New Gate check status. Not available for the PLN and BPJS
     * billers: AJ confirmed there is no status API for them (the gateway
     * answers 404). Kept for billers that list it.
     */
    public function status(array $body): array
    {
        return $this->send(self::API_STATUS, $body, $this->timeout);
    }

    /** BPJS only: same transId and transData as the payment it reverses. */
    public function reversal(array $body): array
    {
        return $this->send(self::API_REVERSAL, $body, $this->timeout);
    }

    public function url(string $api): string
    {
        return $this->baseUrl.'/'.($this->pathPrefix !== '' ? $this->pathPrefix.'/' : '').$api;
    }

    protected function send(string $api, array $body, int $timeout): array
    {
        $result = ['ok' => false, 'http' => null, 'respCode' => null, 'body' => null, 'timeout' => false, 'error' => null];
        $url = $this->url($api);
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $startedAt = microtime(true);

        try {
            if ($this->baseUrl === '' || $this->acquirerId === '' || $this->secretKey === '') {
                throw new \RuntimeException('ArtaJasa is not configured');
            }

            $timestamp = self::timestamp();

            $response = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout($this->connectTimeout)
                ->withHeaders([
                    'timestamp' => $timestamp,
                    'signature' => self::signature($json, $timestamp, $this->secretKey, $this->encoding),
                    'acquirerId' => $this->acquirerId,
                ])
                ->withBody($json, 'application/json')
                ->post($url);

            $result['http'] = $response->status();
            $decoded = $response->json();

            if ($response->status() === 504 || $response->status() === 0) {
                $result['timeout'] = true;
                $result['error'] = 'HTTP '.$response->status();
            } elseif (is_array($decoded)) {
                $result['body'] = $decoded;
                $result['respCode'] = isset($decoded['transId']['respCode']) ? (string) $decoded['transId']['respCode'] : null;
                $result['ok'] = $result['respCode'] !== null;
                if (! $result['ok']) {
                    $result['error'] = 'No respCode in response (HTTP '.$response->status().')';
                }
            } else {
                $result['error'] = 'Unreadable response (HTTP '.$response->status().')';
                // A 5xx with no body tells us nothing about whether a payment landed.
                $result['timeout'] = $response->serverError();
            }
        } catch (ConnectionException $e) {
            $result['timeout'] = true;
            $result['error'] = $e->getMessage();
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $this->log($api, $url, $body, $result, microtime(true) - $startedAt);

        return $result;
    }

    /**
     * Headers stay out of the event: a signature can be replayed with its timestamp.
     */
    protected function log(string $api, string $url, array $body, array $result, float $seconds): void
    {
        if (! $this->events) {
            return;
        }

        try {
            $this->events->dispatch(new RequestCompleted(
                $api,
                $url,
                $body,
                $result['http'],
                $result['body'],
                $result['error'],
                $result['timeout'],
                (int) round($seconds * 1000),
            ));
        } catch (\Throwable $e) {
            // A listener failing must never fail the call to AJ.
        }
    }

    protected function redis()
    {
        return Redis::connection($this->redisConnection);
    }
}
