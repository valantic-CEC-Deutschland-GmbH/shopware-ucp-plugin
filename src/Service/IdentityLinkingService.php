<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use SwagUcp\Entity\UcpAuthorizationCode;
use SwagUcp\Repository\UcpAuthorizationCodeRepository;
use SwagUcp\Ucp;

/**
 * Identity Linking Service for UCP OAuth 2.0 flows.
 *
 * Implements the business-side of the dev.ucp.common.identity_linking capability:
 * - Authorization code creation and storage
 * - PKCE (S256) verification
 * - JWT access token creation and validation
 * - OAuth server metadata generation
 *
 * @see https://ucp.dev/specification/identity-linking
 */
class IdentityLinkingService
{
    use Base64UrlTrait;

    /** Authorization code TTL: 10 minutes (RFC 6749 §4.1.2). */
    private const AUTH_CODE_TTL_SECONDS = 600;

    /** Access token TTL: 1 hour. */
    private const ACCESS_TOKEN_TTL_SECONDS = 3600;

    /**
     * Supported OAuth scopes for identity-linked UCP operations.
     *
     * @var list<string>
     */
    private const SUPPORTED_SCOPES = [
        'dev.ucp.shopping.order:read',
        'dev.ucp.shopping.order:manage',
        'dev.ucp.shopping.checkout:manage',
        'dev.ucp.shopping.catalog.search:personalized',
    ];

    public function __construct(
        private readonly UcpAuthorizationCodeRepository $authCodeRepository,
        private readonly SignatureVerificationService $signatureService,
        private readonly KeyManagementService $keyManagementService,
    ) {
    }

    /**
     * Get OAuth 2.0 Authorization Server Metadata (RFC 8414).
     *
     * @param string $shopUrl The base URL of the shop (issuer)
     *
     * @return array<string, mixed>
     */
    public function getOAuthMetadata(string $shopUrl): array
    {
        $shopUrl = rtrim($shopUrl, '/');

        return [
            'issuer' => $shopUrl,
            'authorization_endpoint' => $shopUrl . '/ucp/oauth/authorize',
            'token_endpoint' => $shopUrl . '/ucp/oauth/token',
            'revocation_endpoint' => $shopUrl . '/ucp/oauth/revoke',
            'jwks_uri' => $shopUrl . '/.well-known/ucp',
            'scopes_supported' => self::SUPPORTED_SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
            'service_documentation' => Ucp::SPEC_OVERVIEW,
        ];
    }

    /**
     * Create an authorization code for a customer.
     *
     * @param string $clientId   The platform's client ID
     * @param string $redirectUri The redirect URI to send the code to
     * @param string $scope      Requested scopes (space-separated)
     * @param string $codeChallenge PKCE code challenge (S256)
     * @param string $customerId Shopware customer ID
     *
     * @return UcpAuthorizationCode The created authorization code entity
     */
    public function createAuthorizationCode(
        string $clientId,
        string $redirectUri,
        string $scope,
        string $codeChallenge,
        string $customerId,
    ): UcpAuthorizationCode {
        // Validate requested scopes
        $requestedScopes = array_filter(explode(' ', $scope));
        foreach ($requestedScopes as $requestedScope) {
            if (!\in_array($requestedScope, self::SUPPORTED_SCOPES, true)) {
                throw new \InvalidArgumentException(\sprintf('Unsupported scope: %s', $requestedScope));
            }
        }

        // Generate a cryptographically random authorization code
        $code = bin2hex(random_bytes(32));

        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify(\sprintf('+%d seconds', self::AUTH_CODE_TTL_SECONDS));

        $authCode = new UcpAuthorizationCode(
            code: $code,
            clientId: $clientId,
            redirectUri: $redirectUri,
            scope: $scope,
            codeChallenge: $codeChallenge,
            customerId: $customerId,
            expiresAt: $expiresAt,
            createdAt: $now,
        );

        $this->authCodeRepository->save($authCode);

        return $authCode;
    }

    /**
     * Exchange an authorization code for an access token.
     *
     * Validates PKCE and returns a signed JWT access token.
     *
     * @param string $code         The authorization code
     * @param string $redirectUri  Must match the original redirect_uri
     * @param string $clientId     Must match the original client_id
     * @param string $codeVerifier PKCE code verifier
     * @param string $salesChannelId Sales channel ID for key lookup
     * @param string $issuer       The issuer URL (shop URL)
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string}
     */
    public function exchangeCode(
        string $code,
        string $redirectUri,
        string $clientId,
        string $codeVerifier,
        string $salesChannelId,
        string $issuer,
    ): array {
        // Look up the authorization code
        $authCode = $this->authCodeRepository->findByCode($code);

        if ($authCode === null) {
            throw new \InvalidArgumentException('Invalid authorization code');
        }

        // Delete the code immediately to prevent replay (single-use)
        $this->authCodeRepository->deleteByCode($code);

        // Check expiration
        if ($authCode->isExpired()) {
            throw new \InvalidArgumentException('Authorization code has expired');
        }

        // Validate client_id
        if ($authCode->clientId !== $clientId) {
            throw new \InvalidArgumentException('client_id mismatch');
        }

        // Validate redirect_uri (exact string match per UCP spec)
        if ($authCode->redirectUri !== $redirectUri) {
            throw new \InvalidArgumentException('redirect_uri mismatch');
        }

        // Verify PKCE (S256): base64url(sha256(code_verifier)) must equal stored code_challenge
        $computedChallenge = $this->computeCodeChallenge($codeVerifier);
        if (!hash_equals($authCode->codeChallenge, $computedChallenge)) {
            throw new \InvalidArgumentException('PKCE verification failed: invalid code_verifier');
        }

        // Create JWT access token
        $now = time();
        $payload = [
            'iss' => $issuer,
            'sub' => $authCode->customerId,
            'aud' => $issuer,
            'scope' => $authCode->scope,
            'client_id' => $clientId,
            'iat' => $now,
            'exp' => $now + self::ACCESS_TOKEN_TTL_SECONDS,
        ];

        $accessToken = $this->signatureService->createJwt($payload, $salesChannelId);

        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_TTL_SECONDS,
            'scope' => $authCode->scope,
        ];
    }

    /**
     * Validate an access token and return the customer ID and scopes.
     *
     * @param string $token          The JWT access token (Bearer token)
     * @param string $salesChannelId Sales channel ID for key lookup
     *
     * @return array{customer_id: string, scope: string, client_id: string}|null Decoded token data or null if invalid
     */
    public function validateAccessToken(string $token, string $salesChannelId): ?array
    {
        $payload = $this->signatureService->verifyJwt($token, $salesChannelId);

        if ($payload === null) {
            return null;
        }

        // Check expiration
        if (!isset($payload['exp']) || $payload['exp'] < time()) {
            return null;
        }

        // Check required claims
        if (!isset($payload['sub']) || !isset($payload['scope'])) {
            return null;
        }

        return [
            'customer_id' => $payload['sub'],
            'scope' => $payload['scope'],
            'client_id' => $payload['client_id'] ?? '',
        ];
    }

    /**
     * Get the list of supported scopes.
     *
     * @return list<string>
     */
    public static function getSupportedScopes(): array
    {
        return self::SUPPORTED_SCOPES;
    }

    /**
     * Compute a PKCE S256 code challenge from a code verifier.
     *
     * @param string $codeVerifier The PKCE code verifier
     *
     * @return string The base64url-encoded SHA-256 hash
     */
    public function computeCodeChallenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }
}
