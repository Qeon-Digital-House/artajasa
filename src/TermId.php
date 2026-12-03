<?php

namespace Rrq\ArtaJasa;

/**
 * AJ's transId.termId: "String, max 15 digit, M, Unique terminal ID per
 * end-user / mobile number". The end-user is the RRQ buyer, so termId is the
 * buyer's mobile number (contact_no), digits only, in 62 form.
 *
 * A number that does not fit (empty, too short, more than 15 digits) gives
 * null, and the client falls back to config('artajasa.term_id').
 */
final class TermId
{
    public const MAX_LENGTH = 15;

    private const MIN_LENGTH = 8;

    public static function fromMobile($contactNo): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $contactNo);

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        $length = strlen($digits);

        return $length >= self::MIN_LENGTH && $length <= self::MAX_LENGTH ? $digits : null;
    }
}
