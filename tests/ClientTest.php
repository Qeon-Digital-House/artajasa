<?php

namespace Rrq\ArtaJasa\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Rrq\ArtaJasa\Client as ArtaJasa;
use Rrq\ArtaJasa\Events\RequestCompleted;

/**
 * The ArtaJasa HTTP client against a faked New Gate: the signed request it
 * sends, and the envelope it returns for an answer, a refusal and silence.
 */
class ClientTest extends TestCase
{
    private function client(array $overrides = []): ArtaJasa
    {
        return new ArtaJasa($overrides + [
            'base_url' => 'https://aj.test/',
            'path_prefix' => 'gw/payments',
            'acquirer_id' => '700000',
            'secret_key' => 'secret-1',
            'signature_encoding' => 'hex',
            'term_id' => '12999991',
            'channel_ids' => ['web' => '1001', 'app' => '1002'],
            'inquiry_timeout' => 5,
            'timeout' => 5,
            'connect_timeout' => 2,
        ]);
    }

    private function body(): array
    {
        return [
            'billerId' => '45040',
            'transId' => ['STAN' => '000001', 'RRN' => '261127000001', 'termId' => '12999991', 'channelId' => '1002'],
            'transData' => ['idCustomer' => '512345678901', 'adminFee' => 0, 'billAmount' => 0, 'billKey1' => '', 'billKey2' => ''],
        ];
    }

    public function test_inquiry_is_posted_signed_over_the_exact_body_sent(): void
    {
        Http::fake(['aj.test/*' => Http::response(['transId' => ['respCode' => '00', 'authKey' => 'A1']])]);

        $result = $this->client()->inquiry($this->body());

        $this->assertTrue($result['ok']);
        $this->assertSame('00', $result['respCode']);
        $this->assertSame(200, $result['http']);

        Http::assertSent(function (Request $request) {
            $this->assertSame('https://aj.test/gw/payments/inquiry', $request->url());
            $this->assertSame('700000', $request->header('acquirerId')[0]);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+07:00$/', $request->header('timestamp')[0]);

            $sent = $request->body();
            $this->assertSame(json_encode($this->body()), $sent);
            $this->assertSame(
                hash_hmac('sha256', $sent.':'.$request->header('timestamp')[0], 'secret-1'),
                $request->header('signature')[0]
            );

            return true;
        });
    }

    public function test_each_api_has_its_own_path(): void
    {
        Http::fake(['aj.test/*' => Http::response(['transId' => ['respCode' => '00']])]);
        $client = $this->client();

        $client->payment($this->body());
        $client->advice($this->body());
        $client->status($this->body());
        $client->reversal($this->body());

        $urls = Http::recorded()->map(fn ($pair) => $pair[0]->url())->all();
        $this->assertSame([
            'https://aj.test/gw/payments/payment',
            'https://aj.test/gw/payments/advice',
            'https://aj.test/gw/payments/status',
            'https://aj.test/gw/payments/reversal',
        ], $urls);
    }

    public function test_a_refusal_is_an_answer_not_a_timeout(): void
    {
        Http::fake(['aj.test/*' => Http::response(['transId' => ['respCode' => '88']])]);

        $result = $this->client()->payment($this->body());

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['timeout']);
        $this->assertSame('88', $result['respCode']);
    }

    public function test_no_answer_is_a_timeout(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 56: Connection reset by peer'));

        $result = $this->client()->payment($this->body());

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['timeout']);
    }

    public function test_gateway_timeout_and_unreadable_5xx_are_timeouts(): void
    {
        Http::fakeSequence('aj.test/*')
            ->push('', 504)
            ->push('<html>oops</html>', 502);

        $this->assertTrue($this->client()->payment($this->body())['timeout']);
        $this->assertTrue($this->client()->payment($this->body())['timeout']);
    }

    public function test_missing_configuration_never_calls_out(): void
    {
        Http::fake();
        $result = (new ArtaJasa(['base_url' => '', 'acquirer_id' => '', 'secret_key' => '']))->inquiry($this->body());

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['timeout']);
        Http::assertNothingSent();
    }

    public function test_trans_id_has_a_6_digit_stan_and_a_12_digit_rrn(): void
    {
        $client = $this->client();
        $first = $client->newTransId();
        $second = $client->newTransId();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $first['STAN']);
        $this->assertMatchesRegularExpression('/^\d{12}$/', $first['RRN']);
        $this->assertNotSame($first['RRN'], $second['RRN']);
        $this->assertSame('12999991', $first['termId']);
        $this->assertSame('1001', $first['channelId']);
        $this->assertArrayNotHasKey('subAcqId', $first);
    }

    public function test_channel_id_follows_the_channel(): void
    {
        $client = $this->client();

        $this->assertSame('1001', $client->newTransId('web')['channelId']);
        $this->assertSame('1002', $client->newTransId('app')['channelId']);
        $this->assertSame('1001', $client->newTransId('kiosk')['channelId']);
    }

    public function test_sub_acq_id_is_sent_only_when_enabled(): void
    {
        $this->assertArrayNotHasKey('subAcqId', $this->client(['sub_acq_id' => '000001'])->newTransId());

        $enabled = $this->client(['sub_acq_id' => '000001', 'sub_acq_id_enabled' => true])->newTransId();
        $this->assertSame('000001', $enabled['subAcqId']);
    }

    public function test_term_id_is_the_end_user_s_when_given_else_config(): void
    {
        $client = $this->client();

        $this->assertSame('6281234567890', $client->newTransId('web', '6281234567890')['termId']);
        $this->assertSame('12999991', $client->newTransId('web', null)['termId']);
        $this->assertSame('12999991', $client->newTransId('web', '')['termId']);
    }

    public function test_every_call_fires_request_completed_without_headers(): void
    {
        Event::fake([RequestCompleted::class]);
        Http::fake(['aj.test/*' => Http::response(['transId' => ['respCode' => '14']])]);

        (new ArtaJasa([
            'base_url' => 'https://aj.test', 'acquirer_id' => '700000', 'secret_key' => 'secret-1',
        ], app('events')))->inquiry($this->body());

        Event::assertDispatched(RequestCompleted::class, function (RequestCompleted $event) {
            $this->assertSame('inquiry', $event->api);
            $this->assertSame($this->body(), $event->body);
            $this->assertSame(200, $event->statusCode);
            $this->assertSame('14', $event->respCode());
            $this->assertFalse($event->timeout);
            $this->assertStringNotContainsString('secret-1', json_encode(get_object_vars($event)));

            return true;
        });
    }

    public function test_no_gateway_detail_has_a_public_default(): void
    {
        $this->assertSame('', config('artajasa.base_url'));
        $this->assertSame('', config('artajasa.path_prefix'));
        $this->assertSame(['web' => '', 'app' => ''], config('artajasa.channel_ids'));
        $this->assertArrayNotHasKey('channelId', $this->client(['channel_ids' => ['web' => '', 'app' => '']])->newTransId());
        $this->assertSame('https://aj.test/inquiry', $this->client(['path_prefix' => ''])->url('inquiry'));
    }

    public function test_the_container_builds_the_client_from_config(): void
    {
        config(['artajasa.base_url' => 'https://aj.test', 'artajasa.path_prefix' => 'p/x']);
        $this->app->forgetInstance(ArtaJasa::class);

        $this->assertSame('https://aj.test/p/x/payment', $this->app->make(ArtaJasa::class)->url('payment'));
        $this->assertSame(
            [20000, 50000, 100000, 200000, 500000, 1000000, 2500000, 5000000, 10000000, 50000000],
            config('artajasa.pln_prepaid_denominations')
        );
    }

    public function test_the_rrn_counter_expires_after_two_days(): void
    {
        $this->client()->newTransId();

        $this->assertContains(172800, Redis::connection()->ttls);
    }
}
