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

    public const HOUSEKEEPING_RECOVERY = 'housekeeping_recovery';

    public const HOUSEKEEPING_DELETION = 'housekeeping_deletion';

    public const ORDER_SYNC = 'order_sync';

    public const PANEL = 'panel';

    public const REMOTE_DIAGNOSTICS = 'remote_diagnostics';

    public const WEBHOOK = 'webhook';

    public const RETENTION_POLICY_OPERATIONS = [
        self::HOUSEKEEPING_RECOVERY,
        self::HOUSEKEEPING_DELETION,
    ];

    public const STRIPE_SERVER_OPERATIONS = [
        self::CHECKOUT,
        self::WEBHOOK,
        self::ORDER_SYNC,
        self::HOUSEKEEPING_RECOVERY,
        self::REMOTE_DIAGNOSTICS,
    ];
}
