<?php

declare(strict_types=1);

namespace SwagUcp\Controller;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use SwagUcp\Service\AgentAuthorizationService;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\OrderReadService;
use SwagUcp\Service\ResponseSigningService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class OrderController
{
    private const UCP_VERSION = '2026-01-11';

    public function __construct(
        private readonly OrderReadService $orderReadService,
        private readonly AgentAuthorizationService $agentAuthorizationService,
        private readonly DiscoveryService $discoveryService,
        private readonly ResponseSigningService $responseSigningService,
    ) {
    }

    #[Route(path: '/ucp/orders/{id}', name: 'frontend.ucp.order.get', methods: ['GET'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function getOrder(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            // Authorize the agent
            $authResult = $this->agentAuthorizationService->authorizeRequest(
                $request->headers->get('UCP-Agent'),
                $request->headers->get('Request-Signature'),
                $request->getContent(),
                $context->getSalesChannelId()
            );

            if (!$authResult->isAllowed()) {
                return $this->ucpErrorResponse(
                    'unauthorized',
                    'Not authorized to access this order.',
                    'unrecoverable',
                    $context,
                    Response::HTTP_FORBIDDEN
                );
            }

            // Verify the requesting agent placed this order (via checkout session)
            $session = $this->orderReadService->getSessionByOrderId($id, $context->getContext());

            if ($session !== null) {
                $requestAgentHeader = $request->headers->get('UCP-Agent', '');
                $sessionAgentHeader = $session->checkoutData['_agent_header'] ?? null;

                // If the session tracked an agent header, verify it matches
                if ($sessionAgentHeader !== null && $sessionAgentHeader !== $requestAgentHeader) {
                    return $this->ucpErrorResponse(
                        'unauthorized',
                        'Not authorized to access this order.',
                        'unrecoverable',
                        $context,
                        Response::HTTP_FORBIDDEN
                    );
                }
            }

            // Get order data in UCP format
            $ucpOrder = $this->orderReadService->getOrder($id, $context);

            if ($ucpOrder === null) {
                return $this->ucpErrorResponse(
                    'not_found',
                    'Order not found.',
                    'unrecoverable',
                    $context,
                    Response::HTTP_NOT_FOUND
                );
            }

            // Add UCP metadata
            $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());
            $ucpOrder['ucp'] = [
                'version' => $version,
                'capabilities' => [
                    'dev.ucp.shopping.order' => [['version' => $version]],
                ],
            ];

            return $this->signedResponse($ucpOrder, Response::HTTP_OK, $context);
        } catch (\Exception $e) {
            return $this->ucpErrorResponse(
                'internal_error',
                'An error occurred: ' . $e->getMessage(),
                'unrecoverable',
                $context,
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Create a signed JSON response with RFC 9421 headers.
     */
    private function signedResponse(array $data, int $status, SalesChannelContext $context): JsonResponse
    {
        return $this->responseSigningService->createSignedJsonResponse(
            $data,
            $status,
            $context->getSalesChannelId(),
        );
    }

    /**
     * Build a UCP-spec-compliant error response.
     *
     * Per UCP order spec, errors include ucp metadata and messages array.
     */
    private function ucpErrorResponse(
        string $code,
        string $message,
        string $severity,
        SalesChannelContext $context,
        int $httpStatus
    ): JsonResponse {
        $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());

        return new JsonResponse([
            'ucp' => [
                'version' => $version,
                'status' => 'error',
                'capabilities' => [
                    'dev.ucp.shopping.order' => [['version' => $version]],
                ],
            ],
            'messages' => [
                [
                    'type' => 'error',
                    'code' => $code,
                    'severity' => $severity,
                    'content' => $message,
                ],
            ],
        ], $httpStatus);
    }
}
