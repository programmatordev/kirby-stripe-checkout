<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics;

enum DiagnosticStatus: string
{
    case Fail = 'fail';
    case NotVerifiable = 'not_verifiable';
    case Pass = 'pass';
    case Warning = 'warning';

    /** @param list<self> $statuses */
    public static function combine(array $statuses): self
    {
        return match (true) {
            in_array(self::Fail, $statuses, true) => self::Fail,
            in_array(self::Warning, $statuses, true) => self::Warning,
            in_array(self::NotVerifiable, $statuses, true) => self::NotVerifiable,
            default => self::Pass,
        };
    }
}
