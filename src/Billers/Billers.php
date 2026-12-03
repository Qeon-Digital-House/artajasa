<?php

namespace Rrq\ArtaJasa\Billers;

/**
 * product_group.provider_code → Biller. The part before ":" is AJ's billerId;
 * PLN Prepaid carries the denomination after it ("45039:50000").
 */
final class Billers
{
    public const PLN_PREPAID = '45039';

    public const PLN_POSTPAID = '45040';

    public const PLN_NON_TAGLIS = '45041';

    public const BPJS_KESEHATAN = '45006';

    private const MAP = [
        self::PLN_POSTPAID => PlnPostpaid::class,
        self::PLN_NON_TAGLIS => PlnNonTaglis::class,
        self::PLN_PREPAID => PlnPrepaid::class,
        self::BPJS_KESEHATAN => BpjsKesehatan::class,
    ];

    /**
     * @throws \InvalidArgumentException for an unknown billerId
     */
    public static function fromProviderCode(?string $providerCode): Biller
    {
        $providerCode = trim((string) $providerCode);
        $billerId = explode(':', $providerCode, 2)[0];

        if (! isset(self::MAP[$billerId])) {
            throw new \InvalidArgumentException('Unknown ArtaJasa biller: '.$providerCode);
        }

        $class = self::MAP[$billerId];

        return new $class($providerCode);
    }
}
