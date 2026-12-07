<?php

namespace Rrq\ArtaJasa\Tests;

use PHPUnit\Framework\TestCase;
use Rrq\ArtaJasa\Billers\Biller;
use Rrq\ArtaJasa\Billers\Billers;
use Rrq\ArtaJasa\Billers\BpjsKesehatan;
use Rrq\ArtaJasa\Billers\PlnNonTaglis;
use Rrq\ArtaJasa\Billers\PlnPostpaid;
use Rrq\ArtaJasa\Billers\PlnPrepaid;
use Rrq\ArtaJasa\Client as ArtaJasaClient;
use Rrq\ArtaJasa\ResponseCode;

/**
 * How each ArtaJasa biller builds its requests, prices its bill and reads
 * billInfo, and which answers fail a payment and which only make it suspect.
 */
class BillerTest extends TestCase
{
    private function inquiryResponse(array $transData = [], array $billInfo = []): array
    {
        return [
            'billerId' => '45040',
            'transId' => ['STAN' => '000001', 'RRN' => '261127000001', 'termId' => 'T1', 'authKey' => 'AUTH1', 'respCode' => '00'],
            'transData' => array_merge(['idCustomer' => '512345678901', 'adminFee' => 2500.0, 'billAmount' => 250000.0, 'billKey1' => '', 'billKey2' => ''], $transData),
            'billInfo' => $billInfo ?: [
                ['field' => 'Customer Name', 'ID' => 1, 'isArray' => false, 'value' => 'BUDI SANTOSO'],
                ['field' => 'Periode Tagihan', 'ID' => 3, 'isArray' => false, 'value' => 'NOV26'],
                ['field' => 'Jenis Pengguna', 'ID' => 5, 'isArray' => false, 'value' => 'R1/1300VA'],
            ],
            'descUI' => 'info',
        ];
    }

    public function test_provider_code_picks_the_biller(): void
    {
        $this->assertInstanceOf(PlnPostpaid::class, Billers::fromProviderCode('45040'));
        $this->assertInstanceOf(PlnNonTaglis::class, Billers::fromProviderCode('45041'));
        $this->assertInstanceOf(PlnPrepaid::class, Billers::fromProviderCode('45039:50000'));
        $this->assertInstanceOf(BpjsKesehatan::class, Billers::fromProviderCode(' 45006 '));
    }

    public function test_unknown_biller_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Billers::fromProviderCode('45034');
    }

    public function test_recovery_differs_per_biller(): void
    {
        // The APIs AJ lists per biller; no status API, and no reversal for BPJS.
        $this->assertSame(Biller::RECOVERY_NONE, Billers::fromProviderCode('45040')->recovery());
        $this->assertSame(Biller::RECOVERY_NONE, Billers::fromProviderCode('45041')->recovery());
        $this->assertSame(Biller::RECOVERY_ADVICE, Billers::fromProviderCode('45039:20000')->recovery());
        $this->assertSame(Biller::RECOVERY_NONE, Billers::fromProviderCode('45006')->recovery(), 'BPJS has no reversal');
    }

    public function test_postpaid_inquiry_and_payment_body(): void
    {
        $biller = Billers::fromProviderCode('45040');

        $this->assertSame(
            ['idCustomer' => '512345678901', 'adminFee' => 0, 'billAmount' => 0, 'billKey1' => '', 'billKey2' => ''],
            $biller->inquiryTransData('512345678901', null)
        );

        $response = $this->inquiryResponse();
        $amounts = $biller->amounts($response);
        $this->assertSame(['bill_amount' => 250000.0, 'admin_fee' => 2500.0, 'total_amount' => 252500.0, 'extra' => 252500.0], $amounts);

        $body = $biller->paymentBody($response, ['STAN' => '000002', 'RRN' => '261127000002', 'termId' => 'T1']);
        $this->assertSame('45040', $body['billerId']);
        $this->assertSame('AUTH1', $body['transId']['authKey']);
        $this->assertSame(252500.0, $body['transId']['totalAmount']);
        $this->assertSame('261127000002', $body['transId']['RRN']);
        $this->assertSame($response['transData'], $body['transData']);
        $this->assertSame($response['billInfo'], $body['billInfo']);
    }

    public function test_prepaid_pays_the_denomination_and_adds_only_the_admin_fee(): void
    {
        $biller = Billers::fromProviderCode('45039:50000');
        $response = $this->inquiryResponse(['billAmount' => 0.0, 'adminFee' => 3000.0, 'billKey1' => '1']);

        $this->assertSame(['bill_amount' => 50000.0, 'admin_fee' => 3000.0, 'total_amount' => 53000.0, 'extra' => 3000.0], $biller->amounts($response));

        $body = $biller->paymentBody($response, ['STAN' => '000002', 'RRN' => '261127000002', 'termId' => 'T1']);
        $this->assertSame(50000, $body['transData']['billAmount']);
        $this->assertSame('0', $body['transData']['billKey2']);
        $this->assertSame('1', $body['transData']['billKey1']);
        $this->assertSame(53000.0, $body['transId']['totalAmount']);
    }

    public function test_prepaid_customer_flag_is_explicit_or_read_from_the_length(): void
    {
        $biller = Billers::fromProviderCode('45039:20000');

        $this->assertSame('0', $biller->inquiryTransData('14012345678', null)['billKey1']);
        $this->assertSame('1', $biller->inquiryTransData('512345678901', null)['billKey1']);
        $this->assertSame('0', $biller->inquiryTransData('512345678901', '0')['billKey1']);

        $this->expectException(\InvalidArgumentException::class);
        $biller->inquiryTransData('512345678901', '2');
    }

    public function test_prepaid_needs_a_denomination(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Billers::fromProviderCode('45039')->amounts($this->inquiryResponse());
    }

    public function test_prepaid_sells_only_registered_denominations(): void
    {
        $registered = [15000, 20000, 50000];

        Billers::fromProviderCode('45039:20000')->assertRegistered($registered);
        Billers::fromProviderCode('45039:50000')->assertRegistered($registered);

        // 15000 is listed but below the 20.000 minimum (RC 41).
        foreach (['45039:15000', '45039:25000', '45039:abc', '45039'] as $code) {
            try {
                Billers::fromProviderCode($code)->assertRegistered($registered);
                $this->fail($code.' should be rejected');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Nominal pembelian tidak terdaftar.', $e->getMessage());
            }
        }
    }

    public function test_an_empty_denomination_list_sells_nothing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Billers::fromProviderCode('45039:20000')->assertRegistered([]);
    }

    public function test_bpjs_bill_amounts_are_shown_in_rupiah(): void
    {
        // As the sandbox answered on 2026-12-02 (1 month).
        $billInfo = [
            ['isArray' => false, 'ID' => 1, 'field' => 'Customer Name', 'value' => 'BUDI SANTOSO              '],
            ['isArray' => false, 'ID' => 2, 'field' => 'Current Month Bill', 'value' => '000002500000'],
            ['isArray' => false, 'ID' => 3, 'field' => 'Next Month Bill', 'value' => '000000000000'],
            ['isArray' => false, 'ID' => 4, 'field' => 'Number of Participant', 'value' => '1         '],
        ];

        $this->assertSame([
            ['id' => 1, 'label' => 'Nama', 'value' => 'BUDI SANTOSO'],
            ['id' => 2, 'label' => 'Iuran Bulan Ini', 'value' => 'Rp25.000'],
            ['id' => 4, 'label' => 'Jumlah Peserta', 'value' => '1'],
        ], Billers::fromProviderCode('45006')->details($billInfo));

        $billInfo[1]['value'] = '000002512350';
        $this->assertSame('Rp25.123,50', Billers::fromProviderCode('45006')->details($billInfo)[1]['value']);

        $billInfo[1]['value'] = '25.000';
        $this->assertSame('25.000', Billers::fromProviderCode('45006')->details($billInfo)[1]['value']);
    }

    public function test_bpjs_months_are_two_digits_from_1_to_12(): void
    {
        $biller = Billers::fromProviderCode('45006');

        $this->assertSame('01', $biller->inquiryTransData('8888801234567890', null)['billKey1']);
        $this->assertSame('03', $biller->inquiryTransData('8888801234567890', '3')['billKey1']);
        $this->assertSame('12', $biller->inquiryTransData('8888801234567890', '12')['billKey1']);

        $this->expectException(\InvalidArgumentException::class);
        $biller->inquiryTransData('8888801234567890', '13');
    }

    public function test_bill_info_is_read_by_id_and_arrays_are_joined(): void
    {
        $biller = Billers::fromProviderCode('45039:20000');
        $billInfo = [
            ['field' => 'Nama', 'ID' => 1, 'isArray' => false, 'value' => ' BUDI '],
            ['field' => 'x', 'ID' => 6, 'isArray' => true, 'arrValue' => ['20000', '50000']],
        ];

        $this->assertSame('BUDI', $biller->value($billInfo, 1));
        $this->assertSame('20000, 50000', $biller->value($billInfo, 6));
        $this->assertNull($biller->value($billInfo, 9));
    }

    public function test_bill_info_is_found_by_spec_name_when_the_ids_shift(): void
    {
        // Sandbox 2026-11-30, PLN Postpaid: no "Total Tagihan
        // Tanpa Admin", so Jenis Pengguna and Stand Meter come as ID 4 and 5.
        $billInfo = [
            ['isArray' => false, 'ID' => 1, 'arrValue' => null, 'field' => 'Customer Name', 'value' => 'BUDI    '],
            ['isArray' => false, 'ID' => 2, 'arrValue' => null, 'field' => 'Jumlah Tagihan', 'value' => '1'],
            ['isArray' => false, 'ID' => 3, 'arrValue' => null, 'field' => 'Periode Tagihan', 'value' => 'Nov21'],
            ['isArray' => false, 'ID' => 4, 'arrValue' => null, 'field' => 'Jenis Pengguna', 'value' => 'R1/1300'],
            ['isArray' => false, 'ID' => 5, 'arrValue' => null, 'field' => 'Stand Meter', 'value' => '00000100-00000100'],
        ];

        $details = Billers::fromProviderCode('45040')->details($billInfo);

        $this->assertSame([
            ['id' => 1, 'label' => 'Nama', 'value' => 'BUDI'],
            ['id' => 2, 'label' => 'Jumlah Tagihan', 'value' => '1'],
            ['id' => 3, 'label' => 'Periode', 'value' => 'Nov21'],
            ['id' => 5, 'label' => 'Tarif/Daya', 'value' => 'R1/1300'],
            ['id' => 6, 'label' => 'Stand Meter', 'value' => '00000100-00000100'],
        ], $details);
    }

    public function test_the_token_is_never_read_from_a_shifted_id(): void
    {
        $biller = Billers::fromProviderCode('45039:20000');
        $billInfo = [
            ['ID' => 12, 'field' => 'Token Number', 'value' => '1234-5678-9012-3456-7890'],
            ['ID' => 13, 'field' => 'Something Else', 'value' => 'not a token'],
        ];

        $this->assertSame('1234-5678-9012-3456-7890', $biller->receipt(['billInfo' => $billInfo])['token']);
        $this->assertNull($biller->receipt(['billInfo' => $billInfo])['kwh']);
    }

    public function test_receipt_text_of_postpaid_and_non_taglis(): void
    {
        // Sandbox payment responses, 2026-12-01.
        $postpaid = Billers::fromProviderCode('45040')->receipt([
            'billRefInfo' => ['billRef' => 'REF', 'additionalInfo1' => 'Terima kasih;Download PLN Mobile; Informasi Hubungi Call Center 789 ;', 'additionalInfo2' => null],
            'footer' => 'HARAP TANDA BUKTI INI DISIMPAN SEBAGAI BUKTI PEMBAYARAN YANG SAH TERIMA KASIH',
        ]);

        $this->assertSame([
            'info' => ['Terima kasih', 'Download PLN Mobile', 'Informasi Hubungi Call Center 789'],
            'footer' => 'HARAP TANDA BUKTI INI DISIMPAN SEBAGAI BUKTI PEMBAYARAN YANG SAH TERIMA KASIH',
        ], $postpaid);

        $nonTaglis = Billers::fromProviderCode('45041')->receipt([
            'billRefInfo' => ['additionalInfo1' => 'Hemat Listrik & Ayo Bebas Narkoba'],
            'footer' => null,
        ]);

        $this->assertSame(['info' => ['Hemat Listrik & Ayo Bebas Narkoba'], 'footer' => null], $nonTaglis);
        $this->assertSame(['info' => [], 'footer' => null], Billers::fromProviderCode('45040')->receipt([]));
    }

    public function test_prepaid_receipt_carries_the_text_too(): void
    {
        $receipt = Billers::fromProviderCode('45039:50000')->receipt([
            'billRefInfo' => ['additionalInfo1' => 'Informasi Hubungi Call Center 789'],
            'footer' => 'TERIMA KASIH',
            'billInfo' => [['ID' => 12, 'field' => 'Token Number', 'value' => '4036 9686 1093 7131 5681']],
        ]);

        $this->assertSame(['Informasi Hubungi Call Center 789'], $receipt['info']);
        $this->assertSame('TERIMA KASIH', $receipt['footer']);
        $this->assertSame('4036 9686 1093 7131 5681', $receipt['token']);
    }

    public function test_only_a_definite_refusal_fails_a_payment(): void
    {
        $answer = fn ($code) => ['ok' => true, 'timeout' => false, 'respCode' => $code];

        $this->assertSame(ResponseCode::VERDICT_SUCCESS, ResponseCode::paymentVerdict($answer('00')));
        $this->assertSame(ResponseCode::VERDICT_FAILED, ResponseCode::paymentVerdict($answer('88')));
        $this->assertSame(ResponseCode::VERDICT_FAILED, ResponseCode::paymentVerdict($answer('51')));
        foreach (['68', '89', '91', '92', '96'] as $code) {
            $this->assertSame(ResponseCode::VERDICT_SUSPECT, ResponseCode::paymentVerdict($answer($code)), $code);
        }
        $this->assertSame(ResponseCode::VERDICT_SUSPECT, ResponseCode::paymentVerdict(['ok' => false, 'timeout' => true, 'respCode' => null]));
        $this->assertSame(ResponseCode::VERDICT_SUSPECT, ResponseCode::paymentVerdict(['ok' => false, 'timeout' => false, 'respCode' => null]));
    }

    public function test_signature_matches_the_ajs_documented_example(): void
    {
        $body = '{"billerId":"45034","transId":{"RRN":"129999910133","STAN":"000133","termId":"12999991","channelId":"6010"},'
            .'"transData":{"idCustomer":"0857222222210","adminFee":0,"billAmount":0,"billKey1":"","billKey2":""}}';

        // printf '%s:%s' "$body" 2020-08-17T19:45:21+07:00 | openssl dgst -sha256 -hmac Art4ja54
        $this->assertSame(
            '29458bebeade833c57ae664fe84701a9cb8156ba0db43f6bfc4f860937a6c611',
            ArtaJasaClient::signature($body, '2020-08-17T19:45:21+07:00', 'Art4ja54')
        );
        $this->assertSame(
            'KUWL6+regzxXrmZP6EcBqcuBVroNtD9r/E+GCTemxhE=',
            ArtaJasaClient::signature($body, '2020-08-17T19:45:21+07:00', 'Art4ja54', 'base64')
        );
    }
}
