<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Reflection\Attributes\Prop;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;

/** Adapts the synchronized shipping-zone editor to Kirby's field API. */
final class ShippingZonesField extends SynchronizedStructureField
{
    /** @var array<string, string> */
    #[Prop(computed: true)]
    protected array $countryOptions = [];

    #[Prop(computed: true)]
    protected ?string $currency = null;

    protected function adapter(): SynchronizedStructureAdapterInterface
    {
        return new ShippingZoneStructureAdapter();
    }

    /** @return list<array{text: string, value: string}> */
    public function countryOptions(): array
    {
        $countryOptions = [];

        // ShippingCountryOptions already provides localized plain text for the Panel.
        foreach ($this->countryOptions as $countryCode => $countryName) {
            $countryOptions[] = [
                'text' => $countryName,
                'value' => $countryCode,
            ];
        }

        return $countryOptions;
    }

    public function currency(): ?string
    {
        if ($this->currency !== null && $this->currency !== '') {
            return strtoupper($this->currency);
        }

        try {
            return (new RuntimeFactory($this->kirby()))->settings()->currency();
        } catch (ConfigurationException) {
            return null;
        }
    }
}
