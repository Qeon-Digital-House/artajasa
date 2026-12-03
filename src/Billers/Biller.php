<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * One ArtaJasa biller. Every service goes through the same bersamaPayment
 * endpoints; what differs per biller — what billKey1/billKey2 mean, where the
 * price comes from, which billInfo IDs to show, how a timed-out payment is
 * recovered — lives in a subclass, chosen from product_group.provider_code.
 */
abstract class Biller
{
    /** Resend the payment body to /advice (PLN Prepaid). */
    public const RECOVERY_ADVICE = 'advice';

    /** Reverse the payment with /reversal (BPJS). */
    public const RECOVERY_REVERSAL = 'reversal';

    /**
     * No API answers for a timed-out payment: the outcome comes from AJ (ops)
     * or the H+1 reconciliation report (PLN Postpaid, PLN Non Taglis).
     */
    public const RECOVERY_NONE = 'none';

    /**
     * @deprecated AJ confirmed there is no status API for these billers (2026-12-03).
     */
    public const RECOVERY_STATUS = 'status';

    /**
     * @deprecated AJ confirmed there is no status API for these billers (2026-12-03).
     */
    public const RECOVERY_STATUS_THEN_REVERSAL = 'status_reversal';

    /** product_group.provider_code, e.g. "45040" or "45039:20000". */
    protected $providerCode;

    public function __construct(string $providerCode)
    {
        $this->providerCode = $providerCode;
    }

    abstract public function billerId(): string;

    /** Stable key for the frontend, e.g. pln_postpaid. */
    abstract public function key(): string;

    abstract public function title(): string;

    /** @return array<int, string> billInfo ID => label shown before checkout */
    abstract protected function displayFields(): array;

    /** billInfo ID holding the customer name. */
    abstract protected function nameFieldId(): int;

    /**
     * billInfo `field` name per ID, as in AJ's biller specification. Entries
     * are found by name first: the sandbox leaves out fields and numbers the
     * rest on (PLN Postpaid without "Total Tagihan Tanpa Admin" sends
     * "Jenis Pengguna" as ID 4, not 5), so an ID alone can point at the
     * wrong value.
     *
     * @return array<int, string>
     */
    protected function fieldNames(): array
    {
        return [];
    }

    /** billInfo IDs left out of the public (masked) bill: names and account numbers. */
    protected function personalFieldIds(): array
    {
        return [$this->nameFieldId()];
    }

    /**
     * How a payment with no clear answer is recovered, from the APIs AJ lists
     * per biller: advice (45039), reversal (45006), or none (45040, 45041).
     */
    public function recovery(): string
    {
        return self::RECOVERY_NONE;
    }

    public function providerCode(): string
    {
        return $this->providerCode;
    }

    /**
     * transData of the inquiry request.
     *
     * @throws \InvalidArgumentException when the customer input is unusable
     */
    public function inquiryTransData(string $customerId, ?string $secondTarget): array
    {
        return [
            'idCustomer' => $customerId,
            'adminFee' => 0,
            'billAmount' => 0,
            'billKey1' => '',
            'billKey2' => '',
        ];
    }

    /**
     * transData of the payment request: what the inquiry answered, echoed.
     */
    public function paymentTransData(array $inquiryResponse): array
    {
        return $inquiryResponse['transData'] ?? [];
    }

    /**
     * Money of this bill, from an inquiry response.
     *
     * - bill_amount / admin_fee / total_amount: what AJ will be paid.
     * - extra: what is added on top of the catalog price of the product group
     *   (whose provider_price is 0 for a variable bill, and the denomination
     *   for PLN Prepaid).
     *
     * @return array{bill_amount: float, admin_fee: float, total_amount: float, extra: float}
     */
    public function amounts(array $inquiryResponse): array
    {
        $bill = (float) ($inquiryResponse['transData']['billAmount'] ?? 0);
        $admin = (float) ($inquiryResponse['transData']['adminFee'] ?? 0);

        return [
            'bill_amount' => $bill,
            'admin_fee' => $admin,
            'total_amount' => $bill + $admin,
            'extra' => $bill + $admin,
        ];
    }

    /**
     * Full payment body for an inquiry response and a fresh transId.
     */
    public function paymentBody(array $inquiryResponse, array $transId): array
    {
        $amounts = $this->amounts($inquiryResponse);

        return [
            'billerId' => $this->billerId(),
            'transId' => array_merge($transId, [
                'authKey' => (string) ($inquiryResponse['transId']['authKey'] ?? ''),
                'totalAmount' => $amounts['total_amount'],
            ]),
            'transData' => $this->paymentTransData($inquiryResponse),
            'billInfo' => $inquiryResponse['billInfo'] ?? [],
        ];
    }

    public function customerName(array $billInfo): ?string
    {
        $name = $this->value($billInfo, $this->nameFieldId());

        return $name === null || $name === '' ? null : $name;
    }

    /**
     * billInfo reduced to the fields this biller shows, found as value() finds them.
     *
     * @return array<int, array{id: int, label: string, value: string}>
     */
    public function details(array $billInfo, bool $withPersonal = true): array
    {
        $details = [];
        foreach ($this->displayFields() as $id => $label) {
            if (! $withPersonal && in_array($id, $this->personalFieldIds(), true)) {
                continue;
            }

            $value = $this->value($billInfo, $id);
            if ($value !== null && $value !== '') {
                $details[] = ['id' => $id, 'label' => $label, 'value' => $this->displayValue($id, $value)];
            }
        }

        return $details;
    }

    /**
     * Customer-facing message for a failed inquiry/payment response code,
     * worded after AJ's "Wording For Negative Case" tables.
     */
    public function wording(?string $respCode): string
    {
        switch ((string) $respCode) {
            case '14':
                return 'Nomor pelanggan yang Anda masukkan salah, mohon teliti kembali.';
            case '79':
                return 'Nomor pelanggan diblokir, silakan hubungi '.$this->issuer().'.';
            case '88':
                return 'Tagihan sudah terbayar.';
            case '68':
                return 'Transaksi sedang diproses, mohon hubungi customer service.';
            default:
                return 'Transaksi gagal, silakan coba lagi.';
        }
    }

    /**
     * Receipt text of a paid bill, from the payment (or advice/status)
     * response: billRefInfo.additionalInfo1, one line per ";", and the
     * top-level footer. Biller text only, nothing about the customer, so it
     * is safe on the public transaction payload.
     *
     * @return array{info: string[], footer: ?string}
     */
    public function receipt(array $paymentResponse): array
    {
        $info = $paymentResponse['billRefInfo']['additionalInfo1'] ?? null;
        $footer = $paymentResponse['footer'] ?? null;

        return [
            'info' => is_string($info)
                ? array_values(array_filter(array_map('trim', explode(';', $info)), fn ($line) => $line !== ''))
                : [],
            'footer' => is_string($footer) && trim($footer) !== '' ? trim($footer) : null,
        ];
    }

    protected function issuer(): string
    {
        return 'PLN';
    }

    /** A billInfo value as the customer reads it; as sent by default. */
    protected function displayValue(int $id, string $value): string
    {
        return $value;
    }

    /**
     * AJ's 12-digit amount with two implied decimals ("000002500000" =
     * 25.000,00) as "Rp25.000"; anything else is returned as it is.
     */
    protected static function rupiah(string $value): string
    {
        if (! preg_match('/^\d{3,}$/', $value)) {
            return $value;
        }

        $cents = (int) substr($value, -2);
        $rupiah = number_format((int) substr($value, 0, -2), 0, ',', '.');

        return 'Rp'.$rupiah.($cents > 0 ? ','.str_pad((string) $cents, 2, '0', STR_PAD_LEFT) : '');
    }

    /**
     * Value of the billInfo entry that the specification numbers $id; array
     * values are joined with ", ".
     *
     * 1. The entry whose `field` is the specification's name for $id.
     * 2. Otherwise the entry with ID $id, unless its `field` is the
     *    specification's name for another ID (then the IDs have shifted and
     *    that entry is not this one).
     */
    public function value(array $billInfo, int $id): ?string
    {
        $names = array_map([self::class, 'fieldKey'], $this->fieldNames());
        $wanted = $names[$id] ?? null;

        if ($wanted !== null) {
            foreach ($billInfo as $item) {
                if (is_array($item) && self::fieldKey($item['field'] ?? '') === $wanted) {
                    return self::itemValue($item);
                }
            }
        }

        foreach ($billInfo as $item) {
            if (! is_array($item) || (int) ($item['ID'] ?? 0) !== $id) {
                continue;
            }

            $field = self::fieldKey($item['field'] ?? '');
            if ($field !== '' && $field !== $wanted && in_array($field, $names, true)) {
                return null;
            }

            return self::itemValue($item);
        }

        return null;
    }

    private static function itemValue(array $item): ?string
    {
        if (! empty($item['isArray'])) {
            return implode(', ', array_map('strval', (array) ($item['arrValue'] ?? [])));
        }

        return isset($item['value']) ? trim((string) $item['value']) : null;
    }

    private static function fieldKey($field): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', (string) $field)));
    }
}
