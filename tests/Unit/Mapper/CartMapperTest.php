<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Mapper;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use SwagUcp\Entity\UcpCart;
use SwagUcp\Mapper\CartMapper;

class CartMapperTest extends TestCase
{
    private const SHOP_URL = 'https://shop.ddev.site';

    public function testMapCartBasic(): void
    {
        $productId = Uuid::randomHex();
        $cart = $this->createCart([
            $this->createProductLineItem($productId, 'Test Product', 25.00, 2),
        ], 50.00, 42.02, 7.98);

        $ucpCart = new UcpCart(
            id: 'cart_abc123def456',
            cartToken: 'token_123',
            cartData: ['line_items' => [['item' => ['id' => $productId], 'quantity' => 2]]],
            expiresAt: new \DateTimeImmutable('2026-01-11T18:30:00Z'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        $this->assertEquals('cart_abc123def456', $result['id']);
        $this->assertEquals('EUR', $result['currency']);
        $this->assertEquals(self::SHOP_URL, $result['continue_url']);
        $this->assertEquals('2026-01-11T18:30:00+00:00', $result['expires_at']);
        $this->assertIsArray($result['messages']);
        $this->assertEmpty($result['messages']);
        $this->assertCount(1, $result['line_items']);
        $this->assertIsArray($result['totals']);
    }

    public function testMapCartLineItemPricesInCents(): void
    {
        $productId = Uuid::randomHex();
        $cart = $this->createCart([
            $this->createProductLineItem($productId, 'Expensive Item', 99.99, 3),
        ], 299.97, 252.08, 47.89);

        $ucpCart = new UcpCart(
            id: 'cart_pricetest1234',
            cartToken: 'token_456',
            cartData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        $lineItem = $result['line_items'][0];
        $this->assertEquals(9999, $lineItem['item']['price']); // 99.99 in cents
        $this->assertEquals(29997, $lineItem['totals'][0]['amount']); // subtotal: 299.97 in cents
        $this->assertEquals(29997, $lineItem['totals'][1]['amount']); // total: 299.97 in cents
    }

    public function testMapCartTotals(): void
    {
        $productId = Uuid::randomHex();
        $cart = $this->createCart([
            $this->createProductLineItem($productId, 'Product', 50.00, 1),
        ], 50.00, 42.02, 7.98);

        $ucpCart = new UcpCart(
            id: 'cart_totaltest1234',
            cartToken: 'token_789',
            cartData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        $totals = $result['totals'];
        $types = array_column($totals, 'type');

        $this->assertContains('subtotal', $types);
        $this->assertContains('estimated_tax', $types);
        $this->assertContains('total', $types);

        // Find specific totals
        $subtotal = $this->findTotalByType($totals, 'subtotal');
        $estimatedTax = $this->findTotalByType($totals, 'estimated_tax');
        $total = $this->findTotalByType($totals, 'total');

        $this->assertEquals(4202, $subtotal['amount']); // 42.02 in cents
        $this->assertEquals(798, $estimatedTax['amount']); // 7.98 in cents
        $this->assertEquals(5000, $total['amount']); // 50.00 in cents
    }

    public function testMapCartWithMultipleLineItems(): void
    {
        $productId1 = Uuid::randomHex();
        $productId2 = Uuid::randomHex();

        $cart = $this->createCart([
            $this->createProductLineItem($productId1, 'Red T-Shirt', 25.00, 2),
            $this->createProductLineItem($productId2, 'Blue Jeans', 75.00, 1),
        ], 125.00, 105.04, 19.96);

        $ucpCart = new UcpCart(
            id: 'cart_multitest1234',
            cartToken: 'token_multi',
            cartData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        $this->assertCount(2, $result['line_items']);
        $this->assertEquals($productId1, $result['line_items'][0]['item']['id']);
        $this->assertEquals('Red T-Shirt', $result['line_items'][0]['item']['title']);
        $this->assertEquals(2, $result['line_items'][0]['quantity']);
        $this->assertEquals($productId2, $result['line_items'][1]['item']['id']);
        $this->assertEquals('Blue Jeans', $result['line_items'][1]['item']['title']);
        $this->assertEquals(1, $result['line_items'][1]['quantity']);
    }

    public function testMapCartExcludesNonProductLineItems(): void
    {
        $productId = Uuid::randomHex();

        $productLineItem = $this->createProductLineItem($productId, 'Product', 50.00, 1);
        $promotionLineItem = $this->createLineItem(Uuid::randomHex(), null, 'Discount', -5.00, 1, 'promotion');

        $cart = $this->createCart([$productLineItem, $promotionLineItem], 45.00, 37.82, 7.18);

        $ucpCart = new UcpCart(
            id: 'cart_filtertest1234',
            cartToken: 'token_filter',
            cartData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        // Only product line items should be included
        $this->assertCount(1, $result['line_items']);
        $this->assertEquals('li_' . $productId, $result['line_items'][0]['id']);
    }

    public function testMapCartEmptyCart(): void
    {
        $cart = $this->createCart([], 0.00, 0.00, 0.00);

        $ucpCart = new UcpCart(
            id: 'cart_emptytest1234',
            cartToken: 'token_empty',
            cartData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $context = $this->createSalesChannelContext();

        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        $this->assertEmpty($result['line_items']);
        $this->assertCount(2, $result['totals']); // subtotal + total (no tax when 0)

        $subtotal = $this->findTotalByType($result['totals'], 'subtotal');
        $total = $this->findTotalByType($result['totals'], 'total');

        $this->assertEquals(0, $subtotal['amount']);
        $this->assertEquals(0, $total['amount']);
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

    private function createProductLineItem(string $productId, string $label, float $unitPrice, int $quantity): LineItem
    {
        return $this->createLineItem($productId, $productId, $label, $unitPrice, $quantity, LineItem::PRODUCT_LINE_ITEM_TYPE);
    }

    private function createLineItem(string $id, ?string $referencedId, string $label, float $unitPrice, int $quantity, string $type): LineItem
    {
        $lineItem = new LineItem($id, $type, $referencedId, $quantity);
        $lineItem->setLabel($label);
        $lineItem->setStackable(true);
        $lineItem->setRemovable(true);

        $price = new CalculatedPrice(
            $unitPrice,
            $unitPrice * $quantity,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            $quantity
        );
        $lineItem->setPrice($price);

        return $lineItem;
    }

    /**
     * @param list<LineItem> $lineItems
     */
    private function createCart(array $lineItems, float $totalPrice, float $netPrice, float $taxAmount): Cart
    {
        $cart = new Cart('test-token');
        $cart->setLineItems(new LineItemCollection($lineItems));

        $taxCollection = new CalculatedTaxCollection();
        if ($taxAmount > 0) {
            $taxCollection->add(new CalculatedTax($taxAmount, 19, $totalPrice));
        }

        $price = new CartPrice(
            $netPrice,
            $totalPrice,
            $netPrice,
            $taxCollection,
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        );
        $cart->setPrice($price);

        return $cart;
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setUniqueIdentifier($currency->getId());
        $currency->setIsoCode('EUR');

        $domain = new SalesChannelDomainEntity();
        $domain->setId(Uuid::randomHex());
        $domain->setUniqueIdentifier($domain->getId());
        $domain->setUrl(self::SHOP_URL);

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setUniqueIdentifier($salesChannel->getId());
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn($salesChannel->getId());

        return $context;
    }
}
