<?php

declare(strict_types=1);

namespace SwagUcp\Mapper;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Entity\UcpCart;

class CartMapper
{
    /**
     * Map a Shopware Cart and UcpCart entity to UCP cart response format.
     *
     * @return array<string, mixed>
     */
    public static function mapCart(Cart $cart, UcpCart $ucpCart, SalesChannelContext $context): array
    {
        $lineItems = self::mapLineItems($cart);
        $totals = self::calculateTotals($cart);
        $baseUrl = self::getBaseUrl($context);

        return [
            'id' => $ucpCart->id,
            'line_items' => $lineItems,
            'currency' => $context->getCurrency()->getIsoCode(),
            'totals' => $totals,
            'continue_url' => $baseUrl,
            'expires_at' => $ucpCart->expiresAt->format('c'),
            'messages' => [],
        ];
    }

    /**
     * Map Shopware cart line items to UCP line item format.
     *
     * @return list<array<string, mixed>>
     */
    private static function mapLineItems(Cart $cart): array
    {
        $ucpLineItems = [];

        foreach ($cart->getLineItems() as $lineItem) {
            if ($lineItem->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE) {
                continue;
            }

            $price = $lineItem->getPrice();
            $unitPriceCents = $price !== null ? (int) round($price->getUnitPrice() * 100) : 0;
            $totalPriceCents = $price !== null ? (int) round($price->getTotalPrice() * 100) : 0;

            $productId = $lineItem->getReferencedId() ?? $lineItem->getId();
            $label = $lineItem->getLabel() ?? 'Product';

            $lineItemTotals = [
                ['type' => 'subtotal', 'amount' => $totalPriceCents],
                ['type' => 'total', 'amount' => $totalPriceCents],
            ];

            $ucpLineItems[] = [
                'id' => 'li_' . $lineItem->getId(),
                'item' => [
                    'id' => $productId,
                    'title' => $label,
                    'price' => $unitPriceCents,
                ],
                'quantity' => $lineItem->getQuantity(),
                'totals' => $lineItemTotals,
            ];
        }

        return $ucpLineItems;
    }

    /**
     * Calculate cart-level totals from Shopware Cart.
     *
     * @return list<array<string, mixed>>
     */
    private static function calculateTotals(Cart $cart): array
    {
        $totals = [];
        $price = $cart->getPrice();

        // Subtotal (net price)
        $netPrice = $price->getNetPrice();
        $totals[] = [
            'type' => 'subtotal',
            'amount' => (int) round($netPrice * 100),
        ];

        // Estimated tax
        $taxTotal = 0.0;
        $calculatedTaxes = $price->getCalculatedTaxes();
        if ($calculatedTaxes !== null) {
            foreach ($calculatedTaxes as $tax) {
                $taxTotal += $tax->getTax();
            }
        }
        if ($taxTotal > 0) {
            $totals[] = [
                'type' => 'estimated_tax',
                'amount' => (int) round($taxTotal * 100),
            ];
        }

        // Total (gross price)
        $totalPrice = $price->getTotalPrice();
        $totals[] = [
            'type' => 'total',
            'amount' => (int) round($totalPrice * 100),
        ];

        return $totals;
    }

    private static function getBaseUrl(SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();
        $domain = $domains?->first();

        return $domain?->getUrl() ?? '';
    }
}
