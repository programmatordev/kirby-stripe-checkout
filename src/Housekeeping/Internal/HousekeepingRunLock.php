<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Housekeeping\Internal;

use Closure;
use Exception;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
use ProgrammatorDev\StripeCheckout\Housekeeping\Exception\HousekeepingException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;

/** @internal Excludes overlapping CLI and Panel housekeeping invocations without waiting. */
final class HousekeepingRunLock
{
    private static bool $held = false;

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public static function run(App $kirby, Closure $operation): mixed
    {
        if (self::$held) {
            throw new HousekeepingException(HousekeepingErrorCode::LOCKED);
        }

        $directory = $kirby->root('site') . '/storage/stripe-checkout';

        // Keep the file in place so every invocation locks the same file.
        try {
            $handle = Dir::make($directory) ? fopen($directory . '/housekeeping.lock', 'c') : false;
        } catch (Exception) {
            // Kirby can throw for both directory creation and file opening.
            $handle = false;
        }

        if ($handle === false) {
            throw new HousekeepingException(HousekeepingErrorCode::WRITE_FAILED);
        }

        try {
            if (flock($handle, LOCK_EX | LOCK_NB) === false) {
                throw new HousekeepingException(HousekeepingErrorCode::LOCKED);
            }

            self::$held = true;

            return $operation();
        } finally {
            self::$held = false;
            fclose($handle);
        }
    }
}
