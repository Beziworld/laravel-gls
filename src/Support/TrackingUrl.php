<?php

declare(strict_types=1);

namespace Beziworld\Gls\Support;

/**
 * Links to the public GLS Poland parcel tracking page.
 */
final class TrackingUrl
{
    public const string POLISH = 'https://gls-group.com/PL/pl/sledzenie-paczek/?match=';

    public const string ENGLISH = 'https://gls-group.com/PL/en/parcel-tracking/?match=';

    /**
     * Tracking page of a parcel number.
     *
     * @param string $language "pl" or "en"; any other value falls back to Polish.
     */
    public static function for(string $parcelNumber, string $language = 'pl'): string
    {
        $base = strtolower($language) === 'en' ? self::ENGLISH : self::POLISH;

        return $base . rawurlencode(trim($parcelNumber));
    }
}
