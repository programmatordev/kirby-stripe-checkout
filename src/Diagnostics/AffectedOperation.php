<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics;

/** @internal Operation identifiers included in local and remote diagnostic reports. */
final class AffectedOperation
{
    public const CART = 'cart';

    public const CART_HTML = 'cart_html';

    public const CHECKOUT = 'checkout';

    public const HOUSEKEEPING = 'housekeeping';

    public const ORDER_SYNC = 'order_sync';

    public const PANEL = 'panel';

    public const REMOTE_DIAGNOSTICS = 'remote_diagnostics';

    public const WEBHOOK = 'webhook';

    public const STRIPE_SERVER_OPERATIONS = [
        self::CHECKOUT,
        self::WEBHOOK,
        self::ORDER_SYNC,
        self::HOUSEKEEPING,
        self::REMOTE_DIAGNOSTICS,
    ];
}
