<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Money\MoneyFormatter;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use ProgrammatorDev\StripeCheckout\Translation\LocaleResolver;

/** @internal Shared columns and cells for Kirby's Panel order tables. */
final readonly class OrderTable
{
    private MoneyFormatter $moneyFormatter;

    private string $panelLocale;

    public function __construct(App $kirby)
    {
        $this->moneyFormatter = new MoneyFormatter($kirby);
        $this->panelLocale = (new LocaleResolver($kirby))->panel();
    }

    /** @return array<string, array<string, mixed>> */
    public static function columns(
        string $dateField,
        string $dateLabelKey,
        string $mobileColumn = 'status',
    ): array {
        return [
            'title' => [
                'label' => Catalogue::translatePanel('orders.fields.orderNumber'),
                'mobile' => true,
                'type' => 'url',
            ],
            // Text preserves the store timezone. Kirby's date preview formats in the browser's timezone.
            $dateField => [
                'label' => Catalogue::translatePanel($dateLabelKey),
                'mobile' => $mobileColumn === $dateField,
                'type' => 'text',
                'width' => '1/6',
            ],
            'customer' => [
                'label' => Catalogue::translatePanel('orders.fields.customer'),
                'type' => 'text',
                'width' => '1/4',
            ],
            'status' => [
                'label' => Catalogue::translatePanel('orders.fields.status'),
                'mobile' => $mobileColumn === 'status',
                'type' => 'stripe-checkout-order-state',
                'width' => '1/5',
            ],
            'total' => [
                'align' => 'right',
                'label' => Catalogue::translatePanel('orders.fields.total'),
                'mobile' => $mobileColumn === 'total',
                'width' => '1/8',
            ],
        ];
    }

    public function formattedDate(?DateTimeImmutable $date): ?string
    {
        return PanelDateFormatter::format(date: $date, locale: $this->panelLocale, includeSeconds: false);
    }

    /** @return array{title: array{href: string, text: string}, customer: string, status: list<array{key: string, text: string, theme: string}>, total: string} */
    public function cells(OrderSummary $orderSummary): array
    {
        $total = $orderSummary->total();

        return [
            'title' => [
                'href' => OrderViewController::url($orderSummary->orderPage()),
                'text' => $orderSummary->orderNumber(),
            ],
            'customer' => $orderSummary->customerEmail() ?? '–',
            'status' => self::statusTags($orderSummary),
            'total' => $total === null ? '–' : $this->moneyFormatter->format($total, locale: $this->panelLocale),
        ];
    }

    /** @return list<array{key: string, text: string, theme: string}> */
    private static function statusTags(OrderSummary $orderSummary): array
    {
        $checkoutStatus = $orderSummary->checkoutStatus();

        if ($checkoutStatus !== CheckoutStatus::Complete) {
            return [[
                'key' => 'checkout-' . $checkoutStatus->value,
                'text' => Catalogue::translatePanel('orders.index.option.checkout.' . $checkoutStatus->value),
                'theme' => match ($checkoutStatus) {
                    CheckoutStatus::CreationFailed => 'negative',
                    CheckoutStatus::CreationUncertain,
                    CheckoutStatus::Expired => 'notice',
                    default => 'info',
                },
            ]];
        }

        $paymentStatus = $orderSummary->paymentStatus();
        // Show the payment status first. Add refund and dispute tags only when they apply.
        $tags = [[
            'key' => 'payment-' . $paymentStatus->value,
            'text' => Catalogue::translatePanel('orders.index.status.payment.' . $paymentStatus->value),
            'theme' => match ($paymentStatus) {
                PaymentStatus::Paid,
                PaymentStatus::NoPaymentRequired => 'positive',
                PaymentStatus::Pending => 'notice',
                PaymentStatus::Failed => 'negative',
                PaymentStatus::Unpaid => 'passive',
            },
        ]];

        $refundStatus = $orderSummary->refundStatus();

        if ($refundStatus !== RefundStatus::None) {
            $tags[] = [
                'key' => 'refund-' . $refundStatus->value,
                'text' => Catalogue::translatePanel('orders.index.status.refund.' . $refundStatus->value),
                'theme' => match ($refundStatus) {
                    RefundStatus::Pending,
                    RefundStatus::Partial => 'notice',
                    RefundStatus::Full => 'passive',
                    RefundStatus::Failed => 'negative',
                },
            ];
        }

        $disputeStatus = $orderSummary->disputeStatus();

        if ($disputeStatus !== DisputeStatus::None) {
            $tags[] = [
                'key' => 'dispute-' . $disputeStatus->value,
                'text' => Catalogue::translatePanel('orders.index.status.dispute.' . $disputeStatus->value),
                'theme' => match ($disputeStatus) {
                    DisputeStatus::NeedsResponse,
                    DisputeStatus::ResolvedLost => 'negative',
                    DisputeStatus::UnderReview,
                    DisputeStatus::Mixed => 'notice',
                    DisputeStatus::ResolvedFavorable => 'positive',
                },
            ];
        }

        return $tags;
    }
}
