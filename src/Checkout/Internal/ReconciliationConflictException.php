<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use RuntimeException;

/** @internal Another writer changed the Order facts during the Stripe read, invalidating the observation. */
final class ReconciliationConflictException extends RuntimeException {}
