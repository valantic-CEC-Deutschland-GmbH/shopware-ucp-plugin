<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class DiscountService
{
    public function __construct(
        private readonly CartService $cartService,
    ) {
    }

    /**
     * Apply discount codes to a Shopware cart and return the UCP-formatted discount result.
     *
     * Uses replacement semantics: any previously applied promotion codes are removed,
     * and the new set of codes is applied from scratch.
     *
     * @param list<string> $codes
     *
     * @return array{codes: list<string>, applied: list<array<string, mixed>>, messages: list<array<string, mixed>>}
     */
    public function applyDiscountCodes(array $codes, Cart $cart, SalesChannelContext $context): array
    {
        // Remove existing promotion line items (replacement semantics)
        $this->removeExistingPromotions($cart, $context);

        // Add each code as a promotion line item
        foreach ($codes as $code) {
            $promotionLineItem = $this->createPromotionLineItem($code);
            $this->cartService->add($cart, [$promotionLineItem], $context);
        }

        // Recalculate to trigger Shopware's PromotionProcessor
        $cart = $this->cartService->recalculate($cart, $context);

        // Analyze results: which codes were applied, which were rejected
        return $this->buildDiscountResult($codes, $cart);
    }

    /**
     * Remove all existing promotion line items from the cart.
     */
    private function removeExistingPromotions(Cart $cart, SalesChannelContext $context): void
    {
        $promotionIds = [];
        foreach ($cart->getLineItems()->getFlat() as $lineItem) {
            if ($lineItem->getType() === PromotionProcessor::LINE_ITEM_TYPE) {
                $promotionIds[] = $lineItem->getId();
            }
        }

        foreach ($promotionIds as $id) {
            $this->cartService->remove($cart, $id, $context);
        }
    }

    /**
     * Create a Shopware promotion placeholder line item for a discount code.
     */
    private function createPromotionLineItem(string $code): LineItem
    {
        // Shopware uses a placeholder line item with type 'promotion' and the code as referencedId.
        // The PromotionProcessor picks these up during cart calculation and resolves them.
        $lineItem = new LineItem(
            $code,
            PromotionProcessor::LINE_ITEM_TYPE,
            $code,
            1
        );
        $lineItem->setStackable(false);
        $lineItem->setRemovable(true);
        $lineItem->setGood(false);

        // Mark as a placeholder code so Shopware's promotion processor will resolve it
        $lineItem->setPayloadValue('code', $code);

        return $lineItem;
    }

    /**
     * Analyze the recalculated cart and build a UCP discount result.
     *
     * @param list<string> $submittedCodes
     *
     * @return array{codes: list<string>, applied: list<array<string, mixed>>, messages: list<array<string, mixed>>}
     */
    private function buildDiscountResult(array $submittedCodes, Cart $cart): array
    {
        $applied = [];
        $messages = [];
        $appliedCodes = [];

        // Scan cart line items for applied promotions
        foreach ($cart->getLineItems()->getFlat() as $lineItem) {
            if ($lineItem->getType() !== PromotionProcessor::LINE_ITEM_TYPE) {
                continue;
            }

            $price = $lineItem->getPrice();
            if ($price === null) {
                continue;
            }

            // Shopware gives promotions a negative total price
            $discountAmount = (int) abs(round($price->getTotalPrice() * 100));
            if ($discountAmount <= 0) {
                continue;
            }

            $payload = $lineItem->getPayload();
            $code = $payload['code'] ?? null;
            $isAutomatic = empty($code);

            $appliedDiscount = [
                'title' => $lineItem->getLabel() ?? ($code ? "Discount {$code}" : 'Automatic Discount'),
                'amount' => $discountAmount,
            ];

            if ($code) {
                $appliedDiscount['code'] = $code;
                $appliedCodes[] = strtoupper($code);
            }

            if ($isAutomatic) {
                $appliedDiscount['automatic'] = true;
            }

            // Map Shopware discount composition to UCP allocation method
            $appliedDiscount['method'] = $this->resolveAllocationMethod($lineItem);

            // Build allocations from Shopware's composition data
            $allocations = $this->buildAllocations($lineItem, $cart);
            if (!empty($allocations)) {
                $appliedDiscount['allocations'] = $allocations;
            }

            $applied[] = $appliedDiscount;
        }

        // Determine which submitted codes were rejected
        foreach ($submittedCodes as $index => $code) {
            $codeUpper = strtoupper($code);
            if (!in_array($codeUpper, $appliedCodes, true)) {
                // Determine the rejection reason from cart errors/notifications
                $rejectionCode = $this->determineRejectionCode($code, $cart);
                $messages[] = [
                    'type' => 'warning',
                    'code' => $rejectionCode,
                    'path' => sprintf('$.discounts.codes[%d]', $index),
                    'content' => sprintf("Code '%s' could not be applied", $code),
                ];
            }
        }

        // Also check for automatic promotions that Shopware applied independently
        $cartExtensions = $cart->getExtensions();
        if (isset($cartExtensions['promotions'])) {
            // Automatic promotions are already captured above via line items
        }

        return [
            'codes' => $submittedCodes,
            'applied' => $applied,
            'messages' => $messages,
        ];
    }

    /**
     * Resolve the UCP allocation method from a Shopware promotion line item.
     */
    private function resolveAllocationMethod(LineItem $lineItem): string
    {
        $payload = $lineItem->getPayload();

        // Shopware promotions use discountScope / discountType in payload
        $discountType = $payload['discountType'] ?? '';

        // Shopware: 'percentage' on each item = 'each', fixed/absolute across items = 'across'
        if ($discountType === 'percentage') {
            return 'each';
        }

        return 'across';
    }

    /**
     * Build UCP allocations from Shopware's line item composition.
     *
     * @return list<array{path: string, amount: int}>
     */
    private function buildAllocations(LineItem $lineItem, Cart $cart): array
    {
        $allocations = [];
        $price = $lineItem->getPrice();

        if ($price === null) {
            return [];
        }

        $composition = $lineItem->getPayloadValue('composition');
        if (is_array($composition)) {
            // Map Shopware composition items to UCP allocations
            $productLineItems = $cart->getLineItems()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE);
            $productIds = array_values(array_map(fn(LineItem $li) => $li->getId(), $productLineItems->getElements()));

            foreach ($composition as $entry) {
                $productId = $entry['id'] ?? null;
                $discount = $entry['discount'] ?? 0;

                if ($productId === null) {
                    continue;
                }

                $index = array_search($productId, $productIds, true);
                if ($index === false) {
                    continue;
                }

                $allocations[] = [
                    'path' => sprintf('$.line_items[%d]', $index),
                    'amount' => (int) abs(round($discount * 100)),
                ];
            }
        }

        // If no composition data, create a single allocation for the total amount
        if (empty($allocations)) {
            $totalDiscount = (int) abs(round($price->getTotalPrice() * 100));
            if ($totalDiscount > 0) {
                $allocations[] = [
                    'path' => '$.line_items[0]',
                    'amount' => $totalDiscount,
                ];
            }
        }

        return $allocations;
    }

    /**
     * Determine the UCP rejection code for a failed discount code.
     */
    private function determineRejectionCode(string $code, Cart $cart): string
    {
        // Check cart errors for specific promotion error types
        foreach ($cart->getErrors() as $error) {
            $errorMessage = strtolower($error->getMessage());
            $errorCode = strtolower(method_exists($error, 'getCode') ? (string) $error->getCode() : '');

            if (str_contains($errorMessage, strtolower($code)) || str_contains($errorCode, strtolower($code))) {
                if (str_contains($errorMessage, 'expired') || str_contains($errorMessage, 'expir')) {
                    return 'discount_code_expired';
                }
                if (str_contains($errorMessage, 'already') || str_contains($errorMessage, 'duplicate')) {
                    return 'discount_code_already_applied';
                }
                if (str_contains($errorMessage, 'combin') || str_contains($errorMessage, 'exclusive')) {
                    return 'discount_code_combination_disallowed';
                }
                if (str_contains($errorMessage, 'login') || str_contains($errorMessage, 'logged')) {
                    return 'discount_code_user_not_logged_in';
                }
                if (str_contains($errorMessage, 'eligible') || str_contains($errorMessage, 'eligib')) {
                    return 'discount_code_user_ineligible';
                }
            }
        }

        // Default: code is invalid / not found
        return 'discount_code_invalid';
    }

    /**
     * Calculate the total discount amount for items (items_discount) from applied promotions.
     *
     * @return int Total items discount amount in cents (positive value)
     */
    public function calculateItemsDiscount(Cart $cart): int
    {
        $totalDiscount = 0;

        foreach ($cart->getLineItems()->getFlat() as $lineItem) {
            if ($lineItem->getType() !== PromotionProcessor::LINE_ITEM_TYPE) {
                continue;
            }

            $price = $lineItem->getPrice();
            if ($price === null) {
                continue;
            }

            // Shopware discount prices are negative
            $totalDiscount += (int) abs(round($price->getTotalPrice() * 100));
        }

        return $totalDiscount;
    }
}
