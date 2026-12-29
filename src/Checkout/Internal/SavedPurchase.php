<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;

/** @internal Recovery facts from one validated Order read, scoped to the current submission. */
final readonly class SavedPurchase
{
    public CheckoutStatus $checkoutStatus;
    public SessionRequest $sessionRequest;
    public SessionRequestContext $sessionRequestContext;
    public ?CheckoutSessionAssociation $openSessionAssociation;
    public ?string $guestReference;
    public string $bindingFingerprint;
    public string $tokenHash;
    public string $stripeApiVersion;
    public CredentialMode $credentialMode;
    public string $credentialFingerprint;
    public string $idempotencyKey;
    public DateTimeImmutable $retryUntil;
    public ?CheckoutSessionFailureType $nonRetryableFailure;

    /** @param array<string, mixed> $data Canonical Order data from OrderPageStore. */
    public function __construct(array $data)
    {
        /** @var array<string, mixed> $checkoutAttempt */
        $checkoutAttempt = $data['checkoutAttempt'];
        $this->checkoutStatus = CheckoutStatus::from(OrderData::string($data['checkoutStatus']));
        $this->guestReference = OrderData::nullableString($checkoutAttempt['guestReference']);
        $this->bindingFingerprint = OrderData::string($checkoutAttempt['bindingFingerprint']);
        $this->tokenHash = OrderData::string($checkoutAttempt['tokenHash']);
        $this->stripeApiVersion = OrderData::string($checkoutAttempt['stripeApiVersion']);
        $this->credentialMode = CredentialMode::from(OrderData::string($checkoutAttempt['credentialMode']));
        $this->credentialFingerprint = OrderData::string($checkoutAttempt['credentialFingerprint']);
        $this->idempotencyKey = OrderData::string($checkoutAttempt['idempotencyKey']);
        $this->retryUntil = OrderData::date($checkoutAttempt['retryUntil']);
        $this->nonRetryableFailure = self::nonRetryableFailureFromOrderData($data);

        /** @var array<string, mixed> $parameters Saved after customization so retries never rerun the filters. */
        $parameters = $checkoutAttempt['sessionRequest'];
        $this->sessionRequest = new SessionRequest($parameters);
        $this->sessionRequestContext = new SessionRequestContext(
            order: OrderSerializer::orderCreationContext($data),
            locale: OrderData::text($parameters['locale'] ?? null, 80),
            expiresAt: OrderData::date($data['checkoutExpiresAt']),
            initiatingUrl: OrderData::text($checkoutAttempt['initiatingUrl'], 2048),
            successDestination: OrderData::text($checkoutAttempt['successUrl'], 2048),
            cancelDestination: OrderData::nullableString($checkoutAttempt['cancelUrl']),
            returnDestination: OrderData::nullableString($checkoutAttempt['returnUrl']),
        );
        $this->openSessionAssociation = $this->checkoutStatus === CheckoutStatus::Open
            ? CheckoutSessionAssociation::fromOrderData($data, $this->sessionRequest) : null;
    }

    /** @param array<string, mixed> $data Canonical Order data from OrderPageStore. */
    public static function nonRetryableFailureFromOrderData(array $data): ?CheckoutSessionFailureType
    {
        /** @var array{providerFailure: ?array{type: string, retryable: bool}} $checkoutAttempt */
        $checkoutAttempt = $data['checkoutAttempt'];
        $providerFailure = $checkoutAttempt['providerFailure'];

        if ($providerFailure === null || $providerFailure['retryable']) {
            return null;
        }

        $type = CheckoutSessionFailureType::from($providerFailure['type']);

        if ($data['checkoutStatus'] !== CheckoutStatus::CreationUncertain->value) {
            return $type;
        }

        // A failed replay cannot settle the original POST. Keep the provider failure on the Order for diagnosis.
        return match ($type) {
            CheckoutSessionFailureType::Rejected, CheckoutSessionFailureType::Unavailable => CheckoutSessionFailureType::Uncertain,
            default => $type,
        };
    }
}
