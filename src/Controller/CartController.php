<?php

declare(strict_types=1);

namespace SwagUcp\Controller;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use SwagUcp\Service\AgentAuthorizationService;
use SwagUcp\Service\CartManagementService;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\ResponseSigningService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class CartController
{
    public function __construct(
        private readonly CartManagementService $cartManagementService,
        private readonly AgentAuthorizationService $agentAuthorizationService,
        private readonly DiscoveryService $discoveryService,
        private readonly ResponseSigningService $responseSigningService,
    ) {
    }

    #[Route(path: '/ucp/carts', name: 'frontend.ucp.cart.create', methods: ['POST'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function createCart(Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $authResult = $this->authorizeAgent($request, $context);
            if (!$authResult->isAllowed()) {
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            $cartData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            $result = $this->cartManagementService->createCart($cartData, $context);

            $result['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $this->getCartCapabilities($context),
            ];

            return $this->signedResponse($result, Response::HTTP_CREATED, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/ucp/carts/{id}', name: 'frontend.ucp.cart.get', methods: ['GET'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function getCart(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $authResult = $this->authorizeAgent($request, $context);
            if (!$authResult->isAllowed()) {
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            $result = $this->cartManagementService->getCart($id, $context);

            if ($result === null) {
                return $this->notFoundResponse($context);
            }

            $result['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $this->getCartCapabilities($context),
            ];

            return $this->signedResponse($result, Response::HTTP_OK, $context);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/ucp/carts/{id}', name: 'frontend.ucp.cart.update', methods: ['PUT'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function updateCart(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $authResult = $this->authorizeAgent($request, $context);
            if (!$authResult->isAllowed()) {
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            $cartData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            $result = $this->cartManagementService->updateCart($id, $cartData, $context);

            if ($result === null) {
                return $this->notFoundResponse($context);
            }

            $result['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $this->getCartCapabilities($context),
            ];

            return $this->signedResponse($result, Response::HTTP_OK, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/ucp/carts/{id}/cancel', name: 'frontend.ucp.cart.cancel', methods: ['POST'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function cancelCart(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $authResult = $this->authorizeAgent($request, $context);
            if (!$authResult->isAllowed()) {
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            $result = $this->cartManagementService->cancelCart($id, $context);

            if ($result === null) {
                return $this->notFoundResponse($context);
            }

            $result['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $this->getCartCapabilities($context),
            ];

            return $this->signedResponse($result, Response::HTTP_OK, $context);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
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

    private function authorizeAgent(Request $request, SalesChannelContext $context): \SwagUcp\Service\AuthorizationResult
    {
        return $this->agentAuthorizationService->authorizeRequest(
            $request->headers->get('UCP-Agent'),
            $request->headers->get('Request-Signature'),
            $request->getContent(),
            $context->getSalesChannelId()
        );
    }

    /**
     * @return array<string, list<array<string, string>>>
     */
    private function getCartCapabilities(SalesChannelContext $context): array
    {
        $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());
        $capabilities = $this->discoveryService->getCapabilities($context->getSalesChannelId());

        // Build capabilities map for the response envelope
        $capMap = [];
        foreach ($capabilities as $cap) {
            $capMap[$cap['name']] = [['version' => $cap['version']]];
        }

        return $capMap;
    }

    /**
     * Return a UCP-compliant not_found response (HTTP 200 with error status in envelope).
     */
    private function notFoundResponse(SalesChannelContext $context): JsonResponse
    {
        $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());

        $domains = $context->getSalesChannel()->getDomains();
        $continueUrl = $domains?->first()?->getUrl() ?? '';

        return new JsonResponse([
            'ucp' => [
                'version' => $version,
                'status' => 'error',
                'capabilities' => $this->getCartCapabilities($context),
            ],
            'messages' => [
                [
                    'type' => 'error',
                    'code' => 'not_found',
                    'content' => 'Cart not found or has expired',
                    'severity' => 'unrecoverable',
                ],
            ],
            'continue_url' => $continueUrl,
        ]);
    }

    private function errorResponse(string $code, string $message, int $statusCode): JsonResponse
    {
        return new JsonResponse([
            'status' => 'error',
            'messages' => [
                [
                    'type' => 'error',
                    'code' => $code,
                    'content' => $message,
                    'severity' => 'recoverable',
                ],
            ],
        ], $statusCode);
    }
}
