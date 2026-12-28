<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutUrlValidator;

final class CheckoutUrlValidatorTest extends TestCase
{
    #[DataProvider('destinations')]
    public function testDestinationPolicy(string $url, bool $requiresHttps, bool $valid): void
    {
        $this->assertSame($valid, CheckoutUrlValidator::isDestination($url, $requiresHttps));
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function destinations(): iterable
    {
        yield 'HTTP allowed' => ['http://store.example/checkout', false, true];
        yield 'HTTPS required and used' => ['https://store.example/checkout', true, true];
        yield 'local HTTP rejected' => ['http://store.ddev.site/checkout', true, false];
        yield 'loopback HTTP rejected' => ['http://127.0.0.1/checkout', true, false];
        yield 'public HTTP rejected' => ['http://store.example/checkout', true, false];
        yield 'credentials' => ['https://user:password@store.example/checkout', false, false];
        yield 'unsupported scheme' => ['javascript:alert(1)', false, false];
    }

    public function testPersistedAndPresentationPoliciesAreNarrower(): void
    {
        $this->assertTrue(CheckoutUrlValidator::isPersistedDestination('http://store.example/checkout', requiresHttps: false));
        $this->assertFalse(CheckoutUrlValidator::isPersistedDestination('http://store.example/checkout', requiresHttps: true));
        $this->assertFalse(CheckoutUrlValidator::isPersistedDestination('http://localhost/checkout', requiresHttps: true));
        $this->assertFalse(CheckoutUrlValidator::isPersistedDestination('https://store.example/checkout#fragment', requiresHttps: false));
        $this->assertFalse(CheckoutUrlValidator::isPersistedDestination('https://store.example/checkout?_stripe_checkout_result=token', requiresHttps: false));
        $this->assertFalse(CheckoutUrlValidator::isPersistedDestination('https://store.example/checkout?_stripe_checkout_form_result=token', requiresHttps: false));
        $this->assertTrue(CheckoutUrlValidator::isHostedCheckoutUrl('https://checkout.stripe.com/c/pay/session'));
        $this->assertFalse(CheckoutUrlValidator::isHostedCheckoutUrl('http://checkout.stripe.com/c/pay/session'));
    }
}
