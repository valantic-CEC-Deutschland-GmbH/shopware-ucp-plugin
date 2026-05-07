<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CalculatedCheapestPrice;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use SwagUcp\Service\CatalogSearchService;

/**
 * Unit tests for CatalogSearchService — verifies search logic, pagination, and mapping.
 */
class CatalogSearchServiceTest extends TestCase
{
    private CatalogSearchService $service;
    private AbstractProductSearchRoute&MockObject $searchRoute;
    private AbstractProductListingRoute&MockObject $listingRoute;
    private SalesChannelContext&MockObject $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->searchRoute = $this->createMock(AbstractProductSearchRoute::class);
        $this->listingRoute = $this->createMock(AbstractProductListingRoute::class);

        $this->service = new CatalogSearchService(
            $this->searchRoute,
            $this->listingRoute
        );

        $this->context = $this->createSalesChannelContext();
    }

    public function testSearchWithQuery(): void
    {
        $product = $this->createTestProduct('Coffee Beans', 'CB-001', 12.99);
        $listingResult = $this->createListingResult([$product], 1);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute
            ->expects($this->once())
            ->method('load')
            ->willReturn($response);

        $this->listingRoute->expects($this->never())->method('load');

        $result = $this->service->search(['query' => 'coffee'], $this->context);

        $this->assertArrayHasKey('products', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertCount(1, $result['products']);
        $this->assertEquals('Coffee Beans', $result['products'][0]['title']);
        $this->assertEquals('CB-001', $result['products'][0]['handle']);
    }

    public function testSearchWithoutQueryUsesListingRoute(): void
    {
        $product = $this->createTestProduct('All Products', 'AP-001', 9.99);
        $listingResult = $this->createListingResult([$product], 1);

        $response = $this->createMock(ProductListingRouteResponse::class);
        $response->method('getResult')->willReturn($listingResult);

        $this->searchRoute->expects($this->never())->method('load');

        $this->listingRoute
            ->expects($this->once())
            ->method('load')
            ->willReturn($response);

        $result = $this->service->search(['filters' => ['categories' => ['Coffee']]], $this->context);

        $this->assertCount(1, $result['products']);
    }

    public function testPaginationDefaults(): void
    {
        $products = [];
        for ($i = 0; $i < 3; $i++) {
            $products[] = $this->createTestProduct("Product {$i}", "P-{$i}", 10.00 + $i);
        }
        $listingResult = $this->createListingResult($products, 50);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')->willReturn($response);

        $result = $this->service->search(['query' => 'test'], $this->context);

        // Pagination
        $this->assertTrue($result['pagination']['has_next_page']);
        $this->assertEquals(50, $result['pagination']['total_count']);
        $this->assertArrayHasKey('cursor', $result['pagination']);

        // Verify cursor decodes correctly
        $cursor = $result['pagination']['cursor'];
        $decoded = json_decode(base64_decode($cursor, true), true);
        $this->assertEquals(20, $decoded['offset']); // Default limit is 20
    }

    public function testPaginationWithCustomLimit(): void
    {
        $listingResult = $this->createListingResult([], 10);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')
            ->willReturnCallback(function ($request, $context, $criteria) use ($response) {
                $this->assertEquals(5, $criteria->getLimit());
                return $response;
            });

        $result = $this->service->search([
            'query' => 'test',
            'pagination' => ['limit' => 5],
        ], $this->context);

        $this->assertTrue($result['pagination']['has_next_page']);
    }

    public function testPaginationLimitClamped(): void
    {
        $listingResult = $this->createListingResult([], 0);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')
            ->willReturnCallback(function ($request, $context, $criteria) use ($response) {
                $this->assertEquals(100, $criteria->getLimit()); // Clamped to 100
                return $response;
            });

        $this->service->search([
            'query' => 'test',
            'pagination' => ['limit' => 500],
        ], $this->context);
    }

    public function testPaginationWithCursor(): void
    {
        $listingResult = $this->createListingResult([], 100);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        // Create a cursor encoding offset=40
        $cursor = base64_encode(json_encode(['offset' => 40]));

        $this->searchRoute->method('load')
            ->willReturnCallback(function ($request, $context, $criteria) use ($response) {
                $this->assertEquals(40, $criteria->getOffset());
                return $response;
            });

        $result = $this->service->search([
            'query' => 'test',
            'pagination' => ['cursor' => $cursor],
        ], $this->context);

        $this->assertTrue($result['pagination']['has_next_page']);
    }

    public function testNoNextPageWhenAtEnd(): void
    {
        $product = $this->createTestProduct('Last Product', 'LP-001', 5.00);
        $listingResult = $this->createListingResult([$product], 1);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')->willReturn($response);

        $result = $this->service->search(['query' => 'last'], $this->context);

        $this->assertFalse($result['pagination']['has_next_page']);
        $this->assertArrayNotHasKey('cursor', $result['pagination']);
    }

    public function testInvalidCursorTreatedAsZeroOffset(): void
    {
        $listingResult = $this->createListingResult([], 0);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')
            ->willReturnCallback(function ($request, $context, $criteria) use ($response) {
                $this->assertEquals(0, $criteria->getOffset());
                return $response;
            });

        $this->service->search([
            'query' => 'test',
            'pagination' => ['cursor' => 'invalid-base64-garbage!!'],
        ], $this->context);
    }

    public function testPricesInCents(): void
    {
        $product = $this->createTestProduct('Cents Test', 'CT-001', 24.95);
        $listingResult = $this->createListingResult([$product], 1);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')->willReturn($response);

        $result = $this->service->search(['query' => 'cents'], $this->context);

        $this->assertEquals(2495, $result['products'][0]['price_range']['min']['amount']);
        $this->assertEquals('EUR', $result['products'][0]['price_range']['min']['currency']);
    }

    public function testProductUrlGenerated(): void
    {
        $product = $this->createTestProduct('URL Product', 'URL-001', 10.00);
        $listingResult = $this->createListingResult([$product], 1);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')->willReturn($response);

        $result = $this->service->search(['query' => 'url'], $this->context);

        $this->assertStringContainsString('/detail/', $result['products'][0]['url']);
        $this->assertStringContainsString($product->getId(), $result['products'][0]['url']);
    }

    public function testEmptySearchReturnsEmptyProducts(): void
    {
        $listingResult = $this->createListingResult([], 0);

        $response = $this->createMock(ProductSearchRouteResponse::class);
        $response->method('getListingResult')->willReturn($listingResult);

        $this->searchRoute->method('load')->willReturn($response);

        $result = $this->service->search(['query' => 'nonexistent'], $this->context);

        $this->assertEmpty($result['products']);
        $this->assertFalse($result['pagination']['has_next_page']);
        $this->assertEquals(0, $result['pagination']['total_count']);
    }

    /**
     * Helper: create a SalesChannelProductEntity.
     */
    private function createTestProduct(string $name, string $number, float $price): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $product->setName($name);
        $product->setProductNumber($number);
        $product->setTranslated(['name' => $name, 'description' => null]);

        $calculatedPrice = new CalculatedPrice(
            $price,
            $price,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        );
        $product->setCalculatedPrice($calculatedPrice);
        $product->setCalculatedPrices(new PriceCollection());

        $cheapestPrice = new CalculatedCheapestPrice(
            $price,
            $price,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        );
        $product->setCalculatedCheapestPrice($cheapestPrice);

        return $product;
    }

    /**
     * Helper: create a ProductListingResult.
     *
     * @param SalesChannelProductEntity[] $products
     */
    private function createListingResult(array $products, int $total): ProductListingResult
    {
        $collection = new ProductCollection($products);

        $result = new ProductListingResult(
            'product',
            $total,
            $collection,
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $result->setAvailableSortings(new ProductSortingCollection());

        return $result;
    }

    /**
     * Helper: create a mock SalesChannelContext.
     */
    private function createSalesChannelContext(): SalesChannelContext&MockObject
    {
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setIsoCode('EUR');

        $salesChannel = $this->createMock(SalesChannelEntity::class);
        $salesChannel->method('getNavigationCategoryId')->willReturn(Uuid::randomHex());
        $salesChannel->method('getDomains')->willReturn(null);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(Uuid::randomHex());
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }
}
