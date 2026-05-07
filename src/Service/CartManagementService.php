<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Entity\UcpCart;
use SwagUcp\Mapper\CartMapper;
use SwagUcp\Repository\UcpCartRepository;

class CartManagementService
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly UcpCartRepository $cartRepository,
        private readonly DiscoveryService $discoveryService,
    ) {
    }

    /**
     * Create a new UCP cart session.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function createCart(array $data, SalesChannelContext $context): array
    {
        $cartId = $this->generateCartId();

        // Create and populate the Shopware cart
        $cart = $this->cartService->getCart($context->getToken(), $context);
        $this->addLineItemsToCart($data['line_items'] ?? [], $context);

        // Reload cart after adding items to get calculated prices
        $cart = $this->cartService->getCart($context->getToken(), $context);

        $ucpCart = new UcpCart(
            id: $cartId,
            cartToken: $context->getToken(),
            cartData: $data,
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->cartRepository->save($ucpCart, $context->getContext());

        return CartMapper::mapCart($cart, $ucpCart, $context);
    }

    /**
     * Get an existing UCP cart by ID.
     *
     * @return array<string, mixed>|null
     */
    public function getCart(string $id, SalesChannelContext $context): ?array
    {
        $ucpCart = $this->cartRepository->findById($id, $context->getContext());

        if ($ucpCart === null) {
            return null;
        }

        // Check expiration
        if ($ucpCart->expiresAt < new \DateTimeImmutable()) {
            $this->cartRepository->delete($id, $context->getContext());

            return null;
        }

        $cart = $this->cartService->getCart($ucpCart->cartToken, $context);

        return CartMapper::mapCart($cart, $ucpCart, $context);
    }

    /**
     * Update an existing UCP cart (full replacement).
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    public function updateCart(string $id, array $data, SalesChannelContext $context): ?array
    {
        $ucpCart = $this->cartRepository->findById($id, $context->getContext());

        if ($ucpCart === null) {
            return null;
        }

        // Check expiration
        if ($ucpCart->expiresAt < new \DateTimeImmutable()) {
            $this->cartRepository->delete($id, $context->getContext());

            return null;
        }

        // Clear existing cart line items and rebuild
        $cart = $this->cartService->getCart($ucpCart->cartToken, $context);
        $existingLineItemIds = [];
        foreach ($cart->getLineItems() as $lineItem) {
            $existingLineItemIds[] = $lineItem->getId();
        }
        foreach ($existingLineItemIds as $lineItemId) {
            $this->cartService->remove($cart, $lineItemId, $context);
        }

        // Add new line items directly to the loaded cart
        $this->addLineItemsToExistingCart($cart, $data['line_items'] ?? [], $context);

        // Reload cart after modifications
        $cart = $this->cartService->getCart($ucpCart->cartToken, $context);

        // Update stored cart data
        $updatedCart = new UcpCart(
            id: $ucpCart->id,
            cartToken: $ucpCart->cartToken,
            cartData: $data,
            expiresAt: $ucpCart->expiresAt,
            createdAt: $ucpCart->createdAt,
        );

        $this->cartRepository->save($updatedCart, $context->getContext());

        return CartMapper::mapCart($cart, $updatedCart, $context);
    }

    /**
     * Cancel a UCP cart. Returns the final state before deletion.
     *
     * @return array<string, mixed>|null
     */
    public function cancelCart(string $id, SalesChannelContext $context): ?array
    {
        $ucpCart = $this->cartRepository->findById($id, $context->getContext());

        if ($ucpCart === null) {
            return null;
        }

        // Get the final cart state before deletion
        $cart = $this->cartService->getCart($ucpCart->cartToken, $context);
        $result = CartMapper::mapCart($cart, $ucpCart, $context);

        // Delete the UCP cart
        $this->cartRepository->delete($id, $context->getContext());

        return $result;
    }

    /**
     * Load a UcpCart entity by ID (used for cart-to-checkout conversion).
     */
    public function loadUcpCart(string $id, SalesChannelContext $context): ?UcpCart
    {
        $ucpCart = $this->cartRepository->findById($id, $context->getContext());

        if ($ucpCart === null) {
            return null;
        }

        // Check expiration
        if ($ucpCart->expiresAt < new \DateTimeImmutable()) {
            return null;
        }

        return $ucpCart;
    }

    /**
     * @param list<array<string, mixed>> $ucpLineItems
     */
    private function addLineItemsToCart(array $ucpLineItems, SalesChannelContext $context): void
    {
        $cart = $this->cartService->getCart($context->getToken(), $context);
        $this->addLineItemsToExistingCart($cart, $ucpLineItems, $context);
    }

    /**
     * @param list<array<string, mixed>> $ucpLineItems
     */
    private function addLineItemsToExistingCart(Cart $cart, array $ucpLineItems, SalesChannelContext $context): void
    {
        $lineItems = [];
        foreach ($ucpLineItems as $ucpItem) {
            $item = $ucpItem['item'] ?? [];
            $productId = $item['id'] ?? null;
            $quantity = $ucpItem['quantity'] ?? 1;

            if (!$productId) {
                continue;
            }

            $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, $quantity);
            $lineItem->setStackable(true);
            $lineItem->setRemovable(true);
            $lineItems[] = $lineItem;
        }

        if ($lineItems) {
            $this->cartService->add($cart, $lineItems, $context);
        }
    }

    private function generateCartId(): string
    {
        return 'cart_' . bin2hex(random_bytes(8));
    }
}
