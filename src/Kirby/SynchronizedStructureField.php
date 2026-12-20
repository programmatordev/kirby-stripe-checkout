<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use InvalidArgumentException;
use Kirby\Exception\InvalidArgumentException as KirbyInvalidArgumentException;
use Kirby\Form\Field\InputField;
use Kirby\Reflection\Attributes\Prop;

/**
 * Keeps Structure identity and technical data in the default language.
 *
 * Concrete fields provide their own schema adapter and Panel presentation.
 * Secondary-language submissions are always projected back to a label-only overlay,
 * so direct API writes cannot change canonical membership or values.
 * Adapters report neutral PHP argument errors; this Field boundary converts them to Kirby exceptions
 * while other callers can map them differently.
 *
 * @internal
 */
abstract class SynchronizedStructureField extends InputField
{
    /** @var list<array<string, mixed>>|null */
    #[Prop(export: false, setter: 'setLockedValue')]
    protected ?array $lockedValue = null;

    protected mixed $value = [];

    /** @param list<array<string, mixed>> $lockedValue */
    protected function setLockedValue(array $lockedValue): void
    {
        // Generate transient row IDs once for PHP definitions. The stored page value stays independent.
        $this->lockedValue = $this->adapter()->canonical($lockedValue);
    }

    /** @return array<string, mixed> */
    public function props(): array
    {
        /** @var array<string, mixed> $props */
        $props = parent::props();

        return [
            ...$props,
            'serverTechnicalLocked' => $this->technicalLocked(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function toFormValue(): array
    {
        if ($this->lockedValue !== null) {
            return $this->lockedValue;
        }

        try {
            $adapter = $this->adapter();

            if ($this->technicalLocked() === false) {
                return $adapter->canonical($this->value);
            }

            return $adapter->localized($this->canonicalValue($adapter), $this->value);
        } catch (InvalidArgumentException $error) {
            throw new KirbyInvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return list<array<string, mixed>> */
    public function toStoredValue(): array
    {
        try {
            $adapter = $this->adapter();

            if ($this->technicalLocked() === false) {
                return $adapter->canonical($this->value);
            }

            return $adapter->overlay($this->canonicalValue($adapter), $this->value);
        } catch (InvalidArgumentException $error) {
            throw new KirbyInvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return array<string, callable> */
    protected function validations(): array
    {
        return [
            'synchronizedStructure' => fn() => $this->toStoredValue(),
        ];
    }

    abstract protected function adapter(): SynchronizedStructureAdapterInterface;

    /** @return list<array<string, mixed>> */
    private function canonicalValue(SynchronizedStructureAdapterInterface $adapter): array
    {
        return $adapter->canonical($this->model()->content('default')->get($this->name())->value());
    }

    private function technicalLocked(): bool
    {
        // An explicit save language can differ from the current request language.
        return $this->siblingsCollection()->language()->isDefault() === false;
    }
}
