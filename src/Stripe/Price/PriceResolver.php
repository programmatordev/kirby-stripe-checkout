<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Stripe\Price;

use Brick\Math\BigDecimal;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use Stripe\Price;
use Throwable;

/**
 * Retrieves and validates fixed one-time Stripe Prices at the authority boundary.
 *
 * @internal
 */
final class PriceResolver
{
    public function __construct(
        private readonly PriceProviderInterface $priceProvider,
        private readonly StripeCurrencyRegistry $currencies = new StripeCurrencyRegistry(),
    ) {}

    public function resolve(StripePriceReference|string $reference, string $currency): StripePrice
    {
        $priceId = $reference instanceof StripePriceReference
            ? $reference->priceId()
            : (new StripePriceReference($reference))->priceId();

        try {
            return $this->resolveRecord($this->priceProvider->retrieve($priceId), $currency, $priceId);
        } catch (InvalidProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_UNAVAILABLE, $error);
        }
    }

    public function resolveRecord(
        PriceRecord $priceRecord,
        string $currency,
        ?string $expectedPriceId = null,
    ): StripePrice {
        $currency = strtoupper($currency);

        // Catalogue entries have no single requested ID; direct retrieval must match the requested reference.
        if ($expectedPriceId !== null && $priceRecord->priceId !== $expectedPriceId) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
        }

        // New purchases require active catalogue records; historical order reads use their frozen snapshots instead.
        if ($priceRecord->active === false) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
        }

        $this->assertSupportedPricing($priceRecord);

        $productName = $priceRecord->productName;
        $productId = $priceRecord->productId;

        if (is_string($productId) === false) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRODUCT_INELIGIBLE);
        }

        if ($priceRecord->productActive === false) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRODUCT_INELIGIBLE);
        }

        if (is_string($productName) === false) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRODUCT_INELIGIBLE);
        }

        $providerCurrency = strtoupper($priceRecord->currency);

        if ($providerCurrency !== $currency) {
            throw new InvalidProductException(ProductErrorCode::CURRENCY_MISMATCH);
        }

        if ($this->currencies->supports($providerCurrency) === false) {
            throw new InvalidProductException(ProductErrorCode::CURRENCY_MISMATCH);
        }

        $minorAmount = $this->minorAmount($priceRecord);

        try {
            $unitPrice = $this->currencies->fromProviderAmount($minorAmount, $providerCurrency);
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::PRICE_INVALID, $error);
        }

        $taxBehavior = $priceRecord->taxBehavior ?? Price::TAX_BEHAVIOR_UNSPECIFIED;

        // The domain value owns name, image and optional-text validity; the resolver checks provider presence, correlation and eligibility.
        return new StripePrice(
            priceId: $priceRecord->priceId,
            productId: $productId,
            name: $productName,
            unitPrice: $unitPrice,
            taxBehavior: $taxBehavior,
            description: $priceRecord->productDescription,
            images: $priceRecord->productImages,
            nickname: $priceRecord->nickname,
            taxCode: $priceRecord->productTaxCode,
        );
    }

    private function assertSupportedPricing(PriceRecord $priceRecord): void
    {
        if ($priceRecord->type !== Price::TYPE_ONE_TIME) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
        }

        if ($priceRecord->billingScheme !== Price::BILLING_SCHEME_PER_UNIT) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
        }

        // The enum values alone do not rule out additional pricing features in untrusted provider data.
        if (
            $priceRecord->hasCustomUnitAmount
            || $priceRecord->hasRecurring
            || $priceRecord->hasTiers
            || $priceRecord->tiersMode !== null
            || $priceRecord->hasQuantityTransform
        ) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
        }
    }

    private function minorAmount(PriceRecord $priceRecord): int
    {
        try {
            $unitAmountDecimal = $priceRecord->unitAmountDecimal;

            // The snapshot requires integer provider units even when the record supplies a decimal string.
            if ($unitAmountDecimal !== null) {
                if (preg_match('/^[0-9]+(?:\.0+)?$/D', $unitAmountDecimal) !== 1) {
                    throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
                }

                $minorAmount = BigDecimal::of($unitAmountDecimal)->toBigInteger()->toInt();

                if ($priceRecord->unitAmount !== null && $priceRecord->unitAmount !== $minorAmount) {
                    throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
                }

                return $minorAmount;
            }

            if ($priceRecord->unitAmount === null || $priceRecord->unitAmount < 0) {
                throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE);
            }

            return $priceRecord->unitAmount;
        } catch (InvalidProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            // Keep decimal conversion failures classified as ineligible data so resolve() does not report a provider outage.
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INELIGIBLE, $error);
        }
    }
}
