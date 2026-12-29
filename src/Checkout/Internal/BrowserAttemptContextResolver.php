<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/** @internal Resolves one accepted browser attempt against its persisted Order facts. */
final readonly class BrowserAttemptContextResolver
{
    public function __construct(
        private App $kirby,
        private BrowserAttemptStore $browserAttemptStore,
    ) {}

    /**
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $checkoutAttempt
     */
    public function forOrder(
        string $pageUuid,
        array $orderData,
        array $checkoutAttempt,
        UiMode $uiMode,
        DateTimeImmutable $checkedAt,
    ): ?BrowserAttemptContext {
        $checkoutSource = CheckoutSource::from(OrderData::string($checkoutAttempt['source']));
        $userUuid = $this->kirby->user()?->uuid()?->toString();
        $guestReference = BrowserAttemptContext::guestReferenceFor($userUuid, (string) $this->kirby->csrf());
        $browserAttemptContext = $this->browserAttemptStore->findBoundContextForOrder(
            pageUuid: $pageUuid,
            tokenHash: OrderData::string($checkoutAttempt['tokenHash']),
            bindingFingerprint: OrderData::string($checkoutAttempt['bindingFingerprint']),
            userUuid: $userUuid,
            guestReference: $guestReference,
            checkedAt: $checkedAt,
        );

        if ($browserAttemptContext === null) {
            return null;
        }

        if ($browserAttemptContext->checkoutSource() !== $checkoutSource) {
            return null;
        }

        if ($browserAttemptContext->uiMode() !== $uiMode) {
            return null;
        }

        if ($browserAttemptContext->languageCode() !== OrderData::nullableString($orderData['languageCode'] ?? null)) {
            return null;
        }

        if ($browserAttemptContext->cartRevision() !== OrderData::nullableString($checkoutAttempt['cartRevision'])) {
            return null;
        }

        $orderUserUuid = OrderData::nullableString($orderData['userUuid'] ?? null);
        $orderGuestReference = OrderData::nullableString($checkoutAttempt['guestReference']);

        return $browserAttemptContext->matchesActor($orderUserUuid, $orderGuestReference) ? $browserAttemptContext : null;
    }
}
