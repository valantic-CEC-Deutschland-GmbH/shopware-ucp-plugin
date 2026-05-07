<?php

declare(strict_types=1);

namespace SwagUcp\Mapper;

use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition\OrderDeliveryPositionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use SwagUcp\Entity\UcpCheckoutSession;

class OrderMapper
{
    /**
     * Map a Shopware OrderEntity to UCP order format.
     *
     * @return array<string, mixed>
     */
    public static function mapOrder(OrderEntity $order, ?UcpCheckoutSession $session, string $shopUrl): array
    {
        $lineItems = self::mapLineItems($order);
        $fulfillment = self::mapFulfillment($order, $lineItems);
        $totals = self::mapOrderTotals($order);

        $mapped = [
            'id' => 'order_' . $order->getId(),
            'checkout_id' => $session !== null ? $session->id : null,
            'permalink_url' => rtrim($shopUrl, '/') . '/account/order/edit/' . $order->getId(),
            'currency' => $order->getCurrency()?->getIsoCode() ?? 'EUR',
            'line_items' => $lineItems,
            'fulfillment' => $fulfillment,
            'adjustments' => [],
            'totals' => $totals,
        ];

        return $mapped;
    }

    /**
     * Map order line items to UCP format.
     *
     * @return list<array<string, mixed>>
     */
    private static function mapLineItems(OrderEntity $order): array
    {
        $orderLineItems = $order->getLineItems();
        if ($orderLineItems === null) {
            return [];
        }

        $deliveries = $order->getDeliveries();
        $ucpLineItems = [];

        foreach ($orderLineItems as $lineItem) {
            // Only include product-type line items
            if ($lineItem->getType() !== 'product') {
                continue;
            }

            $quantity = $lineItem->getQuantity();
            $fulfilled = self::getFulfilledQuantity($lineItem->getId(), $deliveries);
            $status = self::deriveLineItemStatus($quantity, $fulfilled, $order);

            $unitPrice = $lineItem->getUnitPrice();
            $totalPrice = $lineItem->getTotalPrice();

            // Prices in UCP are in minor units (cents)
            $unitPriceCents = (int) round($unitPrice * 100);
            $subtotalCents = (int) round($totalPrice * 100);

            $productId = $lineItem->getProductId() ?? $lineItem->getReferencedId() ?? $lineItem->getId();
            $productName = $lineItem->getLabel();

            $ucpLineItems[] = [
                'id' => 'li_' . $lineItem->getId(),
                'item' => [
                    'id' => $productId,
                    'title' => $productName,
                    'price' => $unitPriceCents,
                ],
                'quantity' => [
                    'total' => $quantity,
                    'fulfilled' => $fulfilled,
                ],
                'status' => $status,
                'totals' => [
                    ['type' => 'subtotal', 'amount' => $subtotalCents],
                    ['type' => 'total', 'amount' => $subtotalCents],
                ],
            ];
        }

        return $ucpLineItems;
    }

    /**
     * Get the fulfilled quantity for a line item from delivery positions.
     */
    private static function getFulfilledQuantity(string $lineItemId, ?OrderDeliveryCollection $deliveries): int
    {
        if ($deliveries === null) {
            return 0;
        }

        $fulfilled = 0;

        foreach ($deliveries as $delivery) {
            $stateMachine = $delivery->getStateMachineState();
            $deliveryState = $stateMachine?->getTechnicalName() ?? 'open';

            // Only count as fulfilled if delivery state is "shipped" or "delivered"
            if (!\in_array($deliveryState, ['shipped', 'delivered'], true)) {
                continue;
            }

            $positions = $delivery->getPositions();
            if ($positions === null) {
                continue;
            }

            foreach ($positions as $position) {
                if ($position->getOrderLineItemId() === $lineItemId) {
                    $fulfilled += $position->getQuantity();
                }
            }
        }

        return $fulfilled;
    }

    /**
     * Derive line item status according to UCP spec.
     *
     * Status Derivation:
     *   if (total == 0) -> "removed"
     *   else if (fulfilled == total) -> "fulfilled"
     *   else if (fulfilled > 0) -> "partial"
     *   else -> "processing"
     */
    private static function deriveLineItemStatus(int $total, int $fulfilled, OrderEntity $order): string
    {
        // Check for order-level cancellation
        $orderState = $order->getStateMachineState()?->getTechnicalName() ?? '';
        if ($orderState === 'cancelled') {
            return 'removed';
        }

        if ($total === 0) {
            return 'removed';
        }

        if ($fulfilled >= $total) {
            return 'fulfilled';
        }

        if ($fulfilled > 0) {
            return 'partial';
        }

        return 'processing';
    }

    /**
     * Map fulfillment data (expectations + events) from Shopware deliveries.
     *
     * @param list<array<string, mixed>> $ucpLineItems
     *
     * @return array<string, mixed>
     */
    private static function mapFulfillment(OrderEntity $order, array $ucpLineItems): array
    {
        $deliveries = $order->getDeliveries();

        $expectations = [];
        $events = [];

        if ($deliveries !== null) {
            foreach ($deliveries as $delivery) {
                $expectations[] = self::mapExpectation($delivery, $ucpLineItems);
                $events = array_merge($events, self::mapFulfillmentEvents($delivery, $ucpLineItems));
            }
        }

        return [
            'expectations' => $expectations,
            'events' => $events,
        ];
    }

    /**
     * Map a single Shopware delivery to a UCP fulfillment expectation.
     *
     * @param list<array<string, mixed>> $ucpLineItems
     *
     * @return array<string, mixed>
     */
    private static function mapExpectation(OrderDeliveryEntity $delivery, array $ucpLineItems): array
    {
        $lineItemRefs = [];
        $positions = $delivery->getPositions();

        if ($positions !== null) {
            foreach ($positions as $position) {
                $lineItemRefs[] = [
                    'id' => 'li_' . $position->getOrderLineItemId(),
                    'quantity' => $position->getQuantity(),
                ];
            }
        }

        // Build destination from shipping address
        $destination = self::mapDestination($delivery);

        // Get shipping method description
        $shippingMethod = $delivery->getShippingMethod();
        $description = $shippingMethod?->getName() ?? 'Standard Shipping';

        return [
            'id' => 'exp_' . $delivery->getId(),
            'line_items' => $lineItemRefs,
            'method_type' => 'shipping',
            'destination' => $destination,
            'description' => $description,
        ];
    }

    /**
     * Map delivery shipping address to UCP destination format.
     *
     * @return array<string, string>
     */
    private static function mapDestination(OrderDeliveryEntity $delivery): array
    {
        $address = $delivery->getShippingOrderAddress();

        if ($address === null) {
            return [];
        }

        $destination = [
            'street_address' => $address->getStreet(),
            'address_locality' => $address->getCity(),
            'postal_code' => $address->getZipcode(),
        ];

        // Region (state)
        $state = $address->getCountryState();
        if ($state !== null) {
            $destination['address_region'] = $state->getShortCode() ?? $state->getName();
        }

        // Country
        $country = $address->getCountry();
        if ($country !== null) {
            $destination['address_country'] = $country->getIso() ?? '';
        }

        return $destination;
    }

    /**
     * Map delivery state to UCP fulfillment events.
     *
     * Shopware delivery states mapped to UCP event types:
     *   open       -> processing
     *   shipped    -> shipped
     *   delivered  -> delivered
     *   returned   -> returned
     *   cancelled  -> cancelled
     *
     * @param list<array<string, mixed>> $ucpLineItems
     *
     * @return list<array<string, mixed>>
     */
    private static function mapFulfillmentEvents(OrderDeliveryEntity $delivery, array $ucpLineItems): array
    {
        $events = [];
        $stateMachine = $delivery->getStateMachineState();

        if ($stateMachine === null) {
            return $events;
        }

        $technicalName = $stateMachine->getTechnicalName();
        $eventType = self::mapDeliveryStateToEventType($technicalName);

        // Build line item references from delivery positions
        $lineItemRefs = [];
        $positions = $delivery->getPositions();
        if ($positions !== null) {
            foreach ($positions as $position) {
                $lineItemRefs[] = [
                    'id' => 'li_' . $position->getOrderLineItemId(),
                    'quantity' => $position->getQuantity(),
                ];
            }
        }

        $occurredAt = $delivery->getUpdatedAt() ?? $delivery->getCreatedAt();
        $occurredAtStr = $occurredAt instanceof \DateTimeInterface
            ? $occurredAt->format('Y-m-d\TH:i:s\Z')
            : (new \DateTimeImmutable())->format('Y-m-d\TH:i:s\Z');

        $events[] = [
            'id' => 'evt_' . $stateMachine->getId(),
            'occurred_at' => $occurredAtStr,
            'type' => $eventType,
            'line_items' => $lineItemRefs,
            'description' => self::getEventDescription($eventType),
        ];

        // Add tracking info if available
        try {
            $trackingCodes = $delivery->getTrackingCodes();
            if (!empty($trackingCodes)) {
                $events[\count($events) - 1]['tracking_number'] = $trackingCodes[0];
            }
        } catch (\Error) {
            // trackingCodes property may not be initialized
        }

        return $events;
    }

    /**
     * Map Shopware delivery state technical name to UCP event type.
     */
    private static function mapDeliveryStateToEventType(string $technicalName): string
    {
        return match ($technicalName) {
            'open' => 'processing',
            'shipped' => 'shipped',
            'delivered' => 'delivered',
            'returned', 'returned_partially' => 'returned',
            'cancelled' => 'cancelled',
            default => 'processing',
        };
    }

    /**
     * Get a human-readable description for a UCP event type.
     */
    private static function getEventDescription(string $eventType): string
    {
        return match ($eventType) {
            'processing' => 'Order is being processed',
            'shipped' => 'Order has been shipped',
            'delivered' => 'Order has been delivered',
            'returned' => 'Order has been returned',
            'cancelled' => 'Order has been cancelled',
            default => 'Order status updated',
        };
    }

    /**
     * Map order-level totals from Shopware price object to UCP format.
     *
     * @return list<array<string, mixed>>
     */
    private static function mapOrderTotals(OrderEntity $order): array
    {
        $price = $order->getPrice();
        $totals = [];

        if ($price === null) {
            return $totals;
        }

        // Subtotal (net price)
        $netPrice = $price->getNetPrice();
        $totals[] = [
            'type' => 'subtotal',
            'amount' => (int) round($netPrice * 100),
        ];

        // Shipping costs
        try {
            $shippingCosts = $order->getShippingCosts();
            $shippingTotal = $shippingCosts->getTotalPrice();
            if ($shippingTotal > 0) {
                $totals[] = [
                    'type' => 'fulfillment',
                    'amount' => (int) round($shippingTotal * 100),
                ];
            }
        } catch (\Error) {
            // shippingCosts property may not be initialized
        }

        // Tax
        $taxTotal = 0.0;
        $calculatedTaxes = $price->getCalculatedTaxes();
        if ($calculatedTaxes !== null) {
            foreach ($calculatedTaxes as $tax) {
                $taxTotal += $tax->getTax();
            }
        }
        if ($taxTotal > 0) {
            $totals[] = [
                'type' => 'tax',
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
}
