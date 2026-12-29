<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;
use Throwable;

/** @internal Formats display labels only; never generates an order's identity. */
final class OrderNumberFormatter
{
    /** @param (Closure(string): string)|null $formatter */
    public function __construct(private readonly ?Closure $formatter = null) {}

    public function format(string $orderUuid): string
    {
        $orderPageUuid = OrderData::pageUuid($orderUuid);

        try {
            $orderNumber = $this->formatter === null
                ? 'ORD-' . strtoupper($orderUuid)
                : ($this->formatter)($orderPageUuid);

            // Check controls before trimming so a trailing newline isn't accepted.
            $orderNumber = OrderData::string($orderNumber);

            if (TextValidator::isSingleLine($orderNumber) === false) {
                throw new OrderDataException();
            }

            return OrderData::text(trim($orderNumber), 80);
        } catch (Throwable) {
            throw new OrderDataException(OrderErrorCode::NUMBER_INVALID);
        }
    }
}
