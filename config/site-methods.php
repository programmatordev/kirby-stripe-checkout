<?php

declare(strict_types=1);

use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\StripeCheckout;

return [
    'stripeCheckout' => function (): StripeCheckout {
        static $app = null;
        static $request = null;
        static $instance = null;

        // Kirby binds Site methods to the active Site instance at call time.
        /** @phpstan-ignore-next-line variable.undefined, method.nonObject */
        $kirby = $this->kirby();
        /** @var App $kirby */

        // Share the Cart and one-use Checkout results only within the same request.
        if ($app !== $kirby || $request !== $kirby->request() || $instance === null) {
            $app = $kirby;
            $request = $kirby->request();
            $instance = new StripeCheckout($kirby);
        }

        /** @var StripeCheckout $instance */
        return $instance;
    },
];
