<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * PLN Prepaid / token (45039): inquiry + payment + advice.
 *
 * - provider_code is "45039:{denomination}"; the denomination is billAmount.
 *   Only denominations registered at AJ may be sold (assertRegistered(), e.g.
 *   with config('artajasa.pln_prepaid_denominations')): an unregistered one
 *   passes inquiry and fails the payment with RC 13, after the customer has paid.
 * - billKey1 says what idCustomer is: 0 = meter number, 1 = ID Pelanggan
 *   (second_target; when absent, 11 digits is read as a meter, 12 as an ID).
 * - billKey2 = 0 buys a new token. Unsold tokens (1) are not supported yet.
 * - A timed-out payment must be followed by advice (spec 4.1).
 */
class PlnPrepaid extends Biller
{
    /** Spec: purchases below Rp20.000 are refused with RC 41. */
    public const MIN_DENOMINATION = 20000;

    public function billerId(): string
    {
        return Billers::PLN_PREPAID;
    }

    public function key(): string
    {
        return 'pln_prepaid';
    }

    public function title(): string
    {
        return 'PLN Token';
    }

    public function recovery(): string
    {
        return self::RECOVERY_ADVICE;
    }

    protected function nameFieldId(): int
    {
        return 3;
    }

    protected function fieldNames(): array
    {
        return [
            1 => 'Meter Serial Number',
            2 => 'Customer ID',
            3 => 'Customer Name',
            4 => 'Jenis Pengguna',
            5 => 'Jumlah Unsold Token',
            6 => 'Unsold Token',
            7 => 'Stamp Duty',
            8 => 'Value Added Tax',
            9 => 'Public Lightning Tax',
            10 => 'Installment',
            11 => 'Power Purchase',
            12 => 'Purchase KWH Unit',
            13 => 'Token Number',
        ];
    }

    protected function personalFieldIds(): array
    {
        return [1, 2, 3];
    }

    protected function displayFields(): array
    {
        return [
            1 => 'No. Meter',
            2 => 'ID Pelanggan',
            3 => 'Nama',
            4 => 'Tarif/Daya',
        ];
    }

    public function denomination(): int
    {
        $parts = explode(':', $this->providerCode, 2);
        $denomination = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : 0;

        if ($denomination <= 0) {
            throw new \InvalidArgumentException('PLN Prepaid provider_code needs a denomination: '.$this->providerCode);
        }

        return $denomination;
    }

    /**
     * Checked before the inquiry, not at payment: a list changed between the
     * two must not stop a bill the customer has already paid. A denomination
     * below MIN_DENOMINATION is refused even when listed.
     *
     * @param  int[]  $registered  denominations registered at AJ
     *
     * @throws \InvalidArgumentException with the customer-facing message
     */
    public function assertRegistered(array $registered): void
    {
        try {
            $denomination = $this->denomination();
        } catch (\InvalidArgumentException $e) {
            $denomination = 0;
        }

        if ($denomination < self::MIN_DENOMINATION || ! in_array($denomination, array_map('intval', $registered), true)) {
            throw new \InvalidArgumentException($this->wording('13'));
        }
    }

    public function inquiryTransData(string $customerId, ?string $secondTarget): array
    {
        $flag = $secondTarget;
        if ($flag === null || $flag === '') {
            $flag = strlen($customerId) === 11 ? '0' : '1';
        }

        if (! in_array($flag, ['0', '1'], true)) {
            throw new \InvalidArgumentException('PLN Prepaid billKey1 must be 0 (meter) or 1 (ID pelanggan)');
        }

        return array_merge(parent::inquiryTransData($customerId, $secondTarget), ['billKey1' => $flag]);
    }

    public function paymentTransData(array $inquiryResponse): array
    {
        return array_merge(parent::paymentTransData($inquiryResponse), [
            'billAmount' => $this->denomination(),
            'billKey2' => '0',
        ]);
    }

    public function amounts(array $inquiryResponse): array
    {
        $bill = (float) $this->denomination();
        $admin = (float) ($inquiryResponse['transData']['adminFee'] ?? 0);

        // The product group's catalog price already is the denomination.
        return [
            'bill_amount' => $bill,
            'admin_fee' => $admin,
            'total_amount' => $bill + $admin,
            'extra' => $admin,
        ];
    }

    /**
     * The receipt text plus the billInfo fields filled by the payment (or
     * advice) response. `token` is for the voucher code only: strip it from
     * anything public.
     *
     * @return array<string, mixed>
     */
    public function receipt(array $paymentResponse): array
    {
        $billInfo = $paymentResponse['billInfo'] ?? [];
        $billInfo = is_array($billInfo) ? $billInfo : [];

        return parent::receipt($paymentResponse) + [
            'token' => $this->value($billInfo, 13),
            'kwh' => $this->value($billInfo, 12),
            'power_purchase' => $this->value($billInfo, 11),
            'installment' => $this->value($billInfo, 10),
            'public_lighting_tax' => $this->value($billInfo, 9),
            'vat' => $this->value($billInfo, 8),
            'stamp_duty' => $this->value($billInfo, 7),
        ];
    }

    public function wording(?string $respCode): string
    {
        switch ((string) $respCode) {
            case '14':
                return 'Nomor meter / IDPEL yang Anda masukkan salah, mohon teliti kembali.';
            case '61':
                return 'Total KWH melebihi batas maksimum.';
            case '41':
                return 'Pembelian minimal Rp20.000.';
            case '13':
                return 'Nominal pembelian tidak terdaftar.';
            default:
                return parent::wording($respCode);
        }
    }
}
