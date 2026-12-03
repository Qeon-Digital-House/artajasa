<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * PLN Non Taglis (45041): inquiry + payment. idCustomer = Nomor Registrasi.
 */
class PlnNonTaglis extends Biller
{
    public function billerId(): string
    {
        return Billers::PLN_NON_TAGLIS;
    }

    public function key(): string
    {
        return 'pln_non_taglis';
    }

    public function title(): string
    {
        return 'PLN Non Taglis';
    }

    protected function nameFieldId(): int
    {
        return 1;
    }

    protected function fieldNames(): array
    {
        return [
            1 => 'Customer Name',
            2 => 'ID Pelanggan',
            3 => 'Registrasi Date',
        ];
    }

    protected function personalFieldIds(): array
    {
        return [1, 2];
    }

    protected function displayFields(): array
    {
        return [
            1 => 'Nama',
            2 => 'ID Pelanggan',
            3 => 'Tanggal Registrasi',
        ];
    }

    public function wording(?string $respCode): string
    {
        switch ((string) $respCode) {
            case '14':
                return 'Nomor registrasi yang Anda masukkan salah, mohon teliti kembali.';
            case '81':
                return 'Nomor registrasi kedaluwarsa, mohon hubungi PLN.';
            default:
                return parent::wording($respCode);
        }
    }
}
