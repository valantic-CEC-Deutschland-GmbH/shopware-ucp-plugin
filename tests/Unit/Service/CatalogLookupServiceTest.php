<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Service\CatalogLookupService;

class CatalogLookupServiceTest extends TestCase
{
    private CatalogLookupService $service;
    private SalesChannelRepository $productRepository;
    private SalesChannelContext $salesChannelContext;
    private CurrencyEntity $currency;
    /** @var array<string, string> group name → stable UUID */
    private array $groupIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->groupIds = [];
        $this->productRepository = $this->createMock(SalesChannelRepository::class);
        $this->service = new CatalogLookupService($this->productRepository);

        $this->currency = new CurrencyEntity();
        $this->currency->setId(Uuid::randomHex());
        $this->currency->setIsoCode('EUR');

        $this->salesChannelContext = $this->createMock(SalesChannelContext::class);
        $this->salesChannelContext
            ->method('getCurrency')
            ->willReturn($this->currency);
    }

    // ---- batchLookup tests ----

    public function testBatchLookupByUuidFindsProduct(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Test Product', 'SW-001', 19.99);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, $productId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($productId, $ids, true)) {
                    return $this->createSearchResult([$product]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup([$productId], $this->salesChannelContext);

        $this->assertCount(1, $result['products']);
        $this->assertEmpty($result['notFound']);
        $this->assertEquals($productId, $result['products'][0]['id']);
    }

    public function testBatchLookupBySkuFindsProduct(): void
    {
        $productId = Uuid::randomHex();
        $sku = 'SW-001';
        $product = $this->createSimpleProduct($productId, 'Test Product', $sku, 29.99);

        $callCount = 0;
        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, &$callCount) {
                $callCount++;
                // First call: UUID lookup (will fail since SKU is not a UUID)
                // Second call: productNumber search
                $filters = $criteria->getFilters();
                foreach ($filters as $filter) {
                    if (method_exists($filter, 'getValue') && $filter->getValue() === 'SW-001') {
                        return $this->createSearchResult([$product]);
                    }
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup([$sku], $this->salesChannelContext);

        $this->assertCount(1, $result['products']);
        $this->assertEmpty($result['notFound']);
    }

    public function testBatchLookupByNameFindsProduct(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Running Shoes', 'SW-002', 99.99);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product) {
                // Only match on name search (ContainsFilter)
                $filters = $criteria->getFilters();
                foreach ($filters as $filter) {
                    if (method_exists($filter, 'getField') && $filter->getField() === 'name') {
                        return $this->createSearchResult([$product]);
                    }
                    if (method_exists($filter, 'getField') && $filter->getField() === 'productNumber') {
                        return $this->createSearchResult([]);
                    }
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup(['Running Shoes'], $this->salesChannelContext);

        $this->assertCount(1, $result['products']);
        $this->assertEmpty($result['notFound']);
    }

    public function testBatchLookupNotFoundReturnsInNotFound(): void
    {
        $this->productRepository
            ->method('search')
            ->willReturn($this->createSearchResult([]));

        $result = $this->service->batchLookup(['nonexistent-id'], $this->salesChannelContext);

        $this->assertEmpty($result['products']);
        $this->assertCount(1, $result['notFound']);
        $this->assertEquals('nonexistent-id', $result['notFound'][0]);
    }

    public function testBatchLookupDeduplicatesIdentifiers(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Test Product', 'SW-001', 19.99);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, $productId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($productId, $ids, true)) {
                    return $this->createSearchResult([$product]);
                }

                return $this->createSearchResult([]);
            });

        // Send the same ID twice
        $result = $this->service->batchLookup([$productId, $productId], $this->salesChannelContext);

        // Should deduplicate and return only one product
        $this->assertCount(1, $result['products']);
    }

    public function testBatchLookupMultipleIdsReturnsMultipleProducts(): void
    {
        $productId1 = Uuid::randomHex();
        $productId2 = Uuid::randomHex();
        $product1 = $this->createSimpleProduct($productId1, 'Product One', 'SW-001', 10.00);
        $product2 = $this->createSimpleProduct($productId2, 'Product Two', 'SW-002', 20.00);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product1, $product2, $productId1, $productId2) {
                $ids = $criteria->getIds();
                if (!empty($ids)) {
                    if (in_array($productId1, $ids, true)) {
                        return $this->createSearchResult([$product1]);
                    }
                    if (in_array($productId2, $ids, true)) {
                        return $this->createSearchResult([$product2]);
                    }
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup([$productId1, $productId2], $this->salesChannelContext);

        $this->assertCount(2, $result['products']);
        $this->assertEmpty($result['notFound']);
    }

    public function testBatchLookupPartialSuccessReturnsFoundAndNotFound(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Found Product', 'SW-001', 10.00);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, $productId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($productId, $ids, true)) {
                    return $this->createSearchResult([$product]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup([$productId, 'unknown-sku'], $this->salesChannelContext);

        $this->assertCount(1, $result['products']);
        $this->assertCount(1, $result['notFound']);
        $this->assertEquals('unknown-sku', $result['notFound'][0]);
    }

    public function testBatchLookupVariantsCarryInputCorrelation(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Simple Product', 'SW-001', 19.99);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, $productId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($productId, $ids, true)) {
                    return $this->createSearchResult([$product]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->batchLookup([$productId], $this->salesChannelContext);

        $this->assertCount(1, $result['products']);
        $this->assertArrayHasKey('variants', $result['products'][0]);
        $this->assertNotEmpty($result['products'][0]['variants']);
        $this->assertArrayHasKey('inputs', $result['products'][0]['variants'][0]);
        $this->assertEquals($productId, $result['products'][0]['variants'][0]['inputs'][0]['id']);
        $this->assertEquals('featured', $result['products'][0]['variants'][0]['inputs'][0]['match']);
    }

    // ---- getProduct tests ----

    public function testGetProductReturnsNullForNotFound(): void
    {
        $this->productRepository
            ->method('search')
            ->willReturn($this->createSearchResult([]));

        $result = $this->service->getProduct('nonexistent', [], [], $this->salesChannelContext);

        $this->assertNull($result);
    }

    public function testGetProductReturnsSimpleProduct(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Simple Product', 'SW-001', 39.99);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($product, $productId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($productId, $ids, true)) {
                    return $this->createSearchResult([$product]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->getProduct($productId, [], [], $this->salesChannelContext);

        $this->assertNotNull($result);
        $this->assertEquals($productId, $result['id']);
        $this->assertEquals('Simple Product', $result['title']);
        $this->assertArrayHasKey('variants', $result);
    }

    public function testGetProductWithVariantsReturnsOptionsAndAvailability(): void
    {
        $parentId = Uuid::randomHex();
        $variantRedM = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red Shirt M', 'SW-001-R-M', 29.99, [
            'Color' => 'Red',
            'Size' => 'M',
        ], true);
        $variantRedL = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red Shirt L', 'SW-001-R-L', 29.99, [
            'Color' => 'Red',
            'Size' => 'L',
        ], true);
        $variantBlueM = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Blue Shirt M', 'SW-001-B-M', 29.99, [
            'Color' => 'Blue',
            'Size' => 'M',
        ], false);

        $parent = $this->createParentProduct($parentId, 'Shirt', 'SW-001', 29.99, [$variantRedM, $variantRedL, $variantBlueM]);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($parent, $parentId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($parentId, $ids, true)) {
                    return $this->createSearchResult([$parent]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->getProduct(
            $parentId,
            [['name' => 'Color', 'label' => 'Red']],
            ['Color', 'Size'],
            $this->salesChannelContext,
        );

        $this->assertNotNull($result);
        $this->assertEquals($parentId, $result['id']);
        $this->assertArrayHasKey('options', $result);
        $this->assertArrayHasKey('selected', $result);

        // The selected should reflect Color=Red (no relaxation needed)
        $this->assertCount(1, $result['selected']);
        $this->assertEquals('Color', $result['selected'][0]['name']);
        $this->assertEquals('Red', $result['selected'][0]['label']);

        // Variants should match Color=Red
        $this->assertNotEmpty($result['variants']);
        foreach ($result['variants'] as $variant) {
            $hasRed = false;
            foreach ($variant['options'] as $opt) {
                if ($opt['name'] === 'Color' && $opt['label'] === 'Red') {
                    $hasRed = true;
                }
            }
            $this->assertTrue($hasRed, 'All returned variants should match Color=Red');
        }
    }

    public function testGetProductRelaxesSelectionsWhenNoMatch(): void
    {
        $parentId = Uuid::randomHex();
        // Only Red+M exists, no Red+XL
        $variantRedM = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red M', 'SW-001-R-M', 29.99, [
            'Color' => 'Red',
            'Size' => 'M',
        ], true);
        $variantBlueL = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Blue L', 'SW-001-B-L', 29.99, [
            'Color' => 'Blue',
            'Size' => 'L',
        ], true);

        $parent = $this->createParentProduct($parentId, 'Shirt', 'SW-001', 29.99, [$variantRedM, $variantBlueL]);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($parent, $parentId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($parentId, $ids, true)) {
                    return $this->createSearchResult([$parent]);
                }

                return $this->createSearchResult([]);
            });

        // Request Red+XL with preferences Color, Size
        // Since Red+XL doesn't exist, it should relax Size first (last preference),
        // finding Red+M
        $result = $this->service->getProduct(
            $parentId,
            [['name' => 'Color', 'label' => 'Red'], ['name' => 'Size', 'label' => 'XL']],
            ['Color', 'Size'],
            $this->salesChannelContext,
        );

        $this->assertNotNull($result);
        // After relaxation, only Color=Red should remain (Size was dropped)
        $this->assertArrayHasKey('selected', $result);
        $selectedNames = array_column($result['selected'], 'name');
        $this->assertContains('Color', $selectedNames);
        // Size should have been relaxed away
        $this->assertNotContains('Size', $selectedNames);
    }

    public function testGetProductOptionAvailabilitySignals(): void
    {
        $parentId = Uuid::randomHex();
        $variantRedM = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red M', 'SW-R-M', 29.99, [
            'Color' => 'Red',
            'Size' => 'M',
        ], true);
        $variantRedL = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red L', 'SW-R-L', 29.99, [
            'Color' => 'Red',
            'Size' => 'L',
        ], false); // out of stock
        $variantBlueM = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Blue M', 'SW-B-M', 29.99, [
            'Color' => 'Blue',
            'Size' => 'M',
        ], true);

        $parent = $this->createParentProduct($parentId, 'Shirt', 'SW-001', 29.99, [$variantRedM, $variantRedL, $variantBlueM]);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($parent, $parentId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($parentId, $ids, true)) {
                    return $this->createSearchResult([$parent]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->getProduct(
            $parentId,
            [['name' => 'Color', 'label' => 'Red']],
            ['Color', 'Size'],
            $this->salesChannelContext,
        );

        $this->assertNotNull($result);
        $this->assertArrayHasKey('options', $result);

        // Find Size option
        $sizeOption = null;
        foreach ($result['options'] as $opt) {
            if ($opt['name'] === 'Size') {
                $sizeOption = $opt;
                break;
            }
        }

        $this->assertNotNull($sizeOption, 'Size option should be present');

        // Check availability per size value for Color=Red
        $sizeValues = [];
        foreach ($sizeOption['values'] as $val) {
            $sizeValues[$val['label']] = $val;
        }

        // M should be available (Red+M exists and in stock)
        $this->assertTrue($sizeValues['M']['exists']);
        $this->assertTrue($sizeValues['M']['available']);

        // L should exist but not be available (Red+L exists but out of stock)
        $this->assertTrue($sizeValues['L']['exists']);
        $this->assertFalse($sizeValues['L']['available']);
    }

    public function testGetProductEmptySelectionsReturnsAllVariants(): void
    {
        $parentId = Uuid::randomHex();
        $variant1 = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Red M', 'SW-R-M', 29.99, [
            'Color' => 'Red',
            'Size' => 'M',
        ], true);
        $variant2 = $this->createVariantProduct(Uuid::randomHex(), $parentId, 'Blue L', 'SW-B-L', 29.99, [
            'Color' => 'Blue',
            'Size' => 'L',
        ], true);

        $parent = $this->createParentProduct($parentId, 'Shirt', 'SW-001', 29.99, [$variant1, $variant2]);

        $this->productRepository
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria) use ($parent, $parentId) {
                $ids = $criteria->getIds();
                if (!empty($ids) && in_array($parentId, $ids, true)) {
                    return $this->createSearchResult([$parent]);
                }

                return $this->createSearchResult([]);
            });

        $result = $this->service->getProduct($parentId, [], [], $this->salesChannelContext);

        $this->assertNotNull($result);
        // With empty selections, all variants should be returned
        $this->assertCount(2, $result['variants']);
    }

    // ---- Helper methods ----

    private function createSimpleProduct(
        string $id,
        string $name,
        string $productNumber,
        float $grossPrice,
    ): SalesChannelProductEntity {
        $product = new SalesChannelProductEntity();
        $product->setId($id);
        $product->setName($name);
        $product->setProductNumber($productNumber);
        $product->setTranslated(['name' => $name, 'description' => "Description for {$name}"]);

        $this->setProductPrice($product, $grossPrice);

        $product->setAvailableStock(10);
        $product->setIsCloseout(false);

        return $product;
    }

    private function createParentProduct(
        string $id,
        string $name,
        string $productNumber,
        float $grossPrice,
        array $children,
    ): SalesChannelProductEntity {
        $product = $this->createSimpleProduct($id, $name, $productNumber, $grossPrice);

        $childCollection = new ProductCollection();
        foreach ($children as $child) {
            $childCollection->add($child);
        }
        $product->setChildren($childCollection);

        return $product;
    }

    /**
     * @param array<string, string> $options e.g. ['Color' => 'Red', 'Size' => 'M']
     */
    private function createVariantProduct(
        string $id,
        string $parentId,
        string $name,
        string $productNumber,
        float $grossPrice,
        array $options,
        bool $inStock,
    ): SalesChannelProductEntity {
        $product = new SalesChannelProductEntity();
        $product->setId($id);
        $product->setParentId($parentId);
        $product->setName($name);
        $product->setProductNumber($productNumber);
        $product->setTranslated(['name' => $name, 'description' => "Description for {$name}"]);

        $this->setProductPrice($product, $grossPrice);

        $product->setAvailableStock($inStock ? 10 : 0);
        $product->setIsCloseout(true);

        // Build option entities — reuse stable group IDs by name
        $optionCollection = new PropertyGroupOptionCollection();
        foreach ($options as $groupName => $optionLabel) {
            if (!isset($this->groupIds[$groupName])) {
                $this->groupIds[$groupName] = Uuid::randomHex();
            }

            $group = new PropertyGroupEntity();
            $group->setId($this->groupIds[$groupName]);
            $group->setName($groupName);
            $group->setTranslated(['name' => $groupName]);

            $option = new PropertyGroupOptionEntity();
            $option->setId(Uuid::randomHex());
            $option->setName($optionLabel);
            $option->setTranslated(['name' => $optionLabel]);
            $option->setGroup($group);
            $option->setGroupId($group->getId());

            $optionCollection->add($option);
        }

        $product->setOptions($optionCollection);

        return $product;
    }

    private function setProductPrice(SalesChannelProductEntity $product, float $grossPrice): void
    {
        // Use currencyPrice for getCurrencyPrice() to work
        $currencyId = $this->currency->getId();

        $priceStruct = new \Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price(
            $currencyId,
            $grossPrice,
            $grossPrice,
            false,
        );
        $priceCollection = new \Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection([
            $priceStruct,
        ]);

        $product->setPrice($priceCollection);
    }

    private function createSearchResult(array $entities): EntitySearchResult
    {
        $collection = new ProductCollection();
        foreach ($entities as $entity) {
            $collection->add($entity);
        }

        return new EntitySearchResult(
            'product',
            $collection->count(),
            $collection,
            null,
            new Criteria(),
            $this->salesChannelContext->getContext(),
        );
    }
}
