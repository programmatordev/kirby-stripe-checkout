<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout;

/** PHP exceptions retain these details while Hosted forms and JSON expose checkout.preparation_failed. */
final class SessionRequestErrorCode
{
    public const FILTER_FAILED = 'session_request.filter_failed';

    public const FILTER_INVALID = 'session_request.filter_invalid';

    public const INVARIANT_VIOLATION = 'session_request.invariant_violation';

    public const PARAMETER_INVALID = 'session_request.parameter_invalid';

    public const PARAMETER_PROTECTED = 'session_request.parameter_protected';
}
