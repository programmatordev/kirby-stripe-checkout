<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Housekeeping\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/** @internal Selects native Order identities without validating the full inventory first. */
final readonly class OrderReferenceSelector
{
    private const INVALID_SELECTION_MESSAGE = 'Invalid Order reference selection.';

    public function __construct(private OrderPageStore $orderPageStore) {}

    public function select(?string $afterPageUuid, int $limit): OrderReferenceBatch
    {
        if ($afterPageUuid !== null) {
            OrderData::uuid($afterPageUuid);
        }

        if ($limit < 1) {
            throw new InvalidArgumentException(self::INVALID_SELECTION_MESSAGE);
        }

        $orderPageUuids = [];

        foreach ($this->orderPageStore->container()?->childrenAndDrafts() ?? [] as $page) {
            $orderPageUuids[] = OrderData::pageUuid($page->slug());
        }

        sort($orderPageUuids, SORT_STRING);
        $selectedOrderPageUuids = [];
        $hasMore = false;
        $lastOrderPageUuid = null;

        foreach ($orderPageUuids as $orderPageUuid) {
            if ($afterPageUuid !== null && strcmp($orderPageUuid, $afterPageUuid) <= 0) {
                continue;
            }

            if (count($selectedOrderPageUuids) === $limit) {
                $hasMore = true;
                break;
            }

            $selectedOrderPageUuids[] = $orderPageUuid;
            $lastOrderPageUuid = $orderPageUuid;
        }

        return new OrderReferenceBatch(
            pageUuids: $selectedOrderPageUuids,
            continueAfterPageUuid: $hasMore ? $lastOrderPageUuid : null,
        );
    }
}
