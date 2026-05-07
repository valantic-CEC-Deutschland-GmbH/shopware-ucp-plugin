<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SwagUcp\Entity\UcpAuthorizationCode;
use SwagUcp\Repository\UcpAuthorizationCodeRepository;
use SwagUcp\Service\IdentityLinkingService;
use SwagUcp\Service\KeyManagementService;
use SwagUcp\Service\SignatureVerificationService;

/**
 * Tests for IdentityLinkingService — OAuth 2.0 authorization code flow,
 * PKCE S256 verification, JWT access token creation/validation.
 */
class IdentityLinkingServiceTest extends TestCase
{
    private IdentityLinkingService $service;
    private UcpAuthorizationCodeRepository $authCodeRepository;
    private SignatureVerificationService $signatureService;
    private KeyManagementService $keyManagementService;

    /** @var array{public: string, private: string} */
    private array $keyPair;
    private string $keyId = 'test_key_identity';
    private string $salesChannelId = 'test-sales-channel';

    protected function setUp(): void
    {
        parent::setUp();

        $this->authCodeRepository = $this->createMock(UcpAuthorizationCodeRepository::class);

        // Set up real crypto services for JWT signing/verification
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $this->keyManagementService = new KeyManagementService($systemConfigService);

        // Generate a key pair for tests
        $this->keyPair = $this->keyManagementService->generateEcP256KeyPair();
        $this->assertNotNull($this->keyPair);

        // Configure mocks to return our test keys
        $systemConfigService->method('getString')->willReturnCallback(function (string $key) {
            return match ($key) {
                'SwagUcp.config.ucpSigningKeyId' => $this->keyId,
                'SwagUcp.config.ucpSigningPublicKey' => $this->keyPair['public'],
                'SwagUcp.config.ucpSigningPrivateKey' => $this->keyPair['private'],
                default => '',
            };
        });

        $this->signatureService = new SignatureVerificationService($this->keyManagementService);

        $this->service = new IdentityLinkingService(
            $this->authCodeRepository,
            $this->signatureService,
            $this->keyManagementService,
        );
    }

    // ========================================================================
    // OAuth Metadata
    // ========================================================================

    public function testGetOAuthMetadataReturnsCorrectStructure(): void
    {
        $metadata = $this->service->getOAuthMetadata('https://shop.example.com');

        $this->assertEquals('https://shop.example.com', $metadata['issuer']);
        $this->assertEquals('https://shop.example.com/ucp/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertEquals('https://shop.example.com/ucp/oauth/token', $metadata['token_endpoint']);
        $this->assertEquals('https://shop.example.com/ucp/oauth/revoke', $metadata['revocation_endpoint']);
        $this->assertEquals(['code'], $metadata['response_types_supported']);
        $this->assertEquals(['authorization_code'], $metadata['grant_types_supported']);
        $this->assertEquals(['S256'], $metadata['code_challenge_methods_supported']);
        $this->assertEquals(['none'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertTrue($metadata['authorization_response_iss_parameter_supported']);
        $this->assertNotEmpty($metadata['scopes_supported']);
    }

    public function testGetOAuthMetadataStripsTrailingSlash(): void
    {
        $metadata = $this->service->getOAuthMetadata('https://shop.example.com/');

        $this->assertEquals('https://shop.example.com', $metadata['issuer']);
        $this->assertEquals('https://shop.example.com/ucp/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public function testGetOAuthMetadataIncludesRequiredScopes(): void
    {
        $metadata = $this->service->getOAuthMetadata('https://shop.example.com');
        $scopes = $metadata['scopes_supported'];

        $this->assertContains('dev.ucp.shopping.order:read', $scopes);
        $this->assertContains('dev.ucp.shopping.order:manage', $scopes);
    }

    // ========================================================================
    // Authorization Code Creation
    // ========================================================================

    public function testCreateAuthorizationCodeReturnsValidCode(): void
    {
        $this->authCodeRepository
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(UcpAuthorizationCode::class));

        $authCode = $this->service->createAuthorizationCode(
            clientId: 'platform-client',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'test_challenge_value',
            customerId: 'customer-123',
        );

        $this->assertNotEmpty($authCode->code);
        $this->assertEquals('platform-client', $authCode->clientId);
        $this->assertEquals('https://agent.example.com/callback', $authCode->redirectUri);
        $this->assertEquals('dev.ucp.shopping.order:read', $authCode->scope);
        $this->assertEquals('test_challenge_value', $authCode->codeChallenge);
        $this->assertEquals('customer-123', $authCode->customerId);
        $this->assertFalse($authCode->isExpired());
    }

    public function testCreateAuthorizationCodeGeneratesUniqueCode(): void
    {
        $this->authCodeRepository->method('save');

        $code1 = $this->service->createAuthorizationCode(
            'client', 'https://example.com/cb', 'dev.ucp.shopping.order:read', 'challenge', 'cust-1',
        );
        $code2 = $this->service->createAuthorizationCode(
            'client', 'https://example.com/cb', 'dev.ucp.shopping.order:read', 'challenge', 'cust-1',
        );

        $this->assertNotEquals($code1->code, $code2->code, 'Each authorization code must be unique');
    }

    public function testCreateAuthorizationCodeRejectsUnsupportedScope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported scope');

        $this->service->createAuthorizationCode(
            clientId: 'client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.invalid.scope',
            codeChallenge: 'challenge',
            customerId: 'cust-1',
        );
    }

    public function testCreateAuthorizationCodeAcceptsMultipleScopes(): void
    {
        $this->authCodeRepository->method('save');

        $authCode = $this->service->createAuthorizationCode(
            clientId: 'client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read dev.ucp.shopping.order:manage',
            codeChallenge: 'challenge',
            customerId: 'cust-1',
        );

        $this->assertEquals('dev.ucp.shopping.order:read dev.ucp.shopping.order:manage', $authCode->scope);
    }

    public function testCreateAuthorizationCodeSetsExpirationInFuture(): void
    {
        $this->authCodeRepository->method('save');

        $authCode = $this->service->createAuthorizationCode(
            'client', 'https://example.com/cb', 'dev.ucp.shopping.order:read', 'challenge', 'cust-1',
        );

        $now = new \DateTimeImmutable();
        $this->assertGreaterThan($now, $authCode->expiresAt);

        // Should expire in ~10 minutes (allow some tolerance)
        $diff = $authCode->expiresAt->getTimestamp() - $now->getTimestamp();
        $this->assertGreaterThanOrEqual(590, $diff);
        $this->assertLessThanOrEqual(610, $diff);
    }

    // ========================================================================
    // PKCE S256 Verification
    // ========================================================================

    public function testComputeCodeChallengeProducesCorrectS256Hash(): void
    {
        $codeVerifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

        // Manually compute expected challenge
        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $computed = $this->service->computeCodeChallenge($codeVerifier);

        $this->assertEquals($expectedChallenge, $computed);
    }

    public function testPkceVerificationSucceedsWithCorrectVerifier(): void
    {
        $codeVerifier = 'my_random_code_verifier_string_for_test_pkce_flow';
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'test_code',
            clientId: 'client-123',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->expects($this->once())->method('deleteByCode')->with('test_code');

        $result = $this->service->exchangeCode(
            code: 'test_code',
            redirectUri: 'https://agent.example.com/callback',
            clientId: 'client-123',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );

        $this->assertArrayHasKey('access_token', $result);
        $this->assertEquals('Bearer', $result['token_type']);
        $this->assertEquals(3600, $result['expires_in']);
        $this->assertEquals('dev.ucp.shopping.order:read', $result['scope']);
    }

    public function testPkceVerificationFailsWithWrongVerifier(): void
    {
        $correctVerifier = 'correct_verifier';
        $codeChallenge = $this->service->computeCodeChallenge($correctVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'test_code',
            clientId: 'client-123',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PKCE verification failed');

        $this->service->exchangeCode(
            code: 'test_code',
            redirectUri: 'https://agent.example.com/callback',
            clientId: 'client-123',
            codeVerifier: 'wrong_verifier',
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    // ========================================================================
    // Code Exchange
    // ========================================================================

    public function testExchangeCodeFailsWithInvalidCode(): void
    {
        $this->authCodeRepository->method('findByCode')->willReturn(null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid authorization code');

        $this->service->exchangeCode(
            code: 'nonexistent_code',
            redirectUri: 'https://example.com/cb',
            clientId: 'client',
            codeVerifier: 'verifier',
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    public function testExchangeCodeFailsWithExpiredCode(): void
    {
        $expiredAuthCode = new UcpAuthorizationCode(
            code: 'expired_code',
            clientId: 'client-123',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'challenge',
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('-1 minute'), // Expired
            createdAt: new \DateTimeImmutable('-11 minutes'),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($expiredAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('expired');

        $this->service->exchangeCode(
            code: 'expired_code',
            redirectUri: 'https://example.com/cb',
            clientId: 'client-123',
            codeVerifier: 'verifier',
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    public function testExchangeCodeFailsWithClientIdMismatch(): void
    {
        $storedAuthCode = new UcpAuthorizationCode(
            code: 'test_code',
            clientId: 'original-client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'challenge',
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('client_id mismatch');

        $this->service->exchangeCode(
            code: 'test_code',
            redirectUri: 'https://example.com/cb',
            clientId: 'different-client',
            codeVerifier: 'verifier',
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    public function testExchangeCodeFailsWithRedirectUriMismatch(): void
    {
        $storedAuthCode = new UcpAuthorizationCode(
            code: 'test_code',
            clientId: 'client-123',
            redirectUri: 'https://example.com/original-callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'challenge',
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('redirect_uri mismatch');

        $this->service->exchangeCode(
            code: 'test_code',
            redirectUri: 'https://example.com/different-callback',
            clientId: 'client-123',
            codeVerifier: 'verifier',
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    public function testExchangeCodeDeletesCodeAfterUse(): void
    {
        $codeVerifier = 'test_verifier_for_single_use';
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'single_use_code',
            clientId: 'client-123',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-abc',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository
            ->expects($this->once())
            ->method('deleteByCode')
            ->with('single_use_code');

        $this->service->exchangeCode(
            code: 'single_use_code',
            redirectUri: 'https://example.com/cb',
            clientId: 'client-123',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );
    }

    // ========================================================================
    // JWT Access Token Creation and Validation
    // ========================================================================

    public function testExchangeCodeReturnsValidJwtAccessToken(): void
    {
        $codeVerifier = 'jwt_test_verifier_string_123';
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'jwt_test_code',
            clientId: 'platform-client',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read dev.ucp.shopping.order:manage',
            codeChallenge: $codeChallenge,
            customerId: 'customer-xyz',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $result = $this->service->exchangeCode(
            code: 'jwt_test_code',
            redirectUri: 'https://agent.example.com/callback',
            clientId: 'platform-client',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );

        // Validate the JWT structure (3 base64url segments)
        $parts = explode('.', $result['access_token']);
        $this->assertCount(3, $parts, 'JWT should have 3 parts');

        // Decode and verify header
        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $this->assertEquals('ES256', $header['alg']);
        $this->assertEquals('JWT', $header['typ']);
        $this->assertArrayHasKey('kid', $header);

        // Decode and verify payload
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $this->assertEquals('https://shop.example.com', $payload['iss']);
        $this->assertEquals('customer-xyz', $payload['sub']);
        $this->assertEquals('dev.ucp.shopping.order:read dev.ucp.shopping.order:manage', $payload['scope']);
        $this->assertEquals('platform-client', $payload['client_id']);
        $this->assertArrayHasKey('iat', $payload);
        $this->assertArrayHasKey('exp', $payload);
        $this->assertEquals($payload['iat'] + 3600, $payload['exp']);
    }

    public function testValidateAccessTokenReturnsCustomerDataForValidToken(): void
    {
        $codeVerifier = 'validate_test_verifier_123';
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'validate_test_code',
            clientId: 'platform-client',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-validate',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        // Get a token
        $tokenResult = $this->service->exchangeCode(
            code: 'validate_test_code',
            redirectUri: 'https://agent.example.com/callback',
            clientId: 'platform-client',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );

        // Validate it
        $validationResult = $this->service->validateAccessToken(
            $tokenResult['access_token'],
            $this->salesChannelId,
        );

        $this->assertNotNull($validationResult);
        $this->assertEquals('customer-validate', $validationResult['customer_id']);
        $this->assertEquals('dev.ucp.shopping.order:read', $validationResult['scope']);
        $this->assertEquals('platform-client', $validationResult['client_id']);
    }

    public function testValidateAccessTokenReturnsNullForTamperedToken(): void
    {
        $codeVerifier = 'tamper_test_verifier';
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        $storedAuthCode = new UcpAuthorizationCode(
            code: 'tamper_test_code',
            clientId: 'client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-1',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->authCodeRepository->method('findByCode')->willReturn($storedAuthCode);
        $this->authCodeRepository->method('deleteByCode');

        $tokenResult = $this->service->exchangeCode(
            code: 'tamper_test_code',
            redirectUri: 'https://example.com/cb',
            clientId: 'client',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );

        // Tamper with the token payload
        $parts = explode('.', $tokenResult['access_token']);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $payload['sub'] = 'attacker-customer';
        $tamperedPayload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $tamperedToken = $parts[0] . '.' . $tamperedPayload . '.' . $parts[2];

        $result = $this->service->validateAccessToken($tamperedToken, $this->salesChannelId);

        $this->assertNull($result, 'Tampered token should not validate');
    }

    public function testValidateAccessTokenReturnsNullForGarbageToken(): void
    {
        $result = $this->service->validateAccessToken('not.a.valid.jwt', $this->salesChannelId);
        $this->assertNull($result);
    }

    public function testValidateAccessTokenReturnsNullForEmptyToken(): void
    {
        $result = $this->service->validateAccessToken('', $this->salesChannelId);
        $this->assertNull($result);
    }

    // ========================================================================
    // UcpAuthorizationCode entity
    // ========================================================================

    public function testAuthorizationCodeIsExpiredReturnsTrueForPastDate(): void
    {
        $authCode = new UcpAuthorizationCode(
            code: 'expired_code',
            clientId: 'client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'challenge',
            customerId: 'customer',
            expiresAt: new \DateTimeImmutable('-1 second'),
            createdAt: new \DateTimeImmutable('-11 minutes'),
        );

        $this->assertTrue($authCode->isExpired());
    }

    public function testAuthorizationCodeIsExpiredReturnsFalseForFutureDate(): void
    {
        $authCode = new UcpAuthorizationCode(
            code: 'valid_code',
            clientId: 'client',
            redirectUri: 'https://example.com/cb',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: 'challenge',
            customerId: 'customer',
            expiresAt: new \DateTimeImmutable('+10 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $this->assertFalse($authCode->isExpired());
    }

    // ========================================================================
    // Supported Scopes
    // ========================================================================

    public function testGetSupportedScopesReturnsNonEmptyArray(): void
    {
        $scopes = IdentityLinkingService::getSupportedScopes();

        $this->assertNotEmpty($scopes);
        foreach ($scopes as $scope) {
            $this->assertMatchesRegularExpression(
                '/^dev\.ucp\..+:[a-z][a-z0-9_]*$/',
                $scope,
                'Scope must follow UCP convention: {capability}:{scope_name}'
            );
        }
    }

    // ========================================================================
    // Full End-to-End Flow
    // ========================================================================

    public function testEndToEndAuthorizationCodeFlowWithPkce(): void
    {
        // Step 1: Platform generates PKCE pair
        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = $this->service->computeCodeChallenge($codeVerifier);

        // Step 2: Business creates authorization code (after user consent)
        $savedAuthCode = null;
        $this->authCodeRepository
            ->method('save')
            ->willReturnCallback(function (UcpAuthorizationCode $authCode) use (&$savedAuthCode) {
                $savedAuthCode = $authCode;
            });

        $authCode = $this->service->createAuthorizationCode(
            clientId: 'e2e-platform',
            redirectUri: 'https://agent.example.com/callback',
            scope: 'dev.ucp.shopping.order:read',
            codeChallenge: $codeChallenge,
            customerId: 'customer-e2e',
        );

        $this->assertNotNull($authCode);

        // Step 3: Platform exchanges code for token
        $this->authCodeRepository->method('findByCode')
            ->with($authCode->code)
            ->willReturn($authCode);
        $this->authCodeRepository->method('deleteByCode');

        $tokenResult = $this->service->exchangeCode(
            code: $authCode->code,
            redirectUri: 'https://agent.example.com/callback',
            clientId: 'e2e-platform',
            codeVerifier: $codeVerifier,
            salesChannelId: $this->salesChannelId,
            issuer: 'https://shop.example.com',
        );

        $this->assertArrayHasKey('access_token', $tokenResult);
        $this->assertEquals('Bearer', $tokenResult['token_type']);

        // Step 4: Business validates the token on subsequent requests
        $validated = $this->service->validateAccessToken(
            $tokenResult['access_token'],
            $this->salesChannelId,
        );

        $this->assertNotNull($validated);
        $this->assertEquals('customer-e2e', $validated['customer_id']);
        $this->assertEquals('dev.ucp.shopping.order:read', $validated['scope']);
        $this->assertEquals('e2e-platform', $validated['client_id']);
    }
}
