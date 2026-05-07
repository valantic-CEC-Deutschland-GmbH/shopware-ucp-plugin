<?php

declare(strict_types=1);

namespace SwagUcp\Controller;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use SwagUcp\Service\AgentAuthorizationService;
use SwagUcp\Service\CatalogLookupService;
use SwagUcp\Service\CatalogSearchService;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\ResponseSigningService;
use SwagUcp\Ucp;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UCP Catalog endpoints.
 *
 * Implements the dev.ucp.shopping.catalog.search and dev.ucp.shopping.catalog.lookup capabilities.
 *
 * @see https://ucp.dev/specification/catalog/search
 * @see https://ucp.dev/specification/catalog/lookup
 * @see https://ucp.dev/specification/catalog/rest
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class CatalogController
{
    public function __construct(
        private readonly CatalogSearchService $catalogSearchService,
        private readonly CatalogLookupService $catalogLookupService,
        private readonly AgentAuthorizationService $agentAuthorizationService,
        private readonly DiscoveryService $discoveryService,
        private readonly ResponseSigningService $responseSigningService,
    ) {
    }

    /**
     * POST /ucp/catalog/search — Search for products using UCP catalog search.
     */
    #[Route(
        path: '/ucp/catalog/search',
        name: 'frontend.ucp.catalog.search',
        methods: ['POST'],
        defaults: ['auth_required' => false, 'XmlHttpRequest' => true]
    )]
    public function search(Request $request, SalesChannelContext $context): JsonResponse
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
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            // Parse JSON body
            $searchData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Validate that at least one search input is present (query or filters)
            $hasQuery = isset($searchData['query']) && $searchData['query'] !== '';
            $hasFilters = isset($searchData['filters']) && !empty($searchData['filters']);
            $hasPagination = isset($searchData['pagination']);

            if (!$hasQuery && !$hasFilters && !$hasPagination) {
                return $this->errorResponse(
                    'invalid_request',
                    'Search request must include at least one of: query, filters, or pagination',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // Execute search
            $result = $this->catalogSearchService->search($searchData, $context);

            // Build UCP envelope
            $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());
            $response = [
                'ucp' => [
                    'version' => $version,
                    'capabilities' => [
                        Ucp::CAPABILITY_CATALOG_SEARCH => [
                            ['version' => $version],
                        ],
                    ],
                ],
                'products' => $result['products'],
                'pagination' => $result['pagination'],
            ];

            return $this->signedResponse($response, Response::HTTP_OK, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * POST /ucp/catalog/lookup — Batch lookup products by identifier.
     *
     * Resolves identifiers (product ID, variant ID, SKU, name) to products.
     * Products not found are omitted from the response with optional info messages.
     *
     * @see https://ucp.dev/specification/catalog/lookup#batch-lookup-lookup_catalog
     */
    #[Route(
        path: '/ucp/catalog/lookup',
        name: 'frontend.ucp.catalog.lookup',
        methods: ['POST'],
        defaults: ['auth_required' => false, 'XmlHttpRequest' => true]
    )]
    public function lookup(Request $request, SalesChannelContext $context): JsonResponse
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
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            // Parse JSON body
            $lookupData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Validate required fields
            if (!isset($lookupData['ids']) || !\is_array($lookupData['ids']) || empty($lookupData['ids'])) {
                return $this->errorResponse('invalid_request', 'ids array is required and must not be empty', Response::HTTP_BAD_REQUEST);
            }

            // Enforce batch size limit
            if (\count($lookupData['ids']) > 50) {
                return $this->errorResponse('request_too_large', 'Maximum batch size is 50 identifiers', Response::HTTP_BAD_REQUEST);
            }

            // Execute batch lookup
            $result = $this->catalogLookupService->batchLookup($lookupData['ids'], $context);

            // Build UCP envelope
            $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());
            $response = [
                'ucp' => [
                    'version' => $version,
                    'capabilities' => [
                        Ucp::CAPABILITY_CATALOG_LOOKUP => [
                            ['version' => $version],
                        ],
                    ],
                ],
                'products' => $result['products'],
            ];

            // Add not-found messages
            if (!empty($result['notFound'])) {
                $messages = [];
                foreach ($result['notFound'] as $notFoundId) {
                    $messages[] = [
                        'type' => 'info',
                        'code' => 'not_found',
                        'content' => $notFoundId,
                    ];
                }
                $response['messages'] = $messages;
            }

            return $this->signedResponse($response, Response::HTTP_OK, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * POST /ucp/catalog/product — Get full product detail by identifier.
     *
     * Returns a singular product object with complete context including
     * interactive variant selection and availability signals.
     *
     * @see https://ucp.dev/specification/catalog/lookup#get-product-get_product
     */
    #[Route(
        path: '/ucp/catalog/product',
        name: 'frontend.ucp.catalog.product',
        methods: ['POST'],
        defaults: ['auth_required' => false, 'XmlHttpRequest' => true]
    )]
    public function product(Request $request, SalesChannelContext $context): JsonResponse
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
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            // Parse JSON body
            $productData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Validate required fields
            if (!isset($productData['id']) || $productData['id'] === '') {
                return $this->errorResponse('invalid_request', 'id is required', Response::HTTP_BAD_REQUEST);
            }

            $selected = $productData['selected'] ?? [];
            $preferences = $productData['preferences'] ?? [];

            // Validate selected format
            foreach ($selected as $sel) {
                if (!isset($sel['name']) || !isset($sel['label'])) {
                    return $this->errorResponse(
                        'invalid_request',
                        'Each selected item must have "name" and "label" fields',
                        Response::HTTP_BAD_REQUEST
                    );
                }
            }

            // Check for duplicate option names in selected
            $selectedNames = array_column($selected, 'name');
            if (\count($selectedNames) !== \count(array_unique($selectedNames))) {
                return $this->errorResponse(
                    'invalid_request',
                    'Each option name in selected must appear at most once',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // Execute product lookup
            $product = $this->catalogLookupService->getProduct(
                $productData['id'],
                $selected,
                $preferences,
                $context,
            );

            $version = $this->discoveryService->getUcpVersion($context->getSalesChannelId());

            if ($product === null) {
                // Product not found — application error per UCP spec
                return $this->signedResponse([
                    'ucp' => [
                        'version' => $version,
                        'status' => 'error',
                        'capabilities' => [
                            Ucp::CAPABILITY_CATALOG_LOOKUP => [
                                ['version' => $version],
                            ],
                        ],
                    ],
                    'messages' => [
                        [
                            'type' => 'error',
                            'code' => 'not_found',
                            'content' => 'Product not found: ' . $productData['id'],
                            'severity' => 'unrecoverable',
                        ],
                    ],
                ], Response::HTTP_OK, $context);
            }

            // Build UCP envelope
            $response = [
                'ucp' => [
                    'version' => $version,
                    'capabilities' => [
                        Ucp::CAPABILITY_CATALOG_LOOKUP => [
                            ['version' => $version],
                        ],
                    ],
                ],
                'product' => $product,
            ];

            return $this->signedResponse($response, Response::HTTP_OK, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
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

    /**
     * Build a standard UCP error response.
     */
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
