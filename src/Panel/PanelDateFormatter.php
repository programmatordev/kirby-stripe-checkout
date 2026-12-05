<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;

/** @internal Formats Panel dates in the application's timezone. */
final class PanelDateFormatter
{
    public static function format(?DateTimeImmutable $date, string $locale, bool $includeSeconds = true): ?string
    {
        if ($date === null) {
            return null;
        }

        $timezone = date_default_timezone_get();
        $formatter = new IntlDateFormatter(
            locale: $locale,
            dateType: IntlDateFormatter::NONE,
            timeType: IntlDateFormatter::NONE,
            timezone: $timezone,
            calendar: IntlDateFormatter::GREGORIAN,
            pattern: $includeSeconds ? 'dd MMM yyyy HH:mm:ss' : 'dd MMM yyyy HH:mm',
        );
        $formattedDate = $formatter->format($date);

        return is_string($formattedDate)
            ? $formattedDate
            : $date->setTimezone(new DateTimeZone($timezone))->format($includeSeconds ? 'd M Y H:i:s' : 'd M Y H:i');
    }
}
