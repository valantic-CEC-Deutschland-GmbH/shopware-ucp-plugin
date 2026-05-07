<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Mapper\ProductMapper;
use Symfony\Component\HttpFoundation\Request;

/**
 * Catalog search service implementing the UCP dev.ucp.shopping.catalog.search capability.
 *
 * Supports free-text queries, filtering by category and price, and cursor-based pagination.
 *
 * @see https://ucp.dev/specification/catalog/search
 */
class CatalogSearchService
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly AbstractProductSearchRoute $productSearchRoute,
        private readonly AbstractProductListingRoute $productListingRoute,
    ) {
    }

    /**
     * Search products based on UCP search request.
     *
     * @param array<string, mixed> $searchData
     *
     * @return array<string, mixed>
     */
    public function search(array $searchData, SalesChannelContext $context): array
    {
        $query = $searchData['query'] ?? null;
        $filters = $searchData['filters'] ?? [];
        $pagination = $searchData['pagination'] ?? [];

        // Determine pagination
        $limit = $this->resolveLimit($pagination);
        $offset = $this->decodeCursor($pagination['cursor'] ?? null);

        // Build Criteria
        $criteria = new Criteria();
        $criteria->setLimit($limit);
        $criteria->setOffset($offset);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

        // Add associations for full product data
        $this->addProductAssociations($criteria);

        // Apply filters
        $this->applyFilters($criteria, $filters);

        // Execute search
        if ($query !== null && $query !== '') {
            // Use text search route
            $request = new Request([], ['search' => $query]);
            $response = $this->productSearchRoute->load($request, $context, $criteria);
            $listingResult = $response->getListingResult();
        } else {
            // Use listing route (browse mode - no text search)
            $categoryId = $context->getSalesChannel()->getNavigationCategoryId();
            $request = new Request();
            $response = $this->productListingRoute->load($categoryId, $request, $context, $criteria);
            $listingResult = $response->getResult();
        }

        // Determine shop URL
        $shopUrl = $this->getShopUrl($context);

        // Get currency code
        $currency = $context->getCurrency()->getIsoCode();

        // Map products
        $products = [];
        foreach ($listingResult as $product) {
            $mapped = ProductMapper::mapProduct($product, $shopUrl);
            // Override currency from context on price fields
            $mapped = $this->overrideCurrency($mapped, $currency);
            $products[] = $mapped;
        }

        // Build pagination response
        $total = $listingResult->getTotal();
        $nextOffset = $offset + $limit;
        $hasNextPage = $nextOffset < $total;

        $paginationResponse = [
            'has_next_page' => $hasNextPage,
            'total_count' => $total,
        ];

        if ($hasNextPage) {
            $paginationResponse['cursor'] = $this->encodeCursor($nextOffset);
        }

        return [
            'products' => $products,
            'pagination' => $paginationResponse,
        ];
    }

    /**
     * Add required associations to criteria for full product mapping.
     */
    private function addProductAssociations(Criteria $criteria): void
    {
        $criteria->addAssociation('cover.media');
        $criteria->addAssociation('media.media');
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('children.options.group');
        $criteria->addAssociation('children.cover.media');
        $criteria->addAssociation('categories');
        $criteria->addAssociation('properties.group');
    }

    /**
     * Apply UCP filters to Shopware criteria.
     *
     * @param array<string, mixed> $filters
     */
    private function applyFilters(Criteria $criteria, array $filters): void
    {
        // Category filter
        if (!empty($filters['categories'])) {
            $categoryNames = $filters['categories'];
            // Filter by category names using a contains filter on the category name
            $criteria->addAssociation('categories');
            $criteria->addFilter(
                new ContainsFilter('product.categories.name', $categoryNames[0])
            );
            // For multiple categories, use EqualsAnyFilter on category names if possible
            // ContainsFilter works for single category; for multiple, we iterate
            if (\count($categoryNames) > 1) {
                // Remove the previously added contains filter and use a different approach
                // Use multi-filter with OR for each category name
                $criteria->resetFilters();
                foreach ($categoryNames as $categoryName) {
                    $criteria->addFilter(
                        new ContainsFilter('product.categories.name', $categoryName)
                    );
                }
            }
        }

        // Price filter
        if (!empty($filters['price'])) {
            $priceFilter = $filters['price'];
            $rangeParams = [];

            if (isset($priceFilter['min'])) {
                // Convert from cents to euros for Shopware's price field
                $rangeParams[RangeFilter::GTE] = $priceFilter['min'] / 100;
            }
            if (isset($priceFilter['max'])) {
                $rangeParams[RangeFilter::LTE] = $priceFilter['max'] / 100;
            }

            if (!empty($rangeParams)) {
                $criteria->addFilter(new RangeFilter('product.cheapestPrice', $rangeParams));
            }
        }
    }

    /**
     * Resolve the pagination limit, clamped to MAX_LIMIT.
     *
     * @param array<string, mixed> $pagination
     */
    private function resolveLimit(array $pagination): int
    {
        $limit = (int) ($pagination['limit'] ?? self::DEFAULT_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }
        if ($limit > self::MAX_LIMIT) {
            $limit = self::MAX_LIMIT;
        }

        return $limit;
    }

    /**
     * Decode a cursor string to an integer offset.
     * Cursor is a base64-encoded JSON object: {"offset": N}
     */
    private function decodeCursor(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }

        $decoded = base64_decode($cursor, true);
        if ($decoded === false) {
            return 0;
        }

        $data = json_decode($decoded, true);
        if (!\is_array($data) || !isset($data['offset'])) {
            return 0;
        }

        return max(0, (int) $data['offset']);
    }

    /**
     * Encode an offset into a cursor string.
     */
    private function encodeCursor(int $offset): string
    {
        return base64_encode(json_encode(['offset' => $offset], \JSON_THROW_ON_ERROR));
    }

    /**
     * Get the shop base URL from sales channel context.
     */
    private function getShopUrl(SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();
        $domain = $domains?->first();

        return $domain?->getUrl() ?? '';
    }

    /**
     * Override currency in all price fields of a mapped product.
     *
     * @param array<string, mixed> $product
     *
     * @return array<string, mixed>
     */
    private function overrideCurrency(array $product, string $currency): array
    {
        // Override price_range currency
        if (isset($product['price_range'])) {
            if (isset($product['price_range']['min'])) {
                $product['price_range']['min']['currency'] = $currency;
            }
            if (isset($product['price_range']['max'])) {
                $product['price_range']['max']['currency'] = $currency;
            }
        }

        // Override variant prices currency
        if (isset($product['variants'])) {
            foreach ($product['variants'] as &$variant) {
                if (isset($variant['price'])) {
                    $variant['price']['currency'] = $currency;
                }
            }
            unset($variant);
        }

        return $product;
    }
}
