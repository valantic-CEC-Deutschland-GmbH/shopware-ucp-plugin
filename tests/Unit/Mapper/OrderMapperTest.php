<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Mapper;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition\OrderDeliveryPositionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition\OrderDeliveryPositionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use SwagUcp\Entity\UcpCheckoutSession;
use SwagUcp\Mapper\OrderMapper;

class OrderMapperTest extends TestCase
{
    private const SHOP_URL = 'https://shop.ddev.site';

    public function testMapOrderBasic(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Test Product', 25.00, 2),
        ], 'open', $deliveryId, $stateId);

        $session = new UcpCheckoutSession(
            id: 'chk_abc123',
            cartToken: 'token_123',
            status: 'completed',
            capabilities: [],
            checkoutData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
            orderId: $orderId,
        );

        $result = OrderMapper::mapOrder($order, $session, self::SHOP_URL);

        $this->assertEquals('order_' . $orderId, $result['id']);
        $this->assertEquals('chk_abc123', $result['checkout_id']);
        $this->assertEquals('EUR', $result['currency']);
        $this->assertStringContainsString('/account/order/edit/' . $orderId, $result['permalink_url']);
        $this->assertCount(1, $result['line_items']);
        $this->assertIsArray($result['fulfillment']);
        $this->assertIsArray($result['adjustments']);
        $this->assertEmpty($result['adjustments']);
        $this->assertIsArray($result['totals']);
    }

    public function testMapOrderWithoutSession(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Test Product', 10.00, 1),
        ], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $this->assertEquals('order_' . $orderId, $result['id']);
        $this->assertNull($result['checkout_id']);
    }

    public function testLineItemPriceInCents(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Expensive Item', 99.99, 3),
        ], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $lineItem = $result['line_items'][0];
        $this->assertEquals(9999, $lineItem['item']['price']); // 99.99 in cents
        $this->assertEquals(29997, $lineItem['totals'][0]['amount']); // 299.97 in cents
    }

    public function testLineItemStatusProcessing(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        // Delivery in "open" state -> no fulfilled quantity
        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 2),
        ], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $lineItem = $result['line_items'][0];
        $this->assertEquals('processing', $lineItem['status']);
        $this->assertEquals(2, $lineItem['quantity']['total']);
        $this->assertEquals(0, $lineItem['quantity']['fulfilled']);
    }

    public function testLineItemStatusFulfilled(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        // Delivery in "delivered" state -> all fulfilled
        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 2),
        ], 'delivered', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $lineItem = $result['line_items'][0];
        $this->assertEquals('fulfilled', $lineItem['status']);
        $this->assertEquals(2, $lineItem['quantity']['total']);
        $this->assertEquals(2, $lineItem['quantity']['fulfilled']);
    }

    public function testLineItemStatusRemovedWhenCancelled(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 2),
        ], 'open', $deliveryId, $stateId, 'cancelled');

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $lineItem = $result['line_items'][0];
        $this->assertEquals('removed', $lineItem['status']);
    }

    public function testNonProductLineItemsExcluded(): void
    {
        $orderId = Uuid::randomHex();
        $productLineItemId = Uuid::randomHex();
        $promotionLineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $productLineItem = $this->createProductLineItem($productLineItemId, $productId, 'Product', 10.00, 1);
        $promotionLineItem = $this->createLineItem($promotionLineItemId, null, 'Discount', -5.00, 1, 'promotion');

        $order = $this->createOrder($orderId, [$productLineItem, $promotionLineItem], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        // Only product line items should be included
        $this->assertCount(1, $result['line_items']);
        $this->assertEquals('li_' . $productLineItemId, $result['line_items'][0]['id']);
    }

    public function testFulfillmentExpectations(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 2),
        ], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $expectations = $result['fulfillment']['expectations'];
        $this->assertCount(1, $expectations);

        $expectation = $expectations[0];
        $this->assertEquals('exp_' . $deliveryId, $expectation['id']);
        $this->assertEquals('shipping', $expectation['method_type']);
        $this->assertIsArray($expectation['destination']);
        $this->assertEquals('123 Main St', $expectation['destination']['street_address']);
        $this->assertEquals('Berlin', $expectation['destination']['address_locality']);
        $this->assertEquals('10115', $expectation['destination']['postal_code']);
        $this->assertEquals('DE', $expectation['destination']['address_country']);
    }

    public function testFulfillmentEvents(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 2),
        ], 'shipped', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $events = $result['fulfillment']['events'];
        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertEquals('evt_' . $stateId, $event['id']);
        $this->assertEquals('shipped', $event['type']);
        $this->assertEquals('Order has been shipped', $event['description']);
        $this->assertArrayHasKey('occurred_at', $event);
        $this->assertCount(1, $event['line_items']);
    }

    public function testOrderTotals(): void
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $deliveryId = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $order = $this->createOrder($orderId, [
            $this->createProductLineItem($lineItemId, $productId, 'Product', 50.00, 1),
        ], 'open', $deliveryId, $stateId);

        $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

        $totals = $result['totals'];
        $types = array_column($totals, 'type');

        $this->assertContains('subtotal', $types);
        $this->assertContains('total', $types);
        $this->assertContains('tax', $types);
        $this->assertContains('fulfillment', $types);

        // Find specific totals
        $subtotal = $this->findTotalByType($totals, 'subtotal');
        $total = $this->findTotalByType($totals, 'total');
        $tax = $this->findTotalByType($totals, 'tax');
        $fulfillment = $this->findTotalByType($totals, 'fulfillment');

        // Net: 42.02 -> 4202 cents (50.00 - 7.98 tax)
        $this->assertEquals(4202, $subtotal['amount']);
        // Total: 50.00 -> 5000 cents
        $this->assertEquals(5000, $total['amount']);
        // Tax: 7.98 -> 798 cents
        $this->assertEquals(798, $tax['amount']);
        // Shipping: 3.99 -> 399 cents
        $this->assertEquals(399, $fulfillment['amount']);
    }

    public function testDeliveryStateMapping(): void
    {
        $stateMap = [
            'open' => 'processing',
            'shipped' => 'shipped',
            'delivered' => 'delivered',
            'returned' => 'returned',
            'cancelled' => 'cancelled',
        ];

        foreach ($stateMap as $shopwareState => $expectedUcpType) {
            $orderId = Uuid::randomHex();
            $lineItemId = Uuid::randomHex();
            $productId = Uuid::randomHex();
            $deliveryId = Uuid::randomHex();
            $stateId = Uuid::randomHex();

            $order = $this->createOrder($orderId, [
                $this->createProductLineItem($lineItemId, $productId, 'Product', 10.00, 1),
            ], $shopwareState, $deliveryId, $stateId);

            $result = OrderMapper::mapOrder($order, null, self::SHOP_URL);

            $events = $result['fulfillment']['events'];
            $this->assertCount(1, $events, "Expected 1 event for state: {$shopwareState}");
            $this->assertEquals($expectedUcpType, $events[0]['type'], "Event type mismatch for Shopware state: {$shopwareState}");
        }
    }

    // --- Helper Methods ---

    /**
     * @param list<array<string, string>> $totals
     * @return array<string, mixed>|null
     */
    private function findTotalByType(array $totals, string $type): ?array
    {
        foreach ($totals as $total) {
            if ($total['type'] === $type) {
                return $total;
            }
        }

        return null;
    }

    private function createProductLineItem(string $id, string $productId, string $label, float $unitPrice, int $quantity): OrderLineItemEntity
    {
        return $this->createLineItem($id, $productId, $label, $unitPrice, $quantity, 'product');
    }

    private function createLineItem(string $id, ?string $productId, string $label, float $unitPrice, int $quantity, string $type): OrderLineItemEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId($id);
        $lineItem->setUniqueIdentifier($id);
        $lineItem->setReferencedId($productId);
        $lineItem->setLabel($label);
        $lineItem->setUnitPrice($unitPrice);
        $lineItem->setTotalPrice($unitPrice * $quantity);
        $lineItem->setQuantity($quantity);
        $lineItem->setType($type);

        if ($productId !== null) {
            $lineItem->setProductId($productId);
        }

        return $lineItem;
    }

    /**
     * @param list<OrderLineItemEntity> $lineItems
     */
    private function createOrder(
        string $orderId,
        array $lineItems,
        string $deliveryState,
        string $deliveryId,
        string $stateId,
        string $orderState = 'open',
    ): OrderEntity {
        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setUniqueIdentifier($orderId);

        // Currency
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setUniqueIdentifier($currency->getId());
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);

        // Order state machine state
        $orderStateMachine = new StateMachineStateEntity();
        $orderStateMachine->setId(Uuid::randomHex());
        $orderStateMachine->setUniqueIdentifier($orderStateMachine->getId());
        $orderStateMachine->setTechnicalName($orderState);
        $order->setStateMachineState($orderStateMachine);

        // Line items
        $lineItemCollection = new OrderLineItemCollection($lineItems);
        $order->setLineItems($lineItemCollection);

        // Delivery positions (reference the first product line item)
        $positions = [];
        foreach ($lineItems as $li) {
            if ($li->getType() === 'product') {
                $position = new OrderDeliveryPositionEntity();
                $position->setId(Uuid::randomHex());
                $position->setUniqueIdentifier($position->getId());
                $position->setOrderLineItemId($li->getId());
                $position->setQuantity($li->getQuantity());
                $positions[] = $position;
            }
        }

        // Delivery state
        $deliveryStateMachine = new StateMachineStateEntity();
        $deliveryStateMachine->setId($stateId);
        $deliveryStateMachine->setUniqueIdentifier($stateId);
        $deliveryStateMachine->setTechnicalName($deliveryState);

        // Shipping address
        $shippingAddress = $this->createShippingAddress();

        // Delivery
        $delivery = new OrderDeliveryEntity();
        $delivery->setId($deliveryId);
        $delivery->setUniqueIdentifier($deliveryId);
        $delivery->setStateMachineState($deliveryStateMachine);
        $delivery->setPositions(new OrderDeliveryPositionCollection($positions));
        $delivery->setShippingOrderAddress($shippingAddress);
        $delivery->setTrackingCodes([]);
        $delivery->setCreatedAt(new \DateTimeImmutable('2026-01-08T10:30:00Z'));

        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

        // Price (CartPrice)
        $taxCollection = new CalculatedTaxCollection([
            new CalculatedTax(7.98, 19, 50.0),
        ]);

        $price = new CartPrice(
            42.02,   // netPrice
            50.0,    // totalPrice
            42.02,   // positionPrice
            $taxCollection,
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        );
        $order->setPrice($price);

        // Shipping costs
        $shippingCosts = new CalculatedPrice(
            3.99,
            3.99,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        );
        $order->setShippingCosts($shippingCosts);

        return $order;
    }

    private function createShippingAddress(): \Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity
    {
        $address = new \Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity();
        $address->setId(Uuid::randomHex());
        $address->setUniqueIdentifier($address->getId());
        $address->setStreet('123 Main St');
        $address->setCity('Berlin');
        $address->setZipcode('10115');

        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setUniqueIdentifier($country->getId());
        $country->setIso('DE');
        $address->setCountry($country);

        return $address;
    }
}
