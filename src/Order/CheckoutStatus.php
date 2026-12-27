<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order;

use Stripe\Checkout\Session;

enum CheckoutStatus: string
{
    case Creating = 'creating';
    case CreationUncertain = 'creation_uncertain';
    case CreationFailed = 'creation_failed';
    case Open = 'open';
    case Complete = 'complete';
    case Expired = 'expired';

    /**
     * tryFrom() would also accept the local creation states as Stripe Session statuses.
     *
     * @return self::Open|self::Complete|self::Expired|null
     */
    public static function fromStripe(?string $status): ?self
    {
        return match ($status) {
            Session::STATUS_OPEN => self::Open,
            Session::STATUS_COMPLETE => self::Complete,
            Session::STATUS_EXPIRED => self::Expired,
            default => null,
        };
    }
}
