<?php

declare(strict_types=1);

namespace SwagUcp\Controller;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use SwagUcp\Mapper\CheckoutMapper;
use SwagUcp\Service\AgentAuthorizationService;
use SwagUcp\Service\Ap2MandateService;
use SwagUcp\Service\BuyerConsentService;
use SwagUcp\Service\CapabilityNegotiationService;
use SwagUcp\Service\CheckoutService;
use SwagUcp\Service\DiscountService;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\PlatformProfileService;
use SwagUcp\Service\ResponseSigningService;
use SwagUcp\Service\SchemaValidationService;
use SwagUcp\Ucp;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class CheckoutController
{
    public function __construct(
        private readonly CheckoutService $checkoutService,
        private readonly CapabilityNegotiationService $capabilityService,
        private readonly SchemaValidationService $schemaValidationService,
        private readonly CheckoutMapper $checkoutMapper,
        private readonly AgentAuthorizationService $agentAuthorizationService,
        private readonly DiscoveryService $discoveryService,
        private readonly DiscountService $discountService,
        private readonly BuyerConsentService $buyerConsentService,
        private readonly Ap2MandateService $ap2MandateService,
        private readonly PlatformProfileService $platformProfileService,
        private readonly ResponseSigningService $responseSigningService,
    ) {
    }

    #[Route(path: '/ucp/checkout-sessions', name: 'frontend.ucp.checkout.create', methods: ['POST'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function createCheckout(Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            // Authorize the agent
            $authResult = $this->authorizeAgent($request, $context);
            if (!$authResult->isAllowed()) {
                return $this->errorResponse('unauthorized', $authResult->getReason(), Response::HTTP_FORBIDDEN);
            }

            // Extract platform profile from UCP-Agent header
            $platformProfile = $this->extractPlatformProfile($request, $context->getSalesChannelId());

            // Negotiate capabilities
            $businessCapabilities = $this->checkoutService->getBusinessCapabilities($context->getSalesChannel()->getId());
            $activeCapabilities = $this->capabilityService->negotiate($platformProfile, $businessCapabilities);

            // Parse and validate request
            $checkoutData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Validate against UCP schema
            $this->schemaValidationService->validate('checkout.create', $checkoutData, $activeCapabilities);

            // Validate and store buyer consent if present and capability is active
            if (Ucp::hasCapability($activeCapabilities, Ucp::CAPABILITY_BUYER_CONSENT)
                && isset($checkoutData['buyer']['consent'])) {
                $checkoutData['buyer']['consent'] = $this->buyerConsentService->validateConsent(
                    $checkoutData['buyer']['consent']
                );
            }

            // Create checkout session
            $checkoutSession = $this->checkoutService->createSession($checkoutData, $activeCapabilities, $context);

            // Apply discount codes if present and capability is active
            $discountMessages = [];
            if (Ucp::hasCapability($activeCapabilities, Ucp::CAPABILITY_DISCOUNT)
                && isset($checkoutData['discounts']['codes'])) {
                $cart = $this->checkoutService->getCart($context);
                $discountResult = $this->discountService->applyDiscountCodes(
                    $checkoutData['discounts']['codes'],
                    $cart,
                    $context
                );
                $checkoutSession->checkoutData['discounts'] = [
                    'codes' => $discountResult['codes'],
                    'applied' => $discountResult['applied'],
                ];
                $discountMessages = $discountResult['messages'];
                $this->checkoutService->persistSession($checkoutSession, $context);
            }

            // Map to UCP format
            $ucpCheckout = $this->checkoutMapper->mapToUcp($checkoutSession, $activeCapabilities, $context);

            // Merge discount warning messages
            if (!empty($discountMessages)) {
                $ucpCheckout['messages'] = array_merge($ucpCheckout['messages'] ?? [], $discountMessages);
            }

            // Add UCP metadata
            $ucpCheckout['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $activeCapabilities,
            ];

            // Embed AP2 merchant authorization if capability is active
            if ($this->ap2MandateService->isAp2Active($activeCapabilities)) {
                $ucpCheckout = $this->ap2MandateService->embedMerchantAuthorization($ucpCheckout, $context);
                // Store merchant_authorization in session for consistency
                $checkoutSession->checkoutData['_ap2_merchant_authorization'] = $ucpCheckout['ap2']['merchant_authorization'];
                $this->checkoutService->persistSession($checkoutSession, $context);
            }

            return $this->signedResponse($ucpCheckout, Response::HTTP_CREATED, $context);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->errorResponse('internal_error', 'An error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/ucp/checkout-sessions/{id}', name: 'frontend.ucp.checkout.get', methods: ['GET'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function getCheckout(string $id, SalesChannelContext $context): JsonResponse
    {
        try {
            $checkoutSession = $this->checkoutService->getSession($id, $context);

            $ucpCheckout = $this->checkoutMapper->mapToUcp($checkoutSession, $checkoutSession->capabilities, $context);
            $ucpCheckout['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $checkoutSession->capabilities,
            ];

            // Embed AP2 merchant authorization if capability is active
            if ($this->ap2MandateService->isAp2Active($checkoutSession->capabilities)) {
                $ucpCheckout = $this->ap2MandateService->embedMerchantAuthorization($ucpCheckout, $context);
            }

            return $this->signedResponse($ucpCheckout, Response::HTTP_OK, $context);
        } catch (\RuntimeException $e) {
            return $this->errorResponse('not_found', 'Checkout session not found', Response::HTTP_NOT_FOUND);
        }
    }

    #[Route(path: '/ucp/checkout-sessions/{id}', name: 'frontend.ucp.checkout.update', methods: ['PUT'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function updateCheckout(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $checkoutSession = $this->checkoutService->getSession($id, $context);

            $checkoutData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Validate against schema
            $this->schemaValidationService->validate('checkout.update', $checkoutData, $checkoutSession->capabilities);

            // Validate and normalize buyer consent if present and capability is active
            if (Ucp::hasCapability($checkoutSession->capabilities, Ucp::CAPABILITY_BUYER_CONSENT)
                && isset($checkoutData['buyer']['consent'])) {
                $checkoutData['buyer']['consent'] = $this->buyerConsentService->validateConsent(
                    $checkoutData['buyer']['consent']
                );
            }

            // Update session
            $this->checkoutService->updateSession($checkoutSession, $checkoutData, $context);

            // Apply discount codes if present and capability is active
            $discountMessages = [];
            if (Ucp::hasCapability($checkoutSession->capabilities, Ucp::CAPABILITY_DISCOUNT)
                && isset($checkoutData['discounts']['codes'])) {
                $cart = $this->checkoutService->getCart($context);
                $discountResult = $this->discountService->applyDiscountCodes(
                    $checkoutData['discounts']['codes'],
                    $cart,
                    $context
                );
                $checkoutSession->checkoutData['discounts'] = [
                    'codes' => $discountResult['codes'],
                    'applied' => $discountResult['applied'],
                ];
                $discountMessages = $discountResult['messages'];
                $this->checkoutService->persistSession($checkoutSession, $context);
            }

            $ucpCheckout = $this->checkoutMapper->mapToUcp($checkoutSession, $checkoutSession->capabilities, $context);

            // Merge discount warning messages
            if (!empty($discountMessages)) {
                $ucpCheckout['messages'] = array_merge($ucpCheckout['messages'] ?? [], $discountMessages);
            }

            $ucpCheckout['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $checkoutSession->capabilities,
            ];

            // Embed AP2 merchant authorization if capability is active
            if ($this->ap2MandateService->isAp2Active($checkoutSession->capabilities)) {
                $ucpCheckout = $this->ap2MandateService->embedMerchantAuthorization($ucpCheckout, $context);
                // Store merchant_authorization in session for consistency
                $checkoutSession->checkoutData['_ap2_merchant_authorization'] = $ucpCheckout['ap2']['merchant_authorization'];
                $this->checkoutService->persistSession($checkoutSession, $context);
            }

            return $this->signedResponse($ucpCheckout, Response::HTTP_OK, $context);
        } catch (\RuntimeException $e) {
            return $this->errorResponse('not_found', 'Checkout session not found', Response::HTTP_NOT_FOUND);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route(path: '/ucp/checkout-sessions/{id}/complete', name: 'frontend.ucp.checkout.complete', methods: ['POST'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function completeCheckout(string $id, Request $request, SalesChannelContext $context): JsonResponse
    {
        try {
            $checkoutSession = $this->checkoutService->getSession($id, $context);

            $completeData = json_decode($request->getContent(), true);
            if (json_last_error() !== \JSON_ERROR_NONE) {
                return $this->errorResponse('invalid_json', 'Invalid JSON in request body', Response::HTTP_BAD_REQUEST);
            }

            // Verify AP2 checkout mandate if capability is active
            if ($this->ap2MandateService->isAp2Active($checkoutSession->capabilities)) {
                $checkoutMandate = $completeData['ap2']['checkout_mandate'] ?? null;
                if ($checkoutMandate === null || $checkoutMandate === '') {
                    return $this->errorResponse(
                        'mandate_required',
                        'AP2 was negotiated, but the request lacks ap2.checkout_mandate',
                        Response::HTTP_BAD_REQUEST
                    );
                }

                // Get platform profile URL from UCP-Agent header
                $platformProfileUrl = $this->platformProfileService->parseUcpAgentHeader(
                    $request->headers->get('UCP-Agent')
                );

                $mandateResult = $this->ap2MandateService->verifyCheckoutMandate(
                    $checkoutMandate,
                    array_merge($checkoutSession->checkoutData, ['id' => $checkoutSession->id]),
                    $context,
                    $platformProfileUrl
                );

                if (!$mandateResult['valid']) {
                    $errorCode = $mandateResult['error_code'] ?? 'mandate_invalid_signature';
                    $errorMessages = [
                        'mandate_required' => 'AP2 was negotiated, but the request lacks ap2.checkout_mandate',
                        'mandate_invalid_signature' => 'The mandate signature cannot be verified',
                        'mandate_expired' => 'The mandate exp timestamp has passed',
                        'mandate_scope_mismatch' => 'The mandate is bound to a different checkout',
                        'agent_missing_key' => 'Platform profile lacks a valid signing_keys entry',
                    ];

                    return $this->errorResponse(
                        $errorCode,
                        $errorMessages[$errorCode] ?? 'Mandate verification failed',
                        Response::HTTP_BAD_REQUEST
                    );
                }
            }

            $paymentData = $completeData['payment_data'] ?? null;

            // Complete checkout and create order
            $order = $this->checkoutService->complete($checkoutSession, $paymentData, $context);

            $ucpCheckout = $this->checkoutMapper->mapToUcp($checkoutSession, $checkoutSession->capabilities, $context);
            $ucpCheckout['status'] = 'completed';
            $ucpCheckout['order'] = [
                'id' => $order->getId(),
                'permalink_url' => $this->generateOrderUrl($order, $context),
            ];
            $ucpCheckout['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $checkoutSession->capabilities,
            ];

            return $this->signedResponse($ucpCheckout, Response::HTTP_OK, $context);
        } catch (\RuntimeException $e) {
            return $this->errorResponse('complete_error', $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse('invalid_request', $e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return $this->errorResponse('internal_error', get_class($e) . ': ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/ucp/checkout-sessions/{id}/cancel', name: 'frontend.ucp.checkout.cancel', methods: ['POST'], defaults: ['auth_required' => false, 'XmlHttpRequest' => true])]
    public function cancelCheckout(string $id, SalesChannelContext $context): JsonResponse
    {
        try {
            $checkoutSession = $this->checkoutService->getSession($id, $context);
            $this->checkoutService->cancel($checkoutSession, $context);

            $ucpCheckout = $this->checkoutMapper->mapToUcp($checkoutSession, $checkoutSession->capabilities, $context);
            $ucpCheckout['ucp'] = [
                'version' => $this->discoveryService->getUcpVersion($context->getSalesChannelId()),
                'capabilities' => $checkoutSession->capabilities,
            ];

            return $this->signedResponse($ucpCheckout, Response::HTTP_OK, $context);
        } catch (\RuntimeException $e) {
            return $this->errorResponse('not_found', 'Checkout session not found', Response::HTTP_NOT_FOUND);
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
     * Authorize the incoming agent request.
     */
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
     * Extract platform profile from UCP-Agent header.
     *
     * @return array<string, mixed>
     */
    private function extractPlatformProfile(Request $request, string $salesChannelId): array
    {
        $version = $this->discoveryService->getUcpVersion($salesChannelId);

        // TODO: In production, parse profile URL from UCP-Agent header and fetch/cache the profile
        // $ucpAgentHeader = $request->headers->get('UCP-Agent');
        // if ($ucpAgentHeader && preg_match('/profile="([^"]+)"/', $ucpAgentHeader, $matches)) {
        //     $profileUrl = $matches[1];
        //     return $this->platformProfileService->fetchProfile($profileUrl);
        // }

        return ['ucp' => ['version' => $version, 'capabilities' => []]];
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

    private function generateOrderUrl(OrderEntity $order, SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();
        $domain = $domains?->first();
        $baseUrl = $domain?->getUrl() ?? '';

        return \sprintf('%s/account/order/%s', $baseUrl, $order->getId());
    }
}
