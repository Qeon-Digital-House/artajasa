<?php

namespace Rrq\ArtaJasa;

/**
 * Turns an ArtaJasa client envelope into a verdict.
 *
 * Only a code that definitely refuses a payment may fail it: anything that
 * leaves the outcome open (no answer, an unreadable answer, 68 late response,
 * or a switch/biller fault) is a suspect, recovered by advice/status/reversal
 * and never paid again.
 */
final class ResponseCode
{
    public const SUCCESS = '00';

    public const VERDICT_SUCCESS = 'success';

    public const VERDICT_FAILED = 'failed';

    public const VERDICT_SUSPECT = 'suspect';

    /** Late response, link down, database problem, unable to route, system malfunction. */
    public const UNCERTAIN = ['68', '89', '91', '92', '96'];

    /** Reversal accepted, or already reversed (94 duplicate reversal). */
    public const REVERSED = ['00', '94'];

    /**
     * Verdict of a payment, advice or status answer.
     */
    public static function paymentVerdict(array $result): string
    {
        if (! empty($result['timeout']) || empty($result['ok'])) {
            return self::VERDICT_SUSPECT;
        }

        $code = (string) $result['respCode'];
        if ($code === self::SUCCESS) {
            return self::VERDICT_SUCCESS;
        }

        return in_array($code, self::UNCERTAIN, true) ? self::VERDICT_SUSPECT : self::VERDICT_FAILED;
    }

    /**
     * An inquiry has no money at stake: anything but 00 is simply "no".
     */
    public static function inquirySucceeded(array $result): bool
    {
        return ! empty($result['ok']) && (string) $result['respCode'] === self::SUCCESS;
    }
}
