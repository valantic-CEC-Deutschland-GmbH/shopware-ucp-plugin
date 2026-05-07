<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractRegisterRoute;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use SwagUcp\Entity\UcpCheckoutSession;
use SwagUcp\Repository\UcpCheckoutSessionRepository;
use SwagUcp\Service\CartManagementService;
use SwagUcp\Ucp;

class CheckoutService
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly UcpCheckoutSessionRepository $sessionRepository,
        private readonly OrderService $orderService,
        private readonly PaymentProcessingService $paymentProcessingService,
        private readonly DiscoveryService $discoveryService,
        private readonly AbstractRegisterRoute $registerRoute,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly ?CartManagementService $cartManagementService = null,
    ) {
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @param list<array<string, mixed>> $capabilities
     */
    public function createSession(array $checkoutData, array $capabilities, SalesChannelContext $context): UcpCheckoutSession
    {
        // Cart-to-checkout conversion: if cart_id is provided, use cart contents
        $cartId = $checkoutData['cart_id'] ?? null;
        if ($cartId !== null && $this->cartManagementService !== null) {
            $ucpCart = $this->cartManagementService->loadUcpCart($cartId, $context);
            if ($ucpCart !== null) {
                // Use cart contents, ignoring overlapping fields in checkout payload
                $cartData = $ucpCart->cartData;
                if (isset($cartData['line_items'])) {
                    $checkoutData['line_items'] = $cartData['line_items'];
                }
                if (isset($cartData['context'])) {
                    $checkoutData['context'] = $cartData['context'];
                }
                if (isset($cartData['buyer'])) {
                    $checkoutData['buyer'] = $cartData['buyer'];
                }
            }
        }

        // Add UCP line items to the Shopware cart
        $this->addLineItemsToCart($checkoutData['line_items'] ?? [], $context);

        $session = new UcpCheckoutSession(
            id: $this->generateCheckoutId(),
            cartToken: $context->getToken(),
            status: 'incomplete',
            capabilities: $capabilities,
            checkoutData: $checkoutData,
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->sessionRepository->save($session, $context->getContext());

        return $session;
    }

    private function addLineItemsToCart(array $ucpLineItems, SalesChannelContext $context): void
    {
        $cart = $this->cartService->getCart($context->getToken(), $context);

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

    public function getSession(string $id, SalesChannelContext $context): UcpCheckoutSession
    {
        $session = $this->sessionRepository->get($id, $context->getContext());

        if (!$session) {
            throw new \RuntimeException("Checkout session not found: {$id}");
        }

        // Check expiration
        if ($session->expiresAt < new \DateTimeImmutable()) {
            $session->status = 'canceled';
            $this->sessionRepository->save($session, $context->getContext());
            throw new \RuntimeException("Checkout session expired: {$id}");
        }

        return $session;
    }

    /**
     * @param array<string, mixed> $checkoutData
     */
    public function updateSession(UcpCheckoutSession $session, array $checkoutData, SalesChannelContext $context): void
    {
        $session->checkoutData = array_merge($session->checkoutData, $checkoutData);
        $session->status = $this->determineStatus($session->checkoutData, $session->capabilities);

        $this->sessionRepository->save($session, $context->getContext());
    }

    /**
     * @param array<string, mixed>|null $paymentData
     */
    public function complete(UcpCheckoutSession $session, ?array $paymentData, SalesChannelContext $context): OrderEntity
    {
        if ($session->status !== 'ready_for_complete') {
            throw new \InvalidArgumentException('Checkout session is not ready for completion');
        }

        // Load cart before any context changes
        $cart = $this->cartService->getCart($context->getToken(), $context);

        $orderContext = $context;

        // Register guest customer from UCP buyer data if not logged in
        if (!$context->getCustomer()) {
            $orderContext = $this->registerGuestAndGetContext($session->checkoutData, $context);
            // Recalculate cart with new context (has customer now)
            $cart = $this->cartService->recalculate($cart, $orderContext);
        }

        // Place order directly with the cart object
        $dataBag = new RequestDataBag(['tos' => true]);
        $orderId = $this->cartService->order($cart, $orderContext, $dataBag);

        $order = new OrderEntity();
        $order->setId($orderId);

        // Update session
        $session->status = 'completed';
        $session->orderId = $orderId;
        $this->sessionRepository->save($session, $context->getContext());

        return $order;
    }

    private function registerGuestAndGetContext(array $checkoutData, SalesChannelContext $context): SalesChannelContext
    {
        $buyer = $checkoutData['buyer'] ?? [];
        $fulfillment = $checkoutData['fulfillment']['methods'][0]['destinations'][0] ?? [];

        $countryId = $this->resolveCountryId($fulfillment['address_country'] ?? 'DE', $context);

        $domains = $context->getSalesChannel()->getDomains();
        $storefrontUrl = $domains?->first()?->getUrl() ?? '';

        $oldToken = $context->getToken();

        // Load the cart before registration (registration replaces the token)
        $cart = $this->cartService->getCart($oldToken, $context);

        $data = new RequestDataBag([
            'guest' => true,
            'email' => $buyer['email'] ?? '',
            'firstName' => $buyer['first_name'] ?? 'Guest',
            'lastName' => $buyer['last_name'] ?? 'Customer',
            'storefrontUrl' => $storefrontUrl,
            'acceptedDataProtection' => true,
            'billingAddress' => new RequestDataBag([
                'street' => $fulfillment['street_address'] ?? '-',
                'zipcode' => $fulfillment['postal_code'] ?? '00000',
                'city' => $fulfillment['address_locality'] ?? '-',
                'countryId' => $countryId,
            ]),
        ]);

        $customerResponse = $this->registerRoute->register($data, $context, false);
        $customer = $customerResponse->getCustomer();

        // Build a new SalesChannelContext with the registered guest customer
        $newContext = $this->contextService->get(
            new SalesChannelContextServiceParameters(
                $context->getSalesChannelId(),
                $context->getToken(),
                $context->getLanguageId(),
                $context->getCurrencyId(),
                $context->getDomainId(),
                null,
                $customer->getId()
            )
        );

        // Recalculate and persist the cart under the new context token
        $this->cartService->setCart($cart);
        $this->cartService->recalculate($cart, $newContext);

        return $newContext;
    }

    private function resolveCountryId(string $iso, SalesChannelContext $context): string
    {
        $countries = $context->getSalesChannel()->getCountries();
        if ($countries) {
            foreach ($countries as $country) {
                if ($country->getIso() === $iso) {
                    return $country->getId();
                }
            }
        }

        return $context->getSalesChannel()->getCountryId();
    }

    /**
     * Get the current Shopware cart for the given context.
     */
    public function getCart(SalesChannelContext $context): \Shopware\Core\Checkout\Cart\Cart
    {
        return $this->cartService->getCart($context->getToken(), $context);
    }

    /**
     * Persist updated session data (e.g. after discount application or consent updates).
     */
    public function persistSession(UcpCheckoutSession $session, SalesChannelContext $context): void
    {
        $this->sessionRepository->save($session, $context->getContext());
    }

    public function cancel(UcpCheckoutSession $session, SalesChannelContext $context): void
    {
        $session->status = 'canceled';
        $this->sessionRepository->save($session, $context->getContext());
    }

    /**
     * Delegates to DiscoveryService (no circular dependency - DiscoveryService doesn't depend on CheckoutService).
     *
     * @return list<array<string, string>>
     */
    public function getBusinessCapabilities(string $salesChannelId): array
    {
        return $this->discoveryService->getCapabilities($salesChannelId);
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @param list<array<string, mixed>> $capabilities
     */
    private function determineStatus(array $checkoutData, array $capabilities): string
    {
        $hasBuyerEmail = isset($checkoutData['buyer']['email']) && !empty($checkoutData['buyer']['email']);

        if (!$hasBuyerEmail) {
            return 'incomplete';
        }

        // Check fulfillment if capability is active
        if (Ucp::hasCapability($capabilities, Ucp::CAPABILITY_FULFILLMENT)) {
            $hasFulfillmentData = isset($checkoutData['fulfillment']['methods'])
                && \count($checkoutData['fulfillment']['methods']) > 0;

            if (!$hasFulfillmentData) {
                return 'incomplete';
            }
        }

        return 'ready_for_complete';
    }

    private function generateCheckoutId(): string
    {
        return 'chk_' . bin2hex(random_bytes(16));
    }
}
