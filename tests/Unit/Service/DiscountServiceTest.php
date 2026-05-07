<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Service\DiscountService;

class DiscountServiceTest extends TestCase
{
    private DiscountService $service;
    private CartService $cartService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartService = $this->createMock(CartService::class);
        $this->service = new DiscountService($this->cartService);
    }

    public function testApplyDiscountCodesWithValidCode(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        $cart = $this->createCartWithAppliedPromotion('WELCOME10', 'Welcome Discount 10%', -10.00);

        // CartService::add is called to add the promotion placeholder
        $this->cartService
            ->expects($this->once())
            ->method('add')
            ->willReturn($cart);

        // CartService::recalculate returns the cart with the applied promotion
        $this->cartService
            ->expects($this->once())
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes(['WELCOME10'], $cart, $context);

        $this->assertArrayHasKey('codes', $result);
        $this->assertArrayHasKey('applied', $result);
        $this->assertArrayHasKey('messages', $result);

        $this->assertEquals(['WELCOME10'], $result['codes']);
        $this->assertCount(1, $result['applied']);
        $this->assertEmpty($result['messages']);

        $applied = $result['applied'][0];
        $this->assertEquals('WELCOME10', $applied['code']);
        $this->assertEquals('Welcome Discount 10%', $applied['title']);
        $this->assertEquals(1000, $applied['amount']);
    }

    public function testApplyDiscountCodesWithRejectedCode(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        // Cart with no applied promotions (code was rejected)
        $cart = $this->createEmptyCart();

        $this->cartService
            ->method('add')
            ->willReturn($cart);

        $this->cartService
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes(['INVALID_CODE'], $cart, $context);

        $this->assertEquals(['INVALID_CODE'], $result['codes']);
        $this->assertEmpty($result['applied']);
        $this->assertCount(1, $result['messages']);

        $message = $result['messages'][0];
        $this->assertEquals('warning', $message['type']);
        $this->assertEquals('discount_code_invalid', $message['code']);
        $this->assertEquals('$.discounts.codes[0]', $message['path']);
        $this->assertStringContainsString('INVALID_CODE', $message['content']);
    }

    public function testApplyMultipleCodesPartiallyApplied(): void
    {
        $context = $this->createMock(SalesChannelContext::class);

        // Cart with only the first code applied
        $cart = $this->createCartWithAppliedPromotion('SUMMER20', 'Summer Sale 20% Off', -8.00);

        $this->cartService
            ->method('add')
            ->willReturn($cart);

        $this->cartService
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes(['SUMMER20', 'EXPIRED50'], $cart, $context);

        $this->assertEquals(['SUMMER20', 'EXPIRED50'], $result['codes']);
        $this->assertCount(1, $result['applied']);
        $this->assertCount(1, $result['messages']);

        // The applied code
        $this->assertEquals('SUMMER20', $result['applied'][0]['code']);
        $this->assertEquals(800, $result['applied'][0]['amount']);

        // The rejected code
        $this->assertEquals('$.discounts.codes[1]', $result['messages'][0]['path']);
    }

    public function testApplyEmptyCodesArrayClearsPromotions(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        $cart = $this->createEmptyCart();

        $this->cartService
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes([], $cart, $context);

        $this->assertEquals([], $result['codes']);
        $this->assertEmpty($result['applied']);
        $this->assertEmpty($result['messages']);
    }

    public function testCalculateItemsDiscount(): void
    {
        $promotionLineItem = new LineItem('promo_1', PromotionProcessor::LINE_ITEM_TYPE, 'CODE1', 1);
        $promotionLineItem->setPrice(
            new CalculatedPrice(-15.00, -15.00, new CalculatedTaxCollection(), new TaxRuleCollection())
        );

        $lineItems = new LineItemCollection([$promotionLineItem]);
        $cart = new Cart('test-token');
        $cart->setLineItems($lineItems);

        $totalDiscount = $this->service->calculateItemsDiscount($cart);

        $this->assertEquals(1500, $totalDiscount);
    }

    public function testCalculateItemsDiscountWithNoPromotions(): void
    {
        $productLineItem = new LineItem('prod_1', LineItem::PRODUCT_LINE_ITEM_TYPE, 'prod_1', 1);
        $productLineItem->setPrice(
            new CalculatedPrice(25.00, 25.00, new CalculatedTaxCollection(), new TaxRuleCollection())
        );

        $lineItems = new LineItemCollection([$productLineItem]);
        $cart = new Cart('test-token');
        $cart->setLineItems($lineItems);

        $totalDiscount = $this->service->calculateItemsDiscount($cart);

        $this->assertEquals(0, $totalDiscount);
    }

    public function testAllocationMethodPercentageReturnsEach(): void
    {
        $context = $this->createMock(SalesChannelContext::class);

        // Build a promotion line item with percentage type
        $promotionLineItem = new LineItem('PERCENT10', PromotionProcessor::LINE_ITEM_TYPE, 'PERCENT10', 1);
        $promotionLineItem->setPrice(
            new CalculatedPrice(-5.00, -5.00, new CalculatedTaxCollection(), new TaxRuleCollection())
        );
        $promotionLineItem->setPayloadValue('code', 'PERCENT10');
        $promotionLineItem->setPayloadValue('discountType', 'percentage');
        $promotionLineItem->setLabel('10% Off');

        $lineItems = new LineItemCollection([$promotionLineItem]);
        $cart = new Cart('test-token');
        $cart->setLineItems($lineItems);
        $cart->setErrors(new ErrorCollection());

        $this->cartService
            ->method('add')
            ->willReturn($cart);

        $this->cartService
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes(['PERCENT10'], $cart, $context);

        $this->assertCount(1, $result['applied']);
        $this->assertEquals('each', $result['applied'][0]['method']);
    }

    public function testAllocationMethodAbsoluteReturnsAcross(): void
    {
        $context = $this->createMock(SalesChannelContext::class);

        $promotionLineItem = new LineItem('FLAT5', PromotionProcessor::LINE_ITEM_TYPE, 'FLAT5', 1);
        $promotionLineItem->setPrice(
            new CalculatedPrice(-5.00, -5.00, new CalculatedTaxCollection(), new TaxRuleCollection())
        );
        $promotionLineItem->setPayloadValue('code', 'FLAT5');
        $promotionLineItem->setPayloadValue('discountType', 'absolute');
        $promotionLineItem->setLabel('$5 Off');

        $lineItems = new LineItemCollection([$promotionLineItem]);
        $cart = new Cart('test-token');
        $cart->setLineItems($lineItems);
        $cart->setErrors(new ErrorCollection());

        $this->cartService
            ->method('add')
            ->willReturn($cart);

        $this->cartService
            ->method('recalculate')
            ->willReturn($cart);

        $result = $this->service->applyDiscountCodes(['FLAT5'], $cart, $context);

        $this->assertCount(1, $result['applied']);
        $this->assertEquals('across', $result['applied'][0]['method']);
    }

    /**
     * Helper: create a cart with one applied promotion line item.
     */
    private function createCartWithAppliedPromotion(string $code, string $label, float $discountPrice): Cart
    {
        $promotionLineItem = new LineItem($code, PromotionProcessor::LINE_ITEM_TYPE, $code, 1);
        $promotionLineItem->setPrice(
            new CalculatedPrice($discountPrice, $discountPrice, new CalculatedTaxCollection(), new TaxRuleCollection())
        );
        $promotionLineItem->setPayloadValue('code', $code);
        $promotionLineItem->setPayloadValue('discountType', 'percentage');
        $promotionLineItem->setLabel($label);
        $promotionLineItem->setRemovable(true);

        $lineItems = new LineItemCollection([$promotionLineItem]);
        $cart = new Cart('test-token');
        $cart->setLineItems($lineItems);
        $cart->setErrors(new ErrorCollection());

        return $cart;
    }

    /**
     * Helper: create an empty cart (no line items).
     */
    private function createEmptyCart(): Cart
    {
        $cart = new Cart('test-token');
        $cart->setLineItems(new LineItemCollection());
        $cart->setErrors(new ErrorCollection());

        return $cart;
    }
}
