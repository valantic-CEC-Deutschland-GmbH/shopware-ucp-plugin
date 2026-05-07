<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use SwagUcp\Entity\UcpCart;
use SwagUcp\Repository\UcpCartRepository;
use SwagUcp\Service\CartManagementService;
use SwagUcp\Service\DiscoveryService;

class CartManagementServiceTest extends TestCase
{
    private CartService&MockObject $cartService;
    private UcpCartRepository&MockObject $cartRepository;
    private DiscoveryService&MockObject $discoveryService;
    private CartManagementService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartService = $this->createMock(CartService::class);
        $this->cartRepository = $this->createMock(UcpCartRepository::class);
        $this->discoveryService = $this->createMock(DiscoveryService::class);

        $this->service = new CartManagementService(
            $this->cartService,
            $this->cartRepository,
            $this->discoveryService,
        );
    }

    public function testCreateCartReturnsCartResponse(): void
    {
        $productId = Uuid::randomHex();
        $context = $this->createSalesChannelContext('test-token');

        $cart = $this->createShopwareCart('test-token', [
            $this->createShopwareLineItem($productId, 'Red T-Shirt', 25.00, 2),
        ], 50.00, 42.02, 7.98);

        $this->cartService->expects($this->atLeastOnce())
            ->method('getCart')
            ->willReturn($cart);

        $this->cartService->expects($this->once())
            ->method('add');

        $this->cartRepository->expects($this->once())
            ->method('save')
            ->with($this->callback(function (UcpCart $ucpCart) {
                return str_starts_with($ucpCart->id, 'cart_')
                    && $ucpCart->cartToken === 'test-token';
            }));

        $data = [
            'line_items' => [
                ['item' => ['id' => $productId], 'quantity' => 2],
            ],
        ];

        $result = $this->service->createCart($data, $context);

        $this->assertArrayHasKey('id', $result);
        $this->assertStringStartsWith('cart_', $result['id']);
        $this->assertArrayHasKey('line_items', $result);
        $this->assertArrayHasKey('currency', $result);
        $this->assertEquals('EUR', $result['currency']);
        $this->assertArrayHasKey('totals', $result);
        $this->assertArrayHasKey('continue_url', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertArrayHasKey('messages', $result);
    }

    public function testGetCartReturnsNullWhenNotFound(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->with('cart_nonexistent')
            ->willReturn(null);

        $result = $this->service->getCart('cart_nonexistent', $context);

        $this->assertNull($result);
    }

    public function testGetCartReturnsNullWhenExpired(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $expiredCart = new UcpCart(
            id: 'cart_expired12345678',
            cartToken: 'test-token',
            cartData: [],
            expiresAt: new \DateTimeImmutable('-1 hour'),
            createdAt: new \DateTimeImmutable('-2 hours'),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($expiredCart);

        $this->cartRepository->expects($this->once())
            ->method('delete')
            ->with('cart_expired12345678');

        $result = $this->service->getCart('cart_expired12345678', $context);

        $this->assertNull($result);
    }

    public function testGetCartReturnsCartWhenValid(): void
    {
        $productId = Uuid::randomHex();
        $context = $this->createSalesChannelContext('test-token');

        $ucpCart = new UcpCart(
            id: 'cart_valid123456789',
            cartToken: 'test-token',
            cartData: ['line_items' => [['item' => ['id' => $productId], 'quantity' => 1]]],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($ucpCart);

        $cart = $this->createShopwareCart('test-token', [
            $this->createShopwareLineItem($productId, 'Product', 10.00, 1),
        ], 10.00, 8.40, 1.60);

        $this->cartService->expects($this->once())
            ->method('getCart')
            ->willReturn($cart);

        $result = $this->service->getCart('cart_valid123456789', $context);

        $this->assertNotNull($result);
        $this->assertEquals('cart_valid123456789', $result['id']);
        $this->assertCount(1, $result['line_items']);
    }

    public function testUpdateCartReturnsNullWhenNotFound(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn(null);

        $result = $this->service->updateCart('cart_nonexistent', [], $context);

        $this->assertNull($result);
    }

    public function testUpdateCartReplacesLineItems(): void
    {
        $productId1 = Uuid::randomHex();
        $productId2 = Uuid::randomHex();
        $context = $this->createSalesChannelContext('test-token');

        $existingCart = new UcpCart(
            id: 'cart_update12345678',
            cartToken: 'test-token',
            cartData: ['line_items' => [['item' => ['id' => $productId1], 'quantity' => 1]]],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($existingCart);

        $shopwareCart = $this->createShopwareCart('test-token', [
            $this->createShopwareLineItem($productId1, 'Old Product', 10.00, 1),
        ], 10.00, 8.40, 1.60);

        $updatedShopwareCart = $this->createShopwareCart('test-token', [
            $this->createShopwareLineItem($productId2, 'New Product', 75.00, 1),
        ], 75.00, 63.03, 11.97);

        $callCount = 0;
        $this->cartService->method('getCart')
            ->willReturnCallback(function () use (&$callCount, $shopwareCart, $updatedShopwareCart) {
                return ++$callCount <= 1 ? $shopwareCart : $updatedShopwareCart;
            });

        $this->cartService->expects($this->once())
            ->method('remove');

        $this->cartService->expects($this->once())
            ->method('add');

        $this->cartRepository->expects($this->once())
            ->method('save')
            ->with($this->callback(function (UcpCart $cart) {
                return $cart->id === 'cart_update12345678';
            }));

        $newData = [
            'line_items' => [
                ['item' => ['id' => $productId2], 'quantity' => 1],
            ],
        ];

        $result = $this->service->updateCart('cart_update12345678', $newData, $context);

        $this->assertNotNull($result);
        $this->assertEquals('cart_update12345678', $result['id']);
    }

    public function testCancelCartReturnsNullWhenNotFound(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn(null);

        $result = $this->service->cancelCart('cart_nonexistent', $context);

        $this->assertNull($result);
    }

    public function testCancelCartReturnsFinalStateAndDeletes(): void
    {
        $productId = Uuid::randomHex();
        $context = $this->createSalesChannelContext('test-token');

        $ucpCart = new UcpCart(
            id: 'cart_cancel12345678',
            cartToken: 'test-token',
            cartData: ['line_items' => [['item' => ['id' => $productId], 'quantity' => 1]]],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($ucpCart);

        $cart = $this->createShopwareCart('test-token', [
            $this->createShopwareLineItem($productId, 'Product', 25.00, 1),
        ], 25.00, 21.01, 3.99);

        $this->cartService->expects($this->once())
            ->method('getCart')
            ->willReturn($cart);

        $this->cartRepository->expects($this->once())
            ->method('delete')
            ->with('cart_cancel12345678');

        $result = $this->service->cancelCart('cart_cancel12345678', $context);

        $this->assertNotNull($result);
        $this->assertEquals('cart_cancel12345678', $result['id']);
        $this->assertCount(1, $result['line_items']);
    }

    public function testLoadUcpCartReturnsNullWhenNotFound(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn(null);

        $result = $this->service->loadUcpCart('cart_nonexistent', $context);

        $this->assertNull($result);
    }

    public function testLoadUcpCartReturnsNullWhenExpired(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $expiredCart = new UcpCart(
            id: 'cart_expired12345678',
            cartToken: 'test-token',
            cartData: [],
            expiresAt: new \DateTimeImmutable('-1 hour'),
            createdAt: new \DateTimeImmutable('-2 hours'),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($expiredCart);

        $result = $this->service->loadUcpCart('cart_expired12345678', $context);

        $this->assertNull($result);
    }

    public function testLoadUcpCartReturnsCartWhenValid(): void
    {
        $context = $this->createSalesChannelContext('test-token');

        $validCart = new UcpCart(
            id: 'cart_valid123456789',
            cartToken: 'test-token',
            cartData: ['line_items' => []],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->cartRepository->expects($this->once())
            ->method('findById')
            ->willReturn($validCart);

        $result = $this->service->loadUcpCart('cart_valid123456789', $context);

        $this->assertNotNull($result);
        $this->assertEquals('cart_valid123456789', $result->id);
    }

    // --- Helper Methods ---

    private function createSalesChannelContext(string $token): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setUniqueIdentifier($currency->getId());
        $currency->setIsoCode('EUR');

        $domain = new SalesChannelDomainEntity();
        $domain->setId(Uuid::randomHex());
        $domain->setUniqueIdentifier($domain->getId());
        $domain->setUrl('https://shop.ddev.site');

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setUniqueIdentifier($salesChannel->getId());
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));

        $frameworkContext = $this->createMock(Context::class);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')->willReturn($token);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn($salesChannel->getId());
        $context->method('getContext')->willReturn($frameworkContext);

        return $context;
    }

    private function createShopwareLineItem(string $productId, string $label, float $unitPrice, int $quantity): LineItem
    {
        $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, $quantity);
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
    private function createShopwareCart(string $token, array $lineItems, float $totalPrice, float $netPrice, float $taxAmount): Cart
    {
        $cart = new Cart($token);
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
}
