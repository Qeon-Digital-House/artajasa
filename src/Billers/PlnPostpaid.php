<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * PLN Postpaid (45040): inquiry + payment. idCustomer = ID Pelanggan.
 */
class PlnPostpaid extends Biller
{
    public function billerId(): string
    {
        return Billers::PLN_POSTPAID;
    }

    public function key(): string
    {
        return 'pln_postpaid';
    }

    public function title(): string
    {
        return 'PLN Pascabayar';
    }

    protected function nameFieldId(): int
    {
        return 1;
    }

    protected function fieldNames(): array
    {
        return [
            1 => 'Customer Name',
            2 => 'Jumlah Tagihan',
            3 => 'Periode Tagihan',
            4 => 'Total Tagihan Tanpa Admin',
            5 => 'Jenis Pengguna',
            6 => 'Stand Meter',
        ];
    }

    protected function displayFields(): array
    {
        return [
            1 => 'Nama',
            2 => 'Jumlah Tagihan',
            3 => 'Periode',
            4 => 'Tagihan Tanpa Admin',
            5 => 'Tarif/Daya',
            6 => 'Stand Meter',
        ];
    }

    public function wording(?string $respCode): string
    {
        switch ((string) $respCode) {
            case '14':
                return 'IDPEL yang Anda masukkan salah, mohon teliti kembali.';
            case '87':
                return 'Tagihan bulan ini belum tersedia.';
            default:
                return parent::wording($respCode);
        }
    }
}
