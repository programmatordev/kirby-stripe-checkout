<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Closure;
use Kirby\Session\Session;

/** @internal Runs a read-modify-write operation under Kirby's native session lock. */
final class SessionWriteLock
{
    /** @var array<int, true> */
    private static array $held = [];

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public static function run(Session $session, Closure $operation): mixed
    {
        $sessionObjectId = spl_object_id($session);

        // Kirby reuses the active write lock, but any commit releases it.
        // A nested cart read from a product resolver must leave the outer mutation in charge of committing.
        if (isset(self::$held[$sessionObjectId])) {
            return $operation();
        }

        // Session::set() would lock only after the read.
        // Kirby's @unstable prepareForWriting() reloads the session under lock once it has a token.
        $session->ensureToken();
        $session->prepareForWriting();
        self::$held[$sessionObjectId] = true;

        try {
            return $operation();
        } finally {
            unset(self::$held[$sessionObjectId]);

            // Committing releases the lock and persists any writes made before an exception.
            $session->commit();
        }
    }
}
