<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class CatalogLookupService
{
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
    ) {
    }

    /**
     * Batch lookup: resolve multiple identifiers to products.
     *
     * For each ID, tries: UUID lookup, then productNumber (SKU), then name search.
     * Returns products with `inputs` field showing how each was matched.
     *
     * @param list<string> $ids
     *
     * @return array{products: list<array<string, mixed>>, notFound: list<string>}
     */
    public function batchLookup(array $ids, SalesChannelContext $context): array
    {
        // Deduplicate input identifiers
        $uniqueIds = array_values(array_unique($ids));

        // Track which products we've found, keyed by product ID
        /** @var array<string, array<string, mixed>> $foundProducts */
        $foundProducts = [];
        /** @var list<string> $notFound */
        $notFound = [];

        foreach ($uniqueIds as $inputId) {
            $product = $this->resolveIdentifier($inputId, $context);

            if ($product === null) {
                $notFound[] = $inputId;
                continue;
            }

            $productId = $product->getId();
            $parentId = $product->getParentId();
            $isVariant = $parentId !== null;

            // Determine match type
            $matchType = $this->determineMatchType($inputId, $product);

            // Use parent ID as key for dedup when product is a variant
            $deduplicationKey = $isVariant ? $parentId : $productId;

            if (isset($foundProducts[$deduplicationKey])) {
                // Product already found, add input correlation
                $this->addInputCorrelation($foundProducts[$deduplicationKey], $inputId, $matchType);
            } else {
                // New product — load parent with featured variant if needed
                if ($isVariant) {
                    $parentProduct = $this->loadProductById($parentId, $context);
                    if ($parentProduct !== null) {
                        $mapped = $this->mapProductForLookup($parentProduct, $product, $context);
                        $mapped['_inputs'] = [['id' => $inputId, 'match' => $matchType]];
                        $foundProducts[$deduplicationKey] = $mapped;
                    } else {
                        // Fallback: use the variant itself
                        $mapped = $this->mapProductForLookup($product, $product, $context);
                        $mapped['_inputs'] = [['id' => $inputId, 'match' => $matchType]];
                        $foundProducts[$deduplicationKey] = $mapped;
                    }
                } else {
                    $mapped = $this->mapProductForLookup($product, null, $context);
                    $mapped['_inputs'] = [['id' => $inputId, 'match' => $matchType]];
                    $foundProducts[$deduplicationKey] = $mapped;
                }
            }
        }

        // Build final products array with inputs on variants
        $products = [];
        foreach ($foundProducts as $productData) {
            $inputs = $productData['_inputs'] ?? [];
            unset($productData['_inputs']);

            // Attach inputs to the featured variant
            if (!empty($productData['variants'])) {
                $productData['variants'][0]['inputs'] = $inputs;
            }

            $products[] = $productData;
        }

        return [
            'products' => $products,
            'notFound' => $notFound,
        ];
    }

    /**
     * Get full product detail with option selection and availability signals.
     *
     * @param list<array{name: string, label: string}> $selected
     * @param list<string> $preferences
     *
     * @return array<string, mixed>|null
     */
    public function getProduct(
        string $id,
        array $selected,
        array $preferences,
        SalesChannelContext $context,
    ): ?array {
        // Try to load by ID first
        $product = $this->resolveIdentifier($id, $context);

        if ($product === null) {
            return null;
        }

        // If this is a variant, load the parent product
        $parentProduct = $product;
        $requestedVariant = null;

        if ($product->getParentId() !== null) {
            $requestedVariant = $product;
            $parent = $this->loadProductWithChildren($product->getParentId(), $context);
            if ($parent !== null) {
                $parentProduct = $parent;
            }
        } else {
            // Load the product with full children/options associations
            $loaded = $this->loadProductWithChildren($product->getId(), $context);
            if ($loaded !== null) {
                $parentProduct = $loaded;
            }
        }

        // When requested via variant ID, the variant's options take precedence
        if ($requestedVariant !== null) {
            $selected = $this->extractOptionsFromVariant($requestedVariant);
        }

        // Get all children (variants) of this product
        $children = $parentProduct->getChildren();
        $allVariants = [];
        if ($children !== null) {
            $allVariants = $children->getElements();
        }

        // Also consider the parent itself if it has no children (simple product)
        if (empty($allVariants)) {
            return $this->mapSimpleProduct($parentProduct, $context);
        }

        // Resolve effective selections via relaxation
        $effectiveSelected = $this->resolveSelections($selected, $preferences, $allVariants);

        // Filter variants matching effective selections
        $matchingVariants = $this->filterVariantsBySelections($allVariants, $effectiveSelected);

        // If no matching variants, try the featured variant
        if (empty($matchingVariants)) {
            $firstVariant = reset($allVariants);
            if ($firstVariant !== false) {
                $matchingVariants = [$firstVariant];
                $effectiveSelected = $this->extractOptionsFromVariant($firstVariant);
            }
        }

        // Build option availability signals
        $options = $this->buildOptionsWithAvailability($parentProduct, $allVariants, $effectiveSelected);

        // Build response
        return $this->mapProductDetail($parentProduct, $matchingVariants, $options, $effectiveSelected, $context);
    }

    /**
     * Resolve an identifier: try UUID, then productNumber, then name search.
     */
    private function resolveIdentifier(string $identifier, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        // 1. Try as UUID (product ID or variant ID)
        if (Uuid::isValid($identifier)) {
            $product = $this->loadProductById($identifier, $context);
            if ($product !== null) {
                return $product;
            }
        }

        // 2. Try as productNumber (SKU)
        $product = $this->loadProductByNumber($identifier, $context);
        if ($product !== null) {
            return $product;
        }

        // 3. Try name search
        $product = $this->loadProductByName($identifier, $context);
        if ($product !== null) {
            return $product;
        }

        return null;
    }

    private function loadProductById(string $id, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria = new Criteria([$id]);
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('cover.media');
        $criteria->addAssociation('media.media');
        $criteria->addAssociation('children.options.group');
        $criteria->addAssociation('children.cover.media');

        $result = $this->productRepository->search($criteria, $context);

        /** @var SalesChannelProductEntity|null $product */
        $product = $result->first();

        return $product;
    }

    private function loadProductWithChildren(string $id, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria = new Criteria([$id]);
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('cover.media');
        $criteria->addAssociation('media.media');
        $criteria->addAssociation('children.options.group');
        $criteria->addAssociation('children.cover.media');
        $criteria->addAssociation('children.media.media');
        $criteria->addAssociation('properties.group');

        $result = $this->productRepository->search($criteria, $context);

        /** @var SalesChannelProductEntity|null $product */
        $product = $result->first();

        return $product;
    }

    private function loadProductByNumber(string $number, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('productNumber', $number));
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('cover.media');
        $criteria->setLimit(1);

        $result = $this->productRepository->search($criteria, $context);

        /** @var SalesChannelProductEntity|null $product */
        $product = $result->first();

        return $product;
    }

    private function loadProductByName(string $name, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new ContainsFilter('name', $name));
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('cover.media');
        $criteria->setLimit(1);

        $result = $this->productRepository->search($criteria, $context);

        /** @var SalesChannelProductEntity|null $product */
        $product = $result->first();

        return $product;
    }

    /**
     * Determine how the identifier matched the product.
     */
    private function determineMatchType(string $inputId, SalesChannelProductEntity $product): string
    {
        // If the input is the variant's own ID or matches its SKU exactly, it's "exact"
        if ($product->getId() === $inputId) {
            // Direct ID match: if it's a variant, it's exact; if parent, it's featured
            return $product->getParentId() !== null ? 'exact' : 'featured';
        }

        if ($product->getProductNumber() === $inputId) {
            return 'exact';
        }

        // Name search or parent ID resolving to a featured variant
        return 'featured';
    }

    /**
     * Add input correlation to an already-found product.
     *
     * @param array<string, mixed> &$productData
     */
    private function addInputCorrelation(array &$productData, string $inputId, string $matchType): void
    {
        $productData['_inputs'][] = ['id' => $inputId, 'match' => $matchType];
    }

    /**
     * Map a product for batch lookup response.
     *
     * @return array<string, mixed>
     */
    private function mapProductForLookup(
        SalesChannelProductEntity $product,
        ?SalesChannelProductEntity $featuredVariant,
        SalesChannelContext $context,
    ): array {
        $currency = $context->getCurrency()->getIsoCode();
        $price = $product->getCurrencyPrice($context->getCurrency()->getId());
        $grossPrice = $price?->getGross();
        $amountInCents = $grossPrice !== null ? (int) round($grossPrice * 100) : 0;

        $mapped = [
            'id' => $product->getId(),
            'title' => $product->getTranslation('name') ?? $product->getName() ?? '',
            'description' => [
                'plain' => $product->getTranslation('description') ?? $product->getDescription() ?? '',
            ],
            'price_range' => [
                'min' => ['amount' => $amountInCents, 'currency' => $currency],
                'max' => ['amount' => $amountInCents, 'currency' => $currency],
            ],
        ];

        // Add product number as handle
        if ($product->getProductNumber()) {
            $mapped['handle'] = $product->getProductNumber();
        }

        // Add media
        $media = $this->extractMedia($product);
        if (!empty($media)) {
            $mapped['media'] = $media;
        }

        // Add options summary
        $options = $this->extractProductOptions($product);
        if (!empty($options)) {
            $mapped['options'] = $options;
        }

        // Add featured variant
        $variant = $featuredVariant ?? $this->getFeaturedVariant($product, $context);
        if ($variant !== null) {
            $variantPrice = $variant->getCurrencyPrice($context->getCurrency()->getId());
            $variantGross = $variantPrice?->getGross();
            $variantAmountInCents = $variantGross !== null ? (int) round($variantGross * 100) : $amountInCents;

            $variantData = [
                'id' => $variant->getId(),
                'sku' => $variant->getProductNumber() ?? '',
                'title' => $variant->getTranslation('name') ?? $variant->getName() ?? $mapped['title'],
                'description' => [
                    'plain' => $variant->getTranslation('description') ?? $variant->getDescription() ?? '',
                ],
                'price' => ['amount' => $variantAmountInCents, 'currency' => $currency],
                'availability' => ['available' => ($variant->getAvailableStock() ?? 0) > 0 || $variant->getIsCloseout() === false],
                'options' => $this->extractVariantOptions($variant),
            ];

            $mapped['variants'] = [$variantData];

            // Update price range to include variant prices
            $mapped['price_range']['min']['amount'] = min($amountInCents, $variantAmountInCents);
            $mapped['price_range']['max']['amount'] = max($amountInCents, $variantAmountInCents);
        } else {
            // Simple product: the product itself is the variant
            $mapped['variants'] = [[
                'id' => $product->getId(),
                'sku' => $product->getProductNumber() ?? '',
                'title' => $mapped['title'],
                'description' => $mapped['description'],
                'price' => ['amount' => $amountInCents, 'currency' => $currency],
                'availability' => ['available' => ($product->getAvailableStock() ?? 0) > 0 || $product->getIsCloseout() === false],
                'options' => [],
            ]];
        }

        return $mapped;
    }

    /**
     * Get the featured variant for a parent product.
     */
    private function getFeaturedVariant(SalesChannelProductEntity $product, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $children = $product->getChildren();
        if ($children === null || $children->count() === 0) {
            return null;
        }

        // Prefer available variants
        foreach ($children as $child) {
            if (($child->getAvailableStock() ?? 0) > 0 || $child->getIsCloseout() === false) {
                return $child;
            }
        }

        // Fallback to first child
        return $children->first();
    }

    /**
     * Extract media from a product.
     *
     * @return list<array{type: string, url: string, alt_text?: string}>
     */
    private function extractMedia(SalesChannelProductEntity $product): array
    {
        $media = [];

        $cover = $product->getCover();
        if ($cover !== null && $cover->getMedia() !== null) {
            $entry = [
                'type' => 'image',
                'url' => $cover->getMedia()->getUrl(),
            ];
            $alt = $cover->getMedia()->getAlt();
            if ($alt !== null && $alt !== '') {
                $entry['alt_text'] = $alt;
            }
            $media[] = $entry;
        }

        $productMedia = $product->getMedia();
        if ($productMedia !== null) {
            foreach ($productMedia as $mediaItem) {
                $m = $mediaItem->getMedia();
                if ($m !== null && ($cover === null || $m->getId() !== $cover->getMedia()?->getId())) {
                    $entry = [
                        'type' => 'image',
                        'url' => $m->getUrl(),
                    ];
                    $alt = $m->getAlt();
                    if ($alt !== null && $alt !== '') {
                        $entry['alt_text'] = $alt;
                    }
                    $media[] = $entry;
                }
            }
        }

        return $media;
    }

    /**
     * Extract option groups and values from a parent product (via its children).
     *
     * @return list<array{name: string, values: list<array{label: string}>}>
     */
    private function extractProductOptions(SalesChannelProductEntity $product): array
    {
        $children = $product->getChildren();
        if ($children === null || $children->count() === 0) {
            return [];
        }

        /** @var array<string, array{name: string, values: array<string, string>}> $groups */
        $groups = [];

        foreach ($children as $child) {
            $options = $child->getOptions();
            if ($options === null) {
                continue;
            }

            foreach ($options as $option) {
                $group = $option->getGroup();
                if ($group === null) {
                    continue;
                }

                $groupId = $group->getId();
                $groupName = $group->getTranslation('name') ?? $group->getName() ?? '';

                if (!isset($groups[$groupId])) {
                    $groups[$groupId] = [
                        'name' => $groupName,
                        'values' => [],
                    ];
                }

                $optionLabel = $option->getTranslation('name') ?? $option->getName() ?? '';
                $groups[$groupId]['values'][$option->getId()] = $optionLabel;
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $values = [];
            foreach ($group['values'] as $label) {
                $values[] = ['label' => $label];
            }
            $result[] = [
                'name' => $group['name'],
                'values' => $values,
            ];
        }

        return $result;
    }

    /**
     * Extract option selections from a variant.
     *
     * @return list<array{name: string, label: string}>
     */
    private function extractVariantOptions(SalesChannelProductEntity $variant): array
    {
        $options = $variant->getOptions();
        if ($options === null) {
            return [];
        }

        $result = [];
        foreach ($options as $option) {
            $group = $option->getGroup();
            $result[] = [
                'name' => $group !== null
                    ? ($group->getTranslation('name') ?? $group->getName() ?? '')
                    : '',
                'label' => $option->getTranslation('name') ?? $option->getName() ?? '',
            ];
        }

        return $result;
    }

    /**
     * Extract options from a variant for use as selected options.
     *
     * @return list<array{name: string, label: string}>
     */
    private function extractOptionsFromVariant(SalesChannelProductEntity $variant): array
    {
        return $this->extractVariantOptions($variant);
    }

    /**
     * Resolve selections with relaxation. If the exact combination of selected options
     * cannot be found among variants, relax from the END of preferences first.
     *
     * @param list<array{name: string, label: string}> $selected
     * @param list<string> $preferences
     * @param array<string, SalesChannelProductEntity> $allVariants
     *
     * @return list<array{name: string, label: string}>
     */
    private function resolveSelections(array $selected, array $preferences, array $allVariants): array
    {
        if (empty($selected)) {
            return [];
        }

        // Try with all selections first
        $matching = $this->filterVariantsBySelections($allVariants, $selected);
        if (!empty($matching)) {
            return $selected;
        }

        // Need to relax: drop options from the end of preferences
        // Build the preference order. Options not in preferences come after.
        $selectedByName = [];
        foreach ($selected as $sel) {
            $selectedByName[$sel['name']] = $sel;
        }

        // Order selected by preferences (items in preferences first, in order; others after)
        $ordered = [];
        foreach ($preferences as $prefName) {
            if (isset($selectedByName[$prefName])) {
                $ordered[] = $selectedByName[$prefName];
            }
        }
        // Add remaining selections not in preferences
        foreach ($selectedByName as $name => $sel) {
            if (!in_array($name, $preferences, true)) {
                $ordered[] = $sel;
            }
        }

        // Try progressively dropping from the end
        for ($i = count($ordered) - 1; $i >= 0; $i--) {
            $subset = array_slice($ordered, 0, $i);
            $matching = $this->filterVariantsBySelections($allVariants, $subset);
            if (!empty($matching)) {
                return $subset;
            }
        }

        // Nothing matched even with empty selection: return empty
        return [];
    }

    /**
     * Filter variants by selected options.
     *
     * @param array<string, SalesChannelProductEntity> $allVariants
     * @param list<array{name: string, label: string}> $selections
     *
     * @return list<SalesChannelProductEntity>
     */
    private function filterVariantsBySelections(array $allVariants, array $selections): array
    {
        if (empty($selections)) {
            return array_values($allVariants);
        }

        $matching = [];

        foreach ($allVariants as $variant) {
            if ($this->variantMatchesSelections($variant, $selections)) {
                $matching[] = $variant;
            }
        }

        return $matching;
    }

    /**
     * Check if a variant matches all given selections.
     *
     * @param list<array{name: string, label: string}> $selections
     */
    private function variantMatchesSelections(SalesChannelProductEntity $variant, array $selections): bool
    {
        $variantOptions = $this->extractVariantOptions($variant);

        // Index variant options by name
        $variantOptsByName = [];
        foreach ($variantOptions as $opt) {
            $variantOptsByName[$opt['name']] = $opt['label'];
        }

        // Each selection must match
        foreach ($selections as $sel) {
            $name = $sel['name'];
            $label = $sel['label'];

            if (!isset($variantOptsByName[$name]) || $variantOptsByName[$name] !== $label) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build options array with availability and exists signals.
     *
     * @param array<string, SalesChannelProductEntity> $allVariants
     * @param list<array{name: string, label: string}> $effectiveSelected
     *
     * @return list<array{name: string, values: list<array{label: string, available: bool, exists: bool}>}>
     */
    private function buildOptionsWithAvailability(
        SalesChannelProductEntity $parentProduct,
        array $allVariants,
        array $effectiveSelected,
    ): array {
        // Collect all option groups/values from all variants
        /** @var array<string, array{name: string, values: array<string, array{label: string, optionId: string}>}> $groups */
        $groups = [];

        foreach ($allVariants as $variant) {
            $options = $variant->getOptions();
            if ($options === null) {
                continue;
            }

            foreach ($options as $option) {
                $group = $option->getGroup();
                if ($group === null) {
                    continue;
                }

                $groupId = $group->getId();
                $groupName = $group->getTranslation('name') ?? $group->getName() ?? '';

                if (!isset($groups[$groupId])) {
                    $groups[$groupId] = [
                        'name' => $groupName,
                        'values' => [],
                    ];
                }

                $optionId = $option->getId();
                $optionLabel = $option->getTranslation('name') ?? $option->getName() ?? '';

                if (!isset($groups[$groupId]['values'][$optionId])) {
                    $groups[$groupId]['values'][$optionId] = [
                        'label' => $optionLabel,
                        'optionId' => $optionId,
                    ];
                }
            }
        }

        // For each option value, determine `available` and `exists`
        $result = [];

        foreach ($groups as $groupId => $group) {
            $values = [];

            foreach ($group['values'] as $optionId => $optionData) {
                // `exists`: does any variant exist with this option value + all OTHER currently selected options?
                // (excluding the current group's selection)
                $otherSelections = array_filter($effectiveSelected, fn($s) => $s['name'] !== $group['name']);
                $testSelection = array_values($otherSelections);
                $testSelection[] = ['name' => $group['name'], 'label' => $optionData['label']];

                $matchingVariants = $this->filterVariantsBySelections($allVariants, $testSelection);

                $exists = !empty($matchingVariants);
                $available = false;

                if ($exists) {
                    // Check if any matching variant is available (in stock)
                    foreach ($matchingVariants as $mv) {
                        if (($mv->getAvailableStock() ?? 0) > 0 || $mv->getIsCloseout() === false) {
                            $available = true;
                            break;
                        }
                    }
                }

                $values[] = [
                    'label' => $optionData['label'],
                    'available' => $available,
                    'exists' => $exists,
                ];
            }

            $result[] = [
                'name' => $group['name'],
                'values' => $values,
            ];
        }

        return $result;
    }

    /**
     * Map a simple product (no variants) to the detail response format.
     *
     * @return array<string, mixed>
     */
    private function mapSimpleProduct(SalesChannelProductEntity $product, SalesChannelContext $context): array
    {
        $currency = $context->getCurrency()->getIsoCode();
        $price = $product->getCurrencyPrice($context->getCurrency()->getId());
        $grossPrice = $price?->getGross();
        $amountInCents = $grossPrice !== null ? (int) round($grossPrice * 100) : 0;

        $mapped = [
            'id' => $product->getId(),
            'title' => $product->getTranslation('name') ?? $product->getName() ?? '',
            'description' => [
                'plain' => $product->getTranslation('description') ?? $product->getDescription() ?? '',
            ],
            'price_range' => [
                'min' => ['amount' => $amountInCents, 'currency' => $currency],
                'max' => ['amount' => $amountInCents, 'currency' => $currency],
            ],
            'variants' => [[
                'id' => $product->getId(),
                'sku' => $product->getProductNumber() ?? '',
                'title' => $product->getTranslation('name') ?? $product->getName() ?? '',
                'description' => [
                    'plain' => $product->getTranslation('description') ?? $product->getDescription() ?? '',
                ],
                'price' => ['amount' => $amountInCents, 'currency' => $currency],
                'availability' => ['available' => ($product->getAvailableStock() ?? 0) > 0 || $product->getIsCloseout() === false],
                'options' => [],
            ]],
        ];

        if ($product->getProductNumber()) {
            $mapped['handle'] = $product->getProductNumber();
        }

        $media = $this->extractMedia($product);
        if (!empty($media)) {
            $mapped['media'] = $media;
        }

        return $mapped;
    }

    /**
     * Map a product with variants and options for the get_product response.
     *
     * @param list<SalesChannelProductEntity> $matchingVariants
     * @param list<array{name: string, values: list<array{label: string, available: bool, exists: bool}>}> $options
     * @param list<array{name: string, label: string}> $effectiveSelected
     *
     * @return array<string, mixed>
     */
    private function mapProductDetail(
        SalesChannelProductEntity $parentProduct,
        array $matchingVariants,
        array $options,
        array $effectiveSelected,
        SalesChannelContext $context,
    ): array {
        $currency = $context->getCurrency()->getIsoCode();
        $price = $parentProduct->getCurrencyPrice($context->getCurrency()->getId());
        $grossPrice = $price?->getGross();
        $amountInCents = $grossPrice !== null ? (int) round($grossPrice * 100) : 0;

        // Compute price range from all children
        $minPrice = $amountInCents;
        $maxPrice = $amountInCents;
        $children = $parentProduct->getChildren();
        if ($children !== null) {
            foreach ($children as $child) {
                $childPrice = $child->getCurrencyPrice($context->getCurrency()->getId());
                $childGross = $childPrice?->getGross();
                if ($childGross !== null) {
                    $childCents = (int) round($childGross * 100);
                    $minPrice = min($minPrice, $childCents);
                    $maxPrice = max($maxPrice, $childCents);
                }
            }
        }

        $mapped = [
            'id' => $parentProduct->getId(),
            'title' => $parentProduct->getTranslation('name') ?? $parentProduct->getName() ?? '',
            'description' => [
                'plain' => $parentProduct->getTranslation('description') ?? $parentProduct->getDescription() ?? '',
            ],
            'price_range' => [
                'min' => ['amount' => $minPrice, 'currency' => $currency],
                'max' => ['amount' => $maxPrice, 'currency' => $currency],
            ],
        ];

        if ($parentProduct->getProductNumber()) {
            $mapped['handle'] = $parentProduct->getProductNumber();
        }

        $media = $this->extractMedia($parentProduct);
        if (!empty($media)) {
            $mapped['media'] = $media;
        }

        // Options with availability
        if (!empty($options)) {
            $mapped['options'] = $options;
        }

        // Effective selections
        if (!empty($effectiveSelected)) {
            $mapped['selected'] = $effectiveSelected;
        }

        // Matching variants
        $variants = [];
        foreach ($matchingVariants as $variant) {
            $variantPrice = $variant->getCurrencyPrice($context->getCurrency()->getId());
            $variantGross = $variantPrice?->getGross();
            $variantAmountInCents = $variantGross !== null ? (int) round($variantGross * 100) : 0;

            $variants[] = [
                'id' => $variant->getId(),
                'sku' => $variant->getProductNumber() ?? '',
                'title' => $variant->getTranslation('name') ?? $variant->getName() ?? $mapped['title'],
                'description' => [
                    'plain' => $variant->getTranslation('description') ?? $variant->getDescription() ?? '',
                ],
                'price' => ['amount' => $variantAmountInCents, 'currency' => $currency],
                'availability' => ['available' => ($variant->getAvailableStock() ?? 0) > 0 || $variant->getIsCloseout() === false],
                'options' => $this->extractVariantOptions($variant),
            ];
        }

        $mapped['variants'] = $variants;

        return $mapped;
    }
}
