<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use SwagUcp\Entity\UcpCheckoutSession;
use SwagUcp\Repository\UcpCheckoutSessionRepository;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\OrderReadService;

class OrderReadServiceTest extends TestCase
{
    private OrderReadService $service;
    private EntityRepository $orderRepository;
    private UcpCheckoutSessionRepository $sessionRepository;
    private DiscoveryService $discoveryService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderRepository = $this->createMock(EntityRepository::class);
        $this->sessionRepository = $this->createMock(UcpCheckoutSessionRepository::class);
        $this->discoveryService = $this->createMock(DiscoveryService::class);

        $this->service = new OrderReadService(
            $this->orderRepository,
            $this->sessionRepository,
            $this->discoveryService
        );
    }

    public function testGetOrderReturnsNullWhenNotFound(): void
    {
        $orderId = Uuid::randomHex();
        $context = $this->createSalesChannelContext();

        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('first')->willReturn(null);

        $this->orderRepository
            ->expects($this->once())
            ->method('search')
            ->willReturn($searchResult);

        $result = $this->service->getOrder($orderId, $context);

        $this->assertNull($result);
    }

    public function testGetOrderReturnsUcpFormattedData(): void
    {
        $orderId = Uuid::randomHex();
        $context = $this->createSalesChannelContext();

        $order = $this->createMinimalOrder($orderId);

        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('first')->willReturn($order);

        $this->orderRepository
            ->expects($this->once())
            ->method('search')
            ->willReturn($searchResult);

        $session = new UcpCheckoutSession(
            id: 'chk_test123',
            cartToken: 'cart_token',
            status: 'completed',
            capabilities: [],
            checkoutData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
            orderId: $orderId,
        );

        $this->sessionRepository
            ->expects($this->once())
            ->method('findByOrderId')
            ->with($orderId)
            ->willReturn($session);

        $result = $this->service->getOrder($orderId, $context);

        $this->assertNotNull($result);
        $this->assertEquals('order_' . $orderId, $result['id']);
        $this->assertEquals('chk_test123', $result['checkout_id']);
        $this->assertEquals('EUR', $result['currency']);
        $this->assertArrayHasKey('line_items', $result);
        $this->assertArrayHasKey('fulfillment', $result);
        $this->assertArrayHasKey('adjustments', $result);
        $this->assertArrayHasKey('totals', $result);
    }

    public function testGetOrderWithoutSession(): void
    {
        $orderId = Uuid::randomHex();
        $context = $this->createSalesChannelContext();

        $order = $this->createMinimalOrder($orderId);

        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('first')->willReturn($order);

        $this->orderRepository
            ->method('search')
            ->willReturn($searchResult);

        $this->sessionRepository
            ->method('findByOrderId')
            ->willReturn(null);

        $result = $this->service->getOrder($orderId, $context);

        $this->assertNotNull($result);
        $this->assertEquals('order_' . $orderId, $result['id']);
        $this->assertNull($result['checkout_id']);
    }

    public function testGetSessionByOrderId(): void
    {
        $orderId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $session = new UcpCheckoutSession(
            id: 'chk_session_xyz',
            cartToken: 'token',
            status: 'completed',
            capabilities: [],
            checkoutData: ['_agent_header' => 'UCP/2026-01-11 profile="https://agent.example.com"'],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
            orderId: $orderId,
        );

        $this->sessionRepository
            ->expects($this->once())
            ->method('findByOrderId')
            ->with($orderId, $context)
            ->willReturn($session);

        $result = $this->service->getSessionByOrderId($orderId, $context);

        $this->assertNotNull($result);
        $this->assertEquals('chk_session_xyz', $result->id);
        $this->assertEquals($orderId, $result->orderId);
    }

    public function testGetSessionByOrderIdReturnsNull(): void
    {
        $orderId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $this->sessionRepository
            ->expects($this->once())
            ->method('findByOrderId')
            ->with($orderId, $context)
            ->willReturn(null);

        $result = $this->service->getSessionByOrderId($orderId, $context);

        $this->assertNull($result);
    }

    // --- Helper Methods ---

    private function createSalesChannelContext(): SalesChannelContext
    {
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $context = Context::createDefaultContext();

        $salesChannelContext->method('getContext')->willReturn($context);

        $salesChannel = $this->createMock(SalesChannelEntity::class);
        $salesChannel->method('getDomains')->willReturn(null);
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);

        return $salesChannelContext;
    }

    private function createMinimalOrder(string $orderId): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setUniqueIdentifier($orderId);

        // Currency
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setUniqueIdentifier($currency->getId());
        $currency->setIsoCode('EUR');
        $order->setCurrency($currency);

        // Order state
        $orderState = new StateMachineStateEntity();
        $orderState->setId(Uuid::randomHex());
        $orderState->setUniqueIdentifier($orderState->getId());
        $orderState->setTechnicalName('open');
        $order->setStateMachineState($orderState);

        // Empty collections
        $order->setLineItems(new OrderLineItemCollection());
        $order->setDeliveries(new OrderDeliveryCollection());

        // Price
        $price = new CartPrice(
            0.0,
            0.0,
            0.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        );
        $order->setPrice($price);

        return $order;
    }
}
