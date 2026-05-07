<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Entity\UcpCheckoutSession;
use SwagUcp\Mapper\OrderMapper;
use SwagUcp\Repository\UcpCheckoutSessionRepository;

class OrderReadService
{
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly UcpCheckoutSessionRepository $sessionRepository,
        private readonly DiscoveryService $discoveryService,
    ) {
    }

    /**
     * Get an order by ID and map it to UCP format.
     *
     * @return array<string, mixed>|null
     */
    public function getOrder(string $orderId, SalesChannelContext $context): ?array
    {
        $order = $this->loadOrder($orderId, $context->getContext());

        if ($order === null) {
            return null;
        }

        // Find the UCP checkout session linked to this order
        $session = $this->findSessionByOrderId($orderId, $context->getContext());

        // Determine shop URL
        $shopUrl = $this->getShopUrl($context);

        return OrderMapper::mapOrder($order, $session, $shopUrl);
    }

    /**
     * Get the checkout session linked to an order, if any.
     */
    public function getSessionByOrderId(string $orderId, Context $context): ?UcpCheckoutSession
    {
        return $this->findSessionByOrderId($orderId, $context);
    }

    /**
     * Load a Shopware order with all necessary associations.
     */
    private function loadOrder(string $orderId, Context $context): ?OrderEntity
    {
        $criteria = new Criteria([$orderId]);

        // Load all associations needed for UCP mapping
        $criteria->addAssociation('lineItems.product');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.countryState');
        $criteria->addAssociation('deliveries.positions');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.stateMachineState');
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('stateMachineState');

        $result = $this->orderRepository->search($criteria, $context);

        return $result->first();
    }

    /**
     * Find the UCP checkout session associated with an order.
     */
    private function findSessionByOrderId(string $orderId, Context $context): ?UcpCheckoutSession
    {
        return $this->sessionRepository->findByOrderId($orderId, $context);
    }

    /**
     * Get the shop base URL from the sales channel context.
     */
    private function getShopUrl(SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();
        $domain = $domains?->first();

        return $domain?->getUrl() ?? '';
    }
}
