<?php

declare(strict_types=1);

namespace SwagUcp\Mapper;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;

/**
 * Maps Shopware SalesChannelProductEntity to UCP product schema.
 *
 * Shared between CatalogSearch and CatalogLookup capabilities.
 *
 * @see https://ucp.dev/specification/catalog/search
 */
class ProductMapper
{
    /**
     * Map a Shopware product to the UCP product schema.
     *
     * @return array<string, mixed>
     */
    public static function mapProduct(SalesChannelProductEntity $product, string $shopUrl): array
    {
        $translated = $product->getTranslated();
        $currency = 'EUR'; // Will be overridden by caller context

        $ucpProduct = [
            'id' => $product->getId(),
            'handle' => $product->getProductNumber(),
            'title' => $translated['name'] ?? $product->getName() ?? '',
            'description' => self::mapDescription($translated['description'] ?? $product->getDescription()),
            'url' => \sprintf('%s/detail/%s', rtrim($shopUrl, '/'), $product->getId()),
        ];

        // Categories
        $categories = self::mapCategories($product);
        if (!empty($categories)) {
            $ucpProduct['categories'] = $categories;
        }

        // Price range
        $ucpProduct['price_range'] = self::mapPriceRange($product, $currency);

        // Media
        $media = self::mapMedia($product);
        if (!empty($media)) {
            $ucpProduct['media'] = $media;
        }

        // Options (from property groups / configurator settings)
        $options = self::mapOptions($product);
        if (!empty($options)) {
            $ucpProduct['options'] = $options;
        }

        // Variants (from children)
        $variants = self::mapVariants($product, $currency);
        if (!empty($variants)) {
            $ucpProduct['variants'] = $variants;
        }

        // Rating
        $rating = self::mapRating($product);
        if ($rating !== null) {
            $ucpProduct['rating'] = $rating;
        }

        // Metadata
        $ucpProduct['metadata'] = new \stdClass();

        return $ucpProduct;
    }

    /**
     * Map description to UCP description object.
     *
     * @return array{plain: string}
     */
    private static function mapDescription(?string $description): array
    {
        $plain = '';
        if ($description !== null && $description !== '') {
            // Strip HTML tags for plain text
            $plain = strip_tags($description);
            $plain = html_entity_decode($plain, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
            $plain = trim(preg_replace('/\s+/', ' ', $plain) ?? '');
        }

        return ['plain' => $plain];
    }

    /**
     * Map product categories to UCP category format.
     *
     * @return list<array{value: string, taxonomy: string}>
     */
    private static function mapCategories(SalesChannelProductEntity $product): array
    {
        $categories = $product->getCategories();
        if ($categories === null || $categories->count() === 0) {
            return [];
        }

        $result = [];
        foreach ($categories as $category) {
            $name = $category->getTranslated()['name'] ?? $category->getName();
            if ($name !== null && $name !== '') {
                $result[] = [
                    'value' => $name,
                    'taxonomy' => 'merchant',
                ];
            }
        }

        return $result;
    }

    /**
     * Map price range from calculatedPrice and calculatedCheapestPrice.
     *
     * Prices are returned in smallest currency unit (cents) as integers.
     *
     * @return array{min: array{amount: int, currency: string}, max: array{amount: int, currency: string}}
     */
    private static function mapPriceRange(SalesChannelProductEntity $product, string $currency): array
    {
        $calculatedPrice = $product->getCalculatedPrice();
        $unitPrice = $calculatedPrice->getUnitPrice();

        // Try to get cheapest price for range
        $cheapestPrice = $product->getCalculatedCheapestPrice();
        $minPrice = $cheapestPrice !== null ? $cheapestPrice->getUnitPrice() : $unitPrice;

        // If children exist, compute max from children prices
        $maxPrice = $unitPrice;
        $children = $product->getChildren();
        if ($children !== null && $children->count() > 0) {
            foreach ($children as $child) {
                $childPrice = $child->getCalculatedPrice();
                if ($childPrice !== null) {
                    $childUnit = $childPrice->getUnitPrice();
                    if ($childUnit > $maxPrice) {
                        $maxPrice = $childUnit;
                    }
                    if ($childUnit < $minPrice) {
                        $minPrice = $childUnit;
                    }
                }
            }
        }

        return [
            'min' => [
                'amount' => self::toCents($minPrice),
                'currency' => $currency,
            ],
            'max' => [
                'amount' => self::toCents($maxPrice),
                'currency' => $currency,
            ],
        ];
    }

    /**
     * Map product media to UCP media format.
     *
     * @return list<array{type: string, url: string, alt_text: string}>
     */
    private static function mapMedia(SalesChannelProductEntity $product): array
    {
        $result = [];

        // Cover image first
        $cover = $product->getCover();
        if ($cover !== null && $cover->getMedia() !== null) {
            $media = $cover->getMedia();
            $result[] = [
                'type' => 'image',
                'url' => $media->getUrl(),
                'alt_text' => $media->getAlt() ?? $media->getTitle() ?? '',
            ];
        }

        // Additional media from product.media collection
        $mediaCollection = $product->getMedia();
        if ($mediaCollection !== null) {
            foreach ($mediaCollection as $productMedia) {
                // Skip cover (already added)
                if ($cover !== null && $productMedia->getId() === $cover->getId()) {
                    continue;
                }
                $media = $productMedia->getMedia();
                if ($media !== null) {
                    $result[] = [
                        'type' => 'image',
                        'url' => $media->getUrl(),
                        'alt_text' => $media->getAlt() ?? $media->getTitle() ?? '',
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * Map product options (property group options) to UCP options format.
     *
     * @return list<array{name: string, values: list<array{label: string}>}>
     */
    private static function mapOptions(SalesChannelProductEntity $product): array
    {
        $options = $product->getOptions();
        if ($options === null || $options->count() === 0) {
            return [];
        }

        // Group options by their property group
        $grouped = [];
        foreach ($options as $option) {
            $group = $option->getGroup();
            $groupName = $group !== null
                ? ($group->getTranslated()['name'] ?? $group->getName() ?? 'Unknown')
                : 'Unknown';
            $optionName = $option->getTranslated()['name'] ?? $option->getName() ?? '';

            if (!isset($grouped[$groupName])) {
                $grouped[$groupName] = [];
            }
            $grouped[$groupName][] = ['label' => $optionName];
        }

        $result = [];
        foreach ($grouped as $groupName => $values) {
            $result[] = [
                'name' => $groupName,
                'values' => $values,
            ];
        }

        return $result;
    }

    /**
     * Map product children (variants) to UCP variant format.
     *
     * @return list<array<string, mixed>>
     */
    private static function mapVariants(SalesChannelProductEntity $product, string $currency): array
    {
        $children = $product->getChildren();
        if ($children === null || $children->count() === 0) {
            return [];
        }

        $result = [];
        foreach ($children as $child) {
            $childTranslated = $child->getTranslated();
            $childPrice = $child->getCalculatedPrice();

            $variant = [
                'id' => $child->getId(),
                'sku' => $child->getProductNumber(),
                'title' => $childTranslated['name'] ?? $child->getName() ?? $product->getName() ?? '',
                'description' => self::mapDescription($childTranslated['description'] ?? $child->getDescription()),
                'price' => [
                    'amount' => $childPrice !== null ? self::toCents($childPrice->getUnitPrice()) : 0,
                    'currency' => $currency,
                ],
                'availability' => [
                    'available' => $child->getAvailableStock() > 0 || $child->getIsCloseout() === false,
                ],
            ];

            // Map child options
            $childOptions = $child->getOptions();
            if ($childOptions !== null && $childOptions->count() > 0) {
                $variantOptions = [];
                foreach ($childOptions as $option) {
                    $group = $option->getGroup();
                    $variantOptions[] = [
                        'name' => $group !== null
                            ? ($group->getTranslated()['name'] ?? $group->getName() ?? 'Unknown')
                            : 'Unknown',
                        'label' => $option->getTranslated()['name'] ?? $option->getName() ?? '',
                    ];
                }
                $variant['options'] = $variantOptions;
            }

            $result[] = $variant;
        }

        return $result;
    }

    /**
     * Map product rating to UCP rating format.
     *
     * @return array{value: float, scale_max: int, count: int}|null
     */
    private static function mapRating(SalesChannelProductEntity $product): ?array
    {
        $average = $product->getRatingAverage();
        if ($average === null) {
            return null;
        }

        return [
            'value' => round($average, 1),
            'scale_max' => 5,
            'count' => (int) ($product->getExtension('review_count') ?? 0),
        ];
    }

    /**
     * Convert a float price (euros) to integer cents.
     */
    private static function toCents(float $price): int
    {
        return (int) round($price * 100);
    }
}
