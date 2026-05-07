<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SwagUcp\Service\Ap2MandateService;
use SwagUcp\Service\KeyManagementService;
use SwagUcp\Service\PlatformProfileService;
use SwagUcp\Service\SignatureVerificationService;
use SwagUcp\Ucp;

/**
 * Tests for Ap2MandateService - AP2 Mandate extension.
 *
 * Covers:
 * - JCS canonicalization (RFC 8785)
 * - Merchant authorization creation (sign + detached JWS format)
 * - Merchant authorization embedding
 * - AP2 field exclusion from canonicalized data
 * - Checkout mandate verification (valid + expired + wrong scope)
 * - Capability detection
 */
class Ap2MandateServiceTest extends TestCase
{
    private Ap2MandateService $service;
    private SignatureVerificationService $signatureService;
    private KeyManagementService $keyManagementService;
    private PlatformProfileService $platformProfileService;
    private SystemConfigService $systemConfigService;

    private string $testPublicKeyPem;
    private string $testPrivateKeyPem;
    private string $testKeyId = 'test_ap2_key_2026';

    protected function setUp(): void
    {
        parent::setUp();

        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->keyManagementService = new KeyManagementService($this->systemConfigService);
        $this->signatureService = new SignatureVerificationService($this->keyManagementService);
        $this->platformProfileService = $this->createMock(PlatformProfileService::class);

        $this->service = new Ap2MandateService(
            $this->signatureService,
            $this->keyManagementService,
            $this->platformProfileService,
        );

        // Generate test keys
        $keyPair = $this->keyManagementService->generateEcP256KeyPair();
        $this->assertNotNull($keyPair, 'Test key generation failed');
        $this->testPublicKeyPem = $keyPair['public'];
        $this->testPrivateKeyPem = $keyPair['private'];
    }

    /**
     * Configure mocks to return test keys for the shop.
     */
    private function configureShopKeys(): void
    {
        $this->systemConfigService
            ->method('getString')
            ->willReturnCallback(function (string $key, string $salesChannelId) {
                return match ($key) {
                    'SwagUcp.config.ucpSigningKeyId' => $this->testKeyId,
                    'SwagUcp.config.ucpSigningPublicKey' => $this->testPublicKeyPem,
                    'SwagUcp.config.ucpSigningPrivateKey' => $this->testPrivateKeyPem,
                    default => '',
                };
            });
    }

    /**
     * Create a mock SalesChannelContext.
     */
    private function createSalesChannelContext(string $salesChannelId = 'test-channel'): \Shopware\Core\System\SalesChannel\SalesChannelContext
    {
        $context = $this->createMock(\Shopware\Core\System\SalesChannel\SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn($salesChannelId);

        return $context;
    }

    /**
     * Helper to create a JWT signed by a given key pair.
     */
    private function createSignedMandate(array $payload, string $privateKeyPem, string $keyId): string
    {
        // Create header
        $header = [
            'alg' => 'ES256',
            'typ' => 'vc+sd-jwt',
            'kid' => $keyId,
        ];

        $headerB64 = $this->base64UrlEncode(json_encode($header));
        $payloadB64 = $this->base64UrlEncode(json_encode($payload));

        $signingInput = $headerB64 . '.' . $payloadB64;

        // Sign with ES256
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        $derSignature = '';
        openssl_sign($signingInput, $derSignature, $privateKey, \OPENSSL_ALGO_SHA256);

        // Convert DER to raw (r || s)
        $rawSignature = $this->derToRaw($derSignature);
        $signatureB64 = $this->base64UrlEncode($rawSignature);

        return $headerB64 . '.' . $payloadB64 . '.' . $signatureB64;
    }

    // =========================================================================
    // JCS Canonicalization Tests
    // =========================================================================

    public function testCanonicalizeProducesSortedKeys(): void
    {
        $data = [
            'z_field' => 'last',
            'a_field' => 'first',
            'm_field' => 'middle',
        ];

        $result = $this->service->canonicalize($data);

        $this->assertEquals('{"a_field":"first","m_field":"middle","z_field":"last"}', $result);
    }

    public function testCanonicalizeProducesSortedKeysRecursively(): void
    {
        $data = [
            'outer_z' => 'value',
            'outer_a' => [
                'inner_z' => 'deep',
                'inner_a' => 'deeper',
            ],
        ];

        $result = $this->service->canonicalize($data);

        $expected = '{"outer_a":{"inner_a":"deeper","inner_z":"deep"},"outer_z":"value"}';
        $this->assertEquals($expected, $result);
    }

    public function testCanonicalizePreservesArrayOrder(): void
    {
        $data = [
            'items' => ['banana', 'apple', 'cherry'],
        ];

        $result = $this->service->canonicalize($data);

        // Sequential arrays should NOT be sorted - order is preserved
        $this->assertEquals('{"items":["banana","apple","cherry"]}', $result);
    }

    public function testCanonicalizeNoExtraWhitespace(): void
    {
        $data = [
            'key' => 'value',
            'number' => 42,
            'nested' => ['a' => 1],
        ];

        $result = $this->service->canonicalize($data);

        // No spaces, no newlines
        $this->assertStringNotContainsString(' ', $result);
        $this->assertStringNotContainsString("\n", $result);
        $this->assertStringNotContainsString("\t", $result);
    }

    public function testCanonicalizeUnescapedSlashes(): void
    {
        $data = [
            'url' => 'https://example.com/path/to/resource',
        ];

        $result = $this->service->canonicalize($data);

        // Slashes should NOT be escaped
        $this->assertStringContainsString('https://example.com/path/to/resource', $result);
        $this->assertStringNotContainsString('\/', $result);
    }

    public function testCanonicalizeUnescapedUnicode(): void
    {
        $data = [
            'name' => "Muller",
        ];

        $result = $this->service->canonicalize($data);

        // Unicode should NOT be escaped to \uXXXX
        $this->assertStringContainsString('Muller', $result);
    }

    public function testCanonicalizeHandlesEmptyObject(): void
    {
        $data = [];

        $result = $this->service->canonicalize($data);

        // Empty associative array should be empty JSON array
        // PHP json_encode treats [] as array, not object
        $this->assertEquals('[]', $result);
    }

    public function testCanonicalizeDeeplyNested(): void
    {
        $data = [
            'level1_b' => [
                'level2_b' => [
                    'level3_b' => 'value_b',
                    'level3_a' => 'value_a',
                ],
                'level2_a' => 'value',
            ],
            'level1_a' => 'top',
        ];

        $result = $this->service->canonicalize($data);

        $expected = '{"level1_a":"top","level1_b":{"level2_a":"value","level2_b":{"level3_a":"value_a","level3_b":"value_b"}}}';
        $this->assertEquals($expected, $result);
    }

    public function testCanonicalizeWithMixedArraysAndObjects(): void
    {
        $data = [
            'totals' => [
                ['type' => 'subtotal', 'amount' => 5000],
                ['type' => 'tax', 'amount' => 400],
                ['type' => 'total', 'amount' => 5400],
            ],
            'currency' => 'EUR',
            'id' => 'chk_123',
        ];

        $result = $this->service->canonicalize($data);

        // Keys sorted, but array elements preserve order. Object keys within array elements sorted too.
        $decoded = json_decode($result, true);
        $keys = array_keys($decoded);
        $this->assertEquals(['currency', 'id', 'totals'], $keys);

        // Array element order preserved
        $this->assertEquals('subtotal', $decoded['totals'][0]['type']);
        $this->assertEquals('tax', $decoded['totals'][1]['type']);
        $this->assertEquals('total', $decoded['totals'][2]['type']);

        // Keys within each array element are sorted
        $this->assertEquals(['amount', 'type'], array_keys($decoded['totals'][0]));
    }

    // =========================================================================
    // AP2 Field Exclusion Tests
    // =========================================================================

    public function testAp2FieldExcludedFromCanonicalization(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $checkoutWithAp2 = [
            'id' => 'chk_test',
            'status' => 'ready_for_complete',
            'currency' => 'EUR',
            'ap2' => ['merchant_authorization' => 'existing_value'],
        ];

        $checkoutWithoutAp2 = [
            'id' => 'chk_test',
            'status' => 'ready_for_complete',
            'currency' => 'EUR',
        ];

        // Both should produce the same merchant authorization since ap2 is excluded
        $auth1 = $this->service->createMerchantAuthorization($checkoutWithAp2, $context);
        $auth2 = $this->service->createMerchantAuthorization($checkoutWithoutAp2, $context);

        // Both signatures should verify against the same canonical data
        // They won't be identical (ECDSA is non-deterministic), but both should verify
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $canonical = $this->service->canonicalize($checkoutWithoutAp2);

        $this->assertTrue(
            $this->signatureService->verifyRequestSignature($auth1, $canonical, [$jwk]),
            'Authorization from checkout WITH ap2 should verify against canonical data'
        );
        $this->assertTrue(
            $this->signatureService->verifyRequestSignature($auth2, $canonical, [$jwk]),
            'Authorization from checkout WITHOUT ap2 should verify against canonical data'
        );
    }

    // =========================================================================
    // Merchant Authorization Tests
    // =========================================================================

    public function testCreateMerchantAuthorizationProducesDetachedJws(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $checkoutData = [
            'id' => 'chk_abc123',
            'status' => 'ready_for_complete',
            'currency' => 'EUR',
            'line_items' => [
                ['item' => ['id' => 'prod1', 'title' => 'Widget', 'price' => 2500], 'quantity' => 2],
            ],
            'totals' => [
                ['type' => 'subtotal', 'amount' => 5000],
                ['type' => 'total', 'amount' => 5000],
            ],
        ];

        $authorization = $this->service->createMerchantAuthorization($checkoutData, $context);

        // Should be detached JWS format: header..signature
        $this->assertNotEmpty($authorization);
        $parts = explode('.', $authorization);
        $this->assertCount(3, $parts, 'Detached JWS should have 3 parts');
        $this->assertEquals('', $parts[1], 'Payload section should be empty for detached JWS');

        // Header should contain ES256 algorithm
        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $this->assertEquals('ES256', $header['alg']);
        $this->assertEquals($this->testKeyId, $header['kid']);
    }

    public function testMerchantAuthorizationCanBeVerified(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $checkoutData = [
            'id' => 'chk_verify_test',
            'status' => 'ready_for_complete',
            'currency' => 'USD',
            'line_items' => [
                ['item' => ['id' => 'item_1', 'title' => 'Test Item', 'price' => 1000], 'quantity' => 1],
            ],
            'totals' => [
                ['type' => 'total', 'amount' => 1190],
            ],
        ];

        // Create authorization
        $authorization = $this->service->createMerchantAuthorization($checkoutData, $context);

        // Verify using the existing verification service
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // The canonical JSON (without ap2) should match what was signed
        $canonicalJson = $this->service->canonicalize($checkoutData);
        $result = $this->signatureService->verifyRequestSignature($authorization, $canonicalJson, [$jwk]);

        $this->assertTrue($result, 'Merchant authorization should verify against canonical data');
    }

    public function testEmbedMerchantAuthorization(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $ucpCheckout = [
            'id' => 'chk_embed_test',
            'status' => 'ready_for_complete',
            'currency' => 'EUR',
            'totals' => [['type' => 'total', 'amount' => 1000]],
        ];

        $result = $this->service->embedMerchantAuthorization($ucpCheckout, $context);

        // Should have ap2.merchant_authorization
        $this->assertArrayHasKey('ap2', $result);
        $this->assertArrayHasKey('merchant_authorization', $result['ap2']);
        $this->assertNotEmpty($result['ap2']['merchant_authorization']);
        $this->assertStringContainsString('..', $result['ap2']['merchant_authorization']);
    }

    public function testMerchantAuthorizationRejectsModifiedData(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $checkoutData = [
            'id' => 'chk_tamper_test',
            'status' => 'ready_for_complete',
            'currency' => 'EUR',
            'totals' => [['type' => 'total', 'amount' => 1000]],
        ];

        // Create authorization
        $authorization = $this->service->createMerchantAuthorization($checkoutData, $context);

        // Tamper with the data
        $tamperedData = $checkoutData;
        $tamperedData['totals'] = [['type' => 'total', 'amount' => 999]];

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);
        $tamperedCanonical = $this->service->canonicalize($tamperedData);

        $result = $this->signatureService->verifyRequestSignature($authorization, $tamperedCanonical, [$jwk]);

        $this->assertFalse($result, 'Should reject authorization when data is tampered');
    }

    // =========================================================================
    // Checkout Mandate Verification Tests
    // =========================================================================

    public function testVerifyCheckoutMandateWithValidMandate(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Generate platform keys
        $platformKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $platformKeyId = 'platform_key_2026';
        $platformJwk = $this->keyManagementService->pemToJwk($platformKeyPair['public'], $platformKeyId);

        // Mock platform profile service to return platform keys
        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([$platformJwk]);

        // Create a valid mandate JWT
        $mandatePayload = [
            'iss' => 'https://platform.example.com',
            'checkout_id' => 'chk_mandate_test',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $mandate = $this->createSignedMandate($mandatePayload, $platformKeyPair['private'], $platformKeyId);

        $checkoutData = [
            'id' => 'chk_mandate_test',
            'status' => 'ready_for_complete',
        ];

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            $checkoutData,
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertTrue($result['valid'], 'Valid mandate should verify successfully');
        $this->assertNull($result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsExpiredMandate(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Generate platform keys
        $platformKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $platformKeyId = 'platform_key_2026';
        $platformJwk = $this->keyManagementService->pemToJwk($platformKeyPair['public'], $platformKeyId);

        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([$platformJwk]);

        // Create an EXPIRED mandate
        $mandatePayload = [
            'iss' => 'https://platform.example.com',
            'checkout_id' => 'chk_expired_test',
            'exp' => time() - 3600, // Already expired
            'iat' => time() - 7200,
        ];

        $mandate = $this->createSignedMandate($mandatePayload, $platformKeyPair['private'], $platformKeyId);

        $checkoutData = [
            'id' => 'chk_expired_test',
            'status' => 'ready_for_complete',
        ];

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            $checkoutData,
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('mandate_expired', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsScopeMismatch(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Generate platform keys
        $platformKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $platformKeyId = 'platform_key_2026';
        $platformJwk = $this->keyManagementService->pemToJwk($platformKeyPair['public'], $platformKeyId);

        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([$platformJwk]);

        // Create mandate bound to a DIFFERENT checkout
        $mandatePayload = [
            'iss' => 'https://platform.example.com',
            'checkout_id' => 'chk_DIFFERENT_session',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $mandate = $this->createSignedMandate($mandatePayload, $platformKeyPair['private'], $platformKeyId);

        $checkoutData = [
            'id' => 'chk_my_session',
            'status' => 'ready_for_complete',
        ];

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            $checkoutData,
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('mandate_scope_mismatch', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsInvalidSignature(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Generate platform keys
        $platformKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $platformKeyId = 'platform_key_2026';
        $platformJwk = $this->keyManagementService->pemToJwk($platformKeyPair['public'], $platformKeyId);

        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([$platformJwk]);

        // Create mandate signed with a DIFFERENT key
        $wrongKeyPair = $this->keyManagementService->generateEcP256KeyPair();

        $mandatePayload = [
            'iss' => 'https://platform.example.com',
            'checkout_id' => 'chk_wrong_sig',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $mandate = $this->createSignedMandate($mandatePayload, $wrongKeyPair['private'], $platformKeyId);

        $checkoutData = [
            'id' => 'chk_wrong_sig',
            'status' => 'ready_for_complete',
        ];

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            $checkoutData,
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('mandate_invalid_signature', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsMissingPlatformKeys(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // No platform keys available
        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([]);

        $mandate = 'eyJhbGciOiJFUzI1NiJ9.eyJ0ZXN0IjoiZGF0YSJ9.fake_signature';

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            ['id' => 'chk_test'],
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('agent_missing_key', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsNullProfileUrl(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        $mandate = 'eyJhbGciOiJFUzI1NiJ9.eyJ0ZXN0IjoiZGF0YSJ9.fake_signature';

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            ['id' => 'chk_test'],
            $context,
            null // No profile URL
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('agent_missing_key', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsInvalidJwtFormat(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Not a valid JWT (wrong number of parts)
        $result = $this->service->verifyCheckoutMandate(
            'not-a-jwt',
            ['id' => 'chk_test'],
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('mandate_invalid_signature', $result['error_code']);
    }

    public function testVerifyCheckoutMandateRejectsUnsupportedAlgorithm(): void
    {
        $this->configureShopKeys();
        $context = $this->createSalesChannelContext();

        // Generate platform keys
        $platformKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $platformKeyId = 'platform_key_2026';
        $platformJwk = $this->keyManagementService->pemToJwk($platformKeyPair['public'], $platformKeyId);

        $this->platformProfileService
            ->method('getSigningKeys')
            ->willReturn([$platformJwk]);

        // Create a JWT with wrong algorithm in header
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'kid' => $platformKeyId]));
        $payload = $this->base64UrlEncode(json_encode(['checkout_id' => 'chk_test', 'exp' => time() + 3600]));
        $mandate = $header . '.' . $payload . '.fake_signature';

        $result = $this->service->verifyCheckoutMandate(
            $mandate,
            ['id' => 'chk_test'],
            $context,
            'https://platform.example.com/.well-known/ucp'
        );

        $this->assertFalse($result['valid']);
        $this->assertEquals('mandate_invalid_signature', $result['error_code']);
    }

    // =========================================================================
    // Capability Detection Tests
    // =========================================================================

    public function testIsAp2ActiveWithAp2Capability(): void
    {
        $capabilities = [
            ['name' => Ucp::CAPABILITY_CHECKOUT, 'version' => '2026-01-23'],
            ['name' => Ucp::CAPABILITY_AP2_MANDATE, 'version' => '2026-01-23'],
        ];

        $this->assertTrue($this->service->isAp2Active($capabilities));
    }

    public function testIsAp2ActiveWithoutAp2Capability(): void
    {
        $capabilities = [
            ['name' => Ucp::CAPABILITY_CHECKOUT, 'version' => '2026-01-23'],
            ['name' => Ucp::CAPABILITY_FULFILLMENT, 'version' => '2026-01-23'],
        ];

        $this->assertFalse($this->service->isAp2Active($capabilities));
    }

    public function testIsAp2ActiveWithEmptyCapabilities(): void
    {
        $this->assertFalse($this->service->isAp2Active([]));
    }

    // =========================================================================
    // Helper methods (JWT creation for tests)
    // =========================================================================

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string|false
    {
        $data = strtr($data, '-_', '+/');
        $padding = \strlen($data) % 4;
        if ($padding > 0) {
            $data .= str_repeat('=', 4 - $padding);
        }

        return base64_decode($data, true);
    }

    /**
     * Convert DER-encoded ECDSA signature to raw format (r || s).
     */
    private function derToRaw(string $der): string
    {
        if (\strlen($der) < 8 || \ord($der[0]) !== 0x30) {
            throw new \RuntimeException('Invalid DER signature format');
        }

        $offset = 2;

        // Parse R
        if (\ord($der[$offset]) !== 0x02) {
            throw new \RuntimeException('Invalid DER signature: expected integer for R');
        }
        $rLength = \ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLength);
        $offset += 2 + $rLength;

        // Parse S
        if (\ord($der[$offset]) !== 0x02) {
            throw new \RuntimeException('Invalid DER signature: expected integer for S');
        }
        $sLength = \ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLength);

        // Remove leading zeros and pad to 32 bytes
        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad($r, 32, "\x00", \STR_PAD_LEFT);
        $s = str_pad($s, 32, "\x00", \STR_PAD_LEFT);

        return $r . $s;
    }
}
