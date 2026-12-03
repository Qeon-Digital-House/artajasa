<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * BPJS Kesehatan (45006, "BPJS Keluarga" in AJ's appendix): inquiry +
 * payment + reversal. idCustomer = Nomor VA; billKey1 = number of months to
 * pay, "01".."12" (second_target), which changes billAmount.
 */
class BpjsKesehatan extends Biller
{
    public function billerId(): string
    {
        return Billers::BPJS_KESEHATAN;
    }

    public function key(): string
    {
        return 'bpjs_kesehatan';
    }

    public function title(): string
    {
        return 'BPJS Kesehatan';
    }

    public function recovery(): string
    {
        return self::RECOVERY_STATUS_THEN_REVERSAL;
    }

    protected function nameFieldId(): int
    {
        return 1;
    }

    protected function fieldNames(): array
    {
        return [
            1 => 'Customer Name',
            2 => 'Current Month Bill',
            3 => 'Next Month Bill',
            4 => 'Number of Participant',
        ];
    }

    protected function displayFields(): array
    {
        return [
            1 => 'Nama',
            2 => 'Iuran Bulan Ini',
            4 => 'Jumlah Peserta',
        ];
    }

    /** Current / Next Month Bill come as 12 digits with two decimals (sandbox 2026-12-02). */
    protected function displayValue(int $id, string $value): string
    {
        return in_array($id, [2, 3], true) ? self::rupiah($value) : $value;
    }

    public function inquiryTransData(string $customerId, ?string $secondTarget): array
    {
        $value = $secondTarget === null || $secondTarget === '' ? '1' : $secondTarget;
        $months = ctype_digit($value) ? (int) $value : 0;
        if ($months < 1 || $months > 12) {
            throw new \InvalidArgumentException('BPJS months must be 1..12');
        }

        return array_merge(parent::inquiryTransData($customerId, $secondTarget), [
            'billKey1' => str_pad((string) $months, 2, '0', STR_PAD_LEFT),
        ]);
    }

    protected function issuer(): string
    {
        return 'BPJS Kesehatan';
    }

    public function wording(?string $respCode): string
    {
        if ((string) $respCode === '14') {
            return 'Nomor VA BPJS yang Anda masukkan salah, mohon teliti kembali.';
        }

        return parent::wording($respCode);
    }
}
