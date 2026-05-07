<?php

declare(strict_types=1);

namespace SwagUcp\Controller;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use SwagUcp\Service\IdentityLinkingService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OAuth 2.0 Identity Linking Controller for UCP.
 *
 * Implements the business-side OAuth 2.0 Authorization Server endpoints
 * for the dev.ucp.common.identity_linking capability:
 *
 * - GET  /.well-known/oauth-authorization-server  — OAuth server metadata (RFC 8414)
 * - GET  /ucp/oauth/authorize                     — Authorization endpoint
 * - POST /ucp/oauth/token                         — Token endpoint
 *
 * @see https://ucp.dev/specification/identity-linking
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class IdentityController
{
    public function __construct(
        private readonly IdentityLinkingService $identityLinkingService,
    ) {
    }

    /**
     * OAuth 2.0 Authorization Server Metadata (RFC 8414).
     *
     * Returns the server's OAuth metadata so platforms can discover
     * authorization and token endpoints, supported scopes, and PKCE support.
     */
    #[Route(
        path: '/.well-known/oauth-authorization-server',
        name: 'frontend.ucp.oauth.metadata',
        methods: ['GET'],
        defaults: ['auth_required' => false],
    )]
    public function oauthMetadata(Request $request): JsonResponse
    {
        $shopUrl = $request->getSchemeAndHttpHost();
        $metadata = $this->identityLinkingService->getOAuthMetadata($shopUrl);

        return new JsonResponse($metadata);
    }

    /**
     * OAuth 2.0 Authorization Endpoint.
     *
     * Handles the authorization request from a platform. If the customer is
     * logged in (has a Shopware session), issues an authorization code and
     * redirects back to the platform's redirect_uri. If not logged in,
     * redirects to the Shopware login page with a return URL.
     *
     * Required query parameters:
     * - response_type=code
     * - client_id
     * - redirect_uri
     * - scope
     * - code_challenge
     * - code_challenge_method=S256
     * - state (recommended)
     */
    #[Route(
        path: '/ucp/oauth/authorize',
        name: 'frontend.ucp.oauth.authorize',
        methods: ['GET'],
        defaults: ['auth_required' => false, 'XmlHttpRequest' => false],
    )]
    public function authorize(Request $request, SalesChannelContext $context): Response
    {
        // Validate required parameters
        $responseType = $request->query->get('response_type');
        $clientId = $request->query->get('client_id');
        $redirectUri = $request->query->get('redirect_uri');
        $scope = $request->query->get('scope', '');
        $codeChallenge = $request->query->get('code_challenge');
        $codeChallengeMethod = $request->query->get('code_challenge_method');
        $state = $request->query->get('state', '');

        // Validate response_type
        if ($responseType !== 'code') {
            return $this->oauthErrorResponse(
                $redirectUri,
                'unsupported_response_type',
                'Only response_type=code is supported',
                $state,
            );
        }

        // Validate required parameters are present
        if (empty($clientId) || empty($redirectUri) || empty($codeChallenge)) {
            return new JsonResponse([
                'error' => 'invalid_request',
                'error_description' => 'Missing required parameters: client_id, redirect_uri, code_challenge',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Validate PKCE method is S256 (required by UCP spec)
        if ($codeChallengeMethod !== 'S256') {
            return $this->oauthErrorResponse(
                $redirectUri,
                'invalid_request',
                'Only code_challenge_method=S256 is supported',
                $state,
            );
        }

        // Check if customer is logged in
        $customer = $context->getCustomer();
        if ($customer === null) {
            // Redirect to login with return URL
            $returnUrl = $request->getUri();

            return new RedirectResponse(
                '/account/login?redirectTo=' . urlencode($returnUrl)
            );
        }

        try {
            // Customer is authenticated — issue authorization code
            $authCode = $this->identityLinkingService->createAuthorizationCode(
                clientId: $clientId,
                redirectUri: $redirectUri,
                scope: $scope,
                codeChallenge: $codeChallenge,
                customerId: $customer->getId(),
            );

            // Build redirect URI with code, state, and iss (RFC 9207)
            $issuer = $request->getSchemeAndHttpHost();
            $separator = str_contains($redirectUri, '?') ? '&' : '?';
            $redirectUrl = $redirectUri . $separator . http_build_query([
                'code' => $authCode->code,
                'state' => $state,
                'iss' => $issuer,
            ]);

            return new RedirectResponse($redirectUrl);
        } catch (\InvalidArgumentException $e) {
            return $this->oauthErrorResponse(
                $redirectUri,
                'invalid_scope',
                $e->getMessage(),
                $state,
            );
        }
    }

    /**
     * OAuth 2.0 Token Endpoint.
     *
     * Exchanges an authorization code for an access token.
     * Requires PKCE verification (code_verifier).
     *
     * Request body (application/x-www-form-urlencoded or JSON):
     * - grant_type=authorization_code
     * - code
     * - redirect_uri
     * - client_id
     * - code_verifier
     */
    #[Route(
        path: '/ucp/oauth/token',
        name: 'frontend.ucp.oauth.token',
        methods: ['POST'],
        defaults: ['auth_required' => false, 'XmlHttpRequest' => true],
    )]
    public function token(Request $request, SalesChannelContext $context): JsonResponse
    {
        // Parse parameters from form-encoded or JSON body
        $grantType = $this->getRequestParam($request, 'grant_type');
        $code = $this->getRequestParam($request, 'code');
        $redirectUri = $this->getRequestParam($request, 'redirect_uri');
        $clientId = $this->getRequestParam($request, 'client_id');
        $codeVerifier = $this->getRequestParam($request, 'code_verifier');

        // Validate grant_type
        if ($grantType !== 'authorization_code') {
            return new JsonResponse([
                'error' => 'unsupported_grant_type',
                'error_description' => 'Only grant_type=authorization_code is supported',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Validate required parameters
        if (empty($code) || empty($redirectUri) || empty($clientId) || empty($codeVerifier)) {
            return new JsonResponse([
                'error' => 'invalid_request',
                'error_description' => 'Missing required parameters: code, redirect_uri, client_id, code_verifier',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $issuer = $request->getSchemeAndHttpHost();
            $salesChannelId = $context->getSalesChannelId();

            $tokenResponse = $this->identityLinkingService->exchangeCode(
                code: $code,
                redirectUri: $redirectUri,
                clientId: $clientId,
                codeVerifier: $codeVerifier,
                salesChannelId: $salesChannelId,
                issuer: $issuer,
            );

            return new JsonResponse($tokenResponse);
        } catch (\InvalidArgumentException $e) {
            // Determine the appropriate OAuth error code
            $errorCode = 'invalid_grant';
            $message = $e->getMessage();

            if (str_contains($message, 'client_id')) {
                $errorCode = 'invalid_client';
            } elseif (str_contains($message, 'PKCE') || str_contains($message, 'code_verifier')) {
                $errorCode = 'invalid_grant';
            }

            return new JsonResponse([
                'error' => $errorCode,
                'error_description' => $message,
            ], Response::HTTP_BAD_REQUEST);
        } catch (\RuntimeException $e) {
            return new JsonResponse([
                'error' => 'server_error',
                'error_description' => 'An internal error occurred',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get a parameter from the request, supporting both form-encoded and JSON bodies.
     */
    private function getRequestParam(Request $request, string $key): ?string
    {
        // Check form-encoded parameters first
        $value = $request->request->get($key);
        if ($value !== null) {
            return (string) $value;
        }

        // Fall back to JSON body
        $content = $request->getContent();
        if (!empty($content)) {
            $json = json_decode($content, true);
            if (\is_array($json) && isset($json[$key])) {
                return (string) $json[$key];
            }
        }

        return null;
    }

    /**
     * Build an OAuth error redirect response.
     */
    private function oauthErrorResponse(
        ?string $redirectUri,
        string $error,
        string $description,
        string $state,
    ): Response {
        // If no valid redirect_uri, return JSON error
        if (empty($redirectUri)) {
            return new JsonResponse([
                'error' => $error,
                'error_description' => $description,
            ], Response::HTTP_BAD_REQUEST);
        }

        $separator = str_contains($redirectUri, '?') ? '&' : '?';
        $params = [
            'error' => $error,
            'error_description' => $description,
        ];

        if (!empty($state)) {
            $params['state'] = $state;
        }

        return new RedirectResponse($redirectUri . $separator . http_build_query($params));
    }
}
