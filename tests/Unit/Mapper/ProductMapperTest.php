<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Mapper;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CalculatedCheapestPrice;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use SwagUcp\Mapper\ProductMapper;

/**
 * Unit tests for ProductMapper — maps Shopware products to UCP product schema.
 */
class ProductMapperTest extends TestCase
{
    private const SHOP_URL = 'https://shop.ddev.site';

    public function testMapSimpleProduct(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Melitta Bella Crema', 'MELI-BC-001', 12.99);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertEquals($productId, $result['id']);
        $this->assertEquals('MELI-BC-001', $result['handle']);
        $this->assertEquals('Melitta Bella Crema', $result['title']);
        $this->assertEquals('https://shop.ddev.site/detail/' . $productId, $result['url']);

        // Price range
        $this->assertArrayHasKey('price_range', $result);
        $this->assertEquals(1299, $result['price_range']['min']['amount']);
        $this->assertEquals('EUR', $result['price_range']['min']['currency']);
        $this->assertEquals(1299, $result['price_range']['max']['amount']);
        $this->assertEquals('EUR', $result['price_range']['max']['currency']);

        // Metadata should be empty object
        $this->assertInstanceOf(\stdClass::class, $result['metadata']);
    }

    public function testMapProductWithDescription(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Test Product', 'TP-001', 9.99);
        $product->setDescription('<p>A <strong>great</strong> coffee product.</p>');
        $product->setTranslated([
            'name' => 'Test Product',
            'description' => '<p>A <strong>great</strong> coffee product.</p>',
        ]);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertEquals('A great coffee product.', $result['description']['plain']);
    }

    public function testMapProductWithNullDescription(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'No Desc Product', 'ND-001', 5.00);
        $product->setDescription(null);
        $product->setTranslated(['name' => 'No Desc Product', 'description' => null]);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertEquals('', $result['description']['plain']);
    }

    public function testMapProductWithCategories(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Categorized Product', 'CP-001', 15.00);

        $cat1 = new CategoryEntity();
        $cat1->setId(Uuid::randomHex());
        $cat1->setName('Coffee Beans');
        $cat1->setTranslated(['name' => 'Coffee Beans']);

        $cat2 = new CategoryEntity();
        $cat2->setId(Uuid::randomHex());
        $cat2->setName('Premium');
        $cat2->setTranslated(['name' => 'Premium']);

        $product->setCategories(new CategoryCollection([$cat1, $cat2]));

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayHasKey('categories', $result);
        $this->assertCount(2, $result['categories']);
        $this->assertEquals('Coffee Beans', $result['categories'][0]['value']);
        $this->assertEquals('merchant', $result['categories'][0]['taxonomy']);
        $this->assertEquals('Premium', $result['categories'][1]['value']);
    }

    public function testMapProductWithoutCategories(): void
    {
        // Categories default to null when not set
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'No Cat Product', 'NC-001', 10.00);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayNotHasKey('categories', $result);
    }

    public function testMapProductWithMedia(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Media Product', 'MP-001', 20.00);

        // Create cover media
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setUrl('https://cdn.example.com/product-image.jpg');
        $media->setAlt('Product Image');

        $coverMedia = new ProductMediaEntity();
        $coverMedia->setId(Uuid::randomHex());
        $coverMedia->setMedia($media);

        $product->setCover($coverMedia);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayHasKey('media', $result);
        $this->assertCount(1, $result['media']);
        $this->assertEquals('image', $result['media'][0]['type']);
        $this->assertEquals('https://cdn.example.com/product-image.jpg', $result['media'][0]['url']);
        $this->assertEquals('Product Image', $result['media'][0]['alt_text']);
    }

    public function testMapProductWithoutMedia(): void
    {
        // Cover defaults to null when not set
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'No Media', 'NM-001', 10.00);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayNotHasKey('media', $result);
    }

    public function testMapProductWithOptions(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Option Product', 'OP-001', 25.00);

        // Create property group
        $sizeGroup = new PropertyGroupEntity();
        $sizeGroup->setId(Uuid::randomHex());
        $sizeGroup->setName('Size');
        $sizeGroup->setTranslated(['name' => 'Size']);

        // Create options
        $option1 = new PropertyGroupOptionEntity();
        $option1->setId(Uuid::randomHex());
        $option1->setName('250g');
        $option1->setTranslated(['name' => '250g']);
        $option1->setGroup($sizeGroup);

        $option2 = new PropertyGroupOptionEntity();
        $option2->setId(Uuid::randomHex());
        $option2->setName('500g');
        $option2->setTranslated(['name' => '500g']);
        $option2->setGroup($sizeGroup);

        $product->setOptions(new PropertyGroupOptionCollection([$option1, $option2]));

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayHasKey('options', $result);
        $this->assertCount(1, $result['options']); // One group
        $this->assertEquals('Size', $result['options'][0]['name']);
        $this->assertCount(2, $result['options'][0]['values']);
        $this->assertEquals('250g', $result['options'][0]['values'][0]['label']);
        $this->assertEquals('500g', $result['options'][0]['values'][1]['label']);
    }

    public function testMapProductWithVariants(): void
    {
        $parentId = Uuid::randomHex();
        $product = $this->createSimpleProduct($parentId, 'Parent Product', 'PP-001', 15.00);

        // Create child variant
        $childId = Uuid::randomHex();
        $child = $this->createSimpleProduct($childId, 'Variant 250g', 'PP-001-250', 15.00);
        $child->setAvailableStock(10);
        $child->setIsCloseout(false);

        // Create child option
        $sizeGroup = new PropertyGroupEntity();
        $sizeGroup->setId(Uuid::randomHex());
        $sizeGroup->setName('Size');
        $sizeGroup->setTranslated(['name' => 'Size']);

        $option = new PropertyGroupOptionEntity();
        $option->setId(Uuid::randomHex());
        $option->setName('250g');
        $option->setTranslated(['name' => '250g']);
        $option->setGroup($sizeGroup);

        $child->setOptions(new PropertyGroupOptionCollection([$option]));

        $product->setChildren(new ProductCollection([$child]));

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayHasKey('variants', $result);
        $this->assertCount(1, $result['variants']);
        $this->assertEquals($childId, $result['variants'][0]['id']);
        $this->assertEquals('PP-001-250', $result['variants'][0]['sku']);
        $this->assertEquals(1500, $result['variants'][0]['price']['amount']);
        $this->assertTrue($result['variants'][0]['availability']['available']);
        $this->assertCount(1, $result['variants'][0]['options']);
        $this->assertEquals('Size', $result['variants'][0]['options'][0]['name']);
        $this->assertEquals('250g', $result['variants'][0]['options'][0]['label']);
    }

    public function testMapProductWithRating(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Rated Product', 'RP-001', 10.00);
        $product->setRatingAverage(4.5);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayHasKey('rating', $result);
        $this->assertEquals(4.5, $result['rating']['value']);
        $this->assertEquals(5, $result['rating']['scale_max']);
    }

    public function testMapProductWithoutRating(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Unrated Product', 'UP-001', 10.00);
        $product->setRatingAverage(null);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertArrayNotHasKey('rating', $result);
    }

    public function testPriceConvertedToCents(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'Price Test', 'PT-001', 99.95);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        $this->assertEquals(9995, $result['price_range']['min']['amount']);
        $this->assertEquals(9995, $result['price_range']['max']['amount']);
    }

    public function testPriceRangeWithCheapestPrice(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'Range Product', 'RNG-001', 20.00);

        // Set a cheaper cheapest price
        $cheapestPrice = new CalculatedCheapestPrice(
            10.00,
            10.00,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        );
        $product->setCalculatedCheapestPrice($cheapestPrice);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        // Min should be from cheapest price (1000 cents), max from calculatedPrice (2000 cents)
        $this->assertEquals(1000, $result['price_range']['min']['amount']);
        $this->assertEquals(2000, $result['price_range']['max']['amount']);
    }

    public function testUrlGeneration(): void
    {
        $productId = Uuid::randomHex();
        $product = $this->createSimpleProduct($productId, 'URL Test', 'URL-001', 5.00);

        $result = ProductMapper::mapProduct($product, 'https://shop.ddev.site');
        $this->assertEquals('https://shop.ddev.site/detail/' . $productId, $result['url']);

        // With trailing slash
        $result = ProductMapper::mapProduct($product, 'https://shop.ddev.site/');
        $this->assertEquals('https://shop.ddev.site/detail/' . $productId, $result['url']);
    }

    public function testHtmlStrippedFromDescription(): void
    {
        $product = $this->createSimpleProduct(Uuid::randomHex(), 'HTML Test', 'HT-001', 5.00);
        $html = '<div><p>Premium <em>Arabica</em> coffee with <strong>rich</strong> flavor.</p><br/><ul><li>Item 1</li></ul></div>';
        $product->setTranslated(['name' => 'HTML Test', 'description' => $html]);

        $result = ProductMapper::mapProduct($product, self::SHOP_URL);

        // Should have no HTML tags
        $this->assertStringNotContainsString('<', $result['description']['plain']);
        $this->assertStringNotContainsString('>', $result['description']['plain']);
        $this->assertStringContainsString('Premium', $result['description']['plain']);
        $this->assertStringContainsString('Arabica', $result['description']['plain']);
    }

    /**
     * Helper: create a minimal SalesChannelProductEntity for testing.
     */
    private function createSimpleProduct(string $id, string $name, string $productNumber, float $price): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId($id);
        $product->setName($name);
        $product->setProductNumber($productNumber);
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
}
