<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

use LogicException;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use SensitiveParameter;

/**
 * Keeps validated Stripe credentials inside the internal configuration graph.
 *
 * @internal
 */
final class StripeConfiguration
{
    public function __construct(
        #[SensitiveParameter]
        private readonly ?string $secretKey,
        #[SensitiveParameter]
        private readonly ?string $publishableKey = null,
        #[SensitiveParameter]
        private readonly ?string $webhookSecret = null,
    ) {}

    public function secretKey(): ?string
    {
        return $this->secretKey;
    }

    /** A mode mismatch blocks Checkout, but remote Diagnostics and catalogue reads can still use the server key. */
    public function requireMatchingKeyModes(): void
    {
        $secretKeyMode = $this->secretKeyMode();
        $publishableKeyMode = $this->publishableKeyMode();

        // Only known modes can conflict. Embedded Checkout separately requires a recognized publishable key.
        if (
            $secretKeyMode !== CredentialMode::Unknown
            && $publishableKeyMode !== CredentialMode::Unknown
            && $secretKeyMode !== $publishableKeyMode
        ) {
            throw new ConfigurationException(
                ConfigurationErrorCode::CREDENTIAL_MODE_MISMATCH,
                'stripe.publishableKey',
            );
        }
    }

    public function requirePublishableKey(): string
    {
        if ($this->publishableKey === null) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.publishableKey');
        }

        if ($this->hasUnrecognizedPublishableKey()) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'stripe.publishableKey');
        }

        return $this->publishableKey;
    }

    public function hasSecretKey(): bool
    {
        return $this->secretKey !== null;
    }

    public function hasPublishableKey(): bool
    {
        return $this->publishableKey !== null;
    }

    public function hasUnrecognizedPublishableKey(): bool
    {
        if ($this->publishableKey === null) {
            return false;
        }

        // A valid prefix alone would expose a second credential pasted alongside the publishable key.
        // Only the publishable key may reach Stripe.js. See https://docs.stripe.com/keys
        return $this->publishableKeyMode() === CredentialMode::Unknown
            || in_array($this->publishableKey, ['pk_test_', 'pk_live_'], true)
            || preg_match('/\s|[sr]k_(?:test|live)_|whsec_/u', $this->publishableKey) !== 0;
    }

    public function hasWebhookSecret(): bool
    {
        return $this->webhookSecret !== null;
    }

    public function secretKeyMode(): CredentialMode
    {
        return $this->detectMode($this->secretKey, ['sk', 'rk']);
    }

    /** Returns an opaque, scope-specific identity without exposing the credential. */
    public function secretKeyFingerprint(string $scope): string
    {
        if ($this->secretKey === null || trim($scope) === '') {
            throw new LogicException('A Stripe credential and fingerprint scope are required.');
        }

        return hash_hmac('sha256', $scope, $this->secretKey);
    }

    public function publishableKeyMode(): CredentialMode
    {
        return $this->detectMode($this->publishableKey, ['pk']);
    }

    /** @return array<string, bool|string> */
    public function __debugInfo(): array
    {
        return [
            'secretKeyConfigured' => $this->hasSecretKey(),
            'publishableKeyConfigured' => $this->hasPublishableKey(),
            'webhookSecretConfigured' => $this->hasWebhookSecret(),
            'secretKeyMode' => $this->secretKeyMode()->value,
            'publishableKeyMode' => $this->publishableKeyMode()->value,
        ];
    }

    /** Prevents credential-bearing configuration from being serialized. */
    public function __serialize(): array
    {
        throw new LogicException('Stripe credentials cannot be serialized.');
    }

    /**
     * @param list<string> $prefixes
     */
    private function detectMode(?string $key, array $prefixes): CredentialMode
    {
        if ($key === null) {
            return CredentialMode::Unknown;
        }

        foreach ($prefixes as $prefix) {
            if (str_starts_with($key, $prefix . '_test_')) {
                return CredentialMode::Test;
            }

            if (str_starts_with($key, $prefix . '_live_')) {
                return CredentialMode::Live;
            }
        }

        return CredentialMode::Unknown;
    }
}
