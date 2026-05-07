<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SwagUcp\Service\KeyManagementService;
use SwagUcp\Service\SignatureVerificationService;

/**
 * Tests for RFC 9421 HTTP Message Signatures implementation.
 *
 * Verifies compliance with:
 * - RFC 9421 (HTTP Message Signatures)
 * - RFC 9530 (Content-Digest / Digest Fields)
 * - ES256 (ECDSA P-256 + SHA-256) raw r||s encoding
 * - UCP specification signature requirements
 */
class Rfc9421SignatureTest extends TestCase
{
    private SignatureVerificationService $service;
    private KeyManagementService $keyManagementService;
    private SystemConfigService $systemConfigService;

    private string $testPublicKeyPem;
    private string $testPrivateKeyPem;
    private string $testKeyId = 'merchant-2026';

    protected function setUp(): void
    {
        parent::setUp();

        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->keyManagementService = new KeyManagementService($this->systemConfigService);
        $this->service = new SignatureVerificationService($this->keyManagementService);

        // Generate test keys
        $keyPair = $this->keyManagementService->generateEcP256KeyPair();
        $this->assertNotNull($keyPair, 'Test key generation failed');
        $this->testPublicKeyPem = $keyPair['public'];
        $this->testPrivateKeyPem = $keyPair['private'];
    }

    // =====================================================================
    // Content-Digest Tests
    // =====================================================================

    public function testCreateContentDigestProducesCorrectFormat(): void
    {
        $body = '{"checkout":{"id":"chk_123","status":"ready_for_complete"}}';

        $digest = $this->service->createContentDigest($body);

        // Must match sha-256=:BASE64:
        $this->assertMatchesRegularExpression(
            '/^sha-256=:[A-Za-z0-9+\/=]+:$/',
            $digest,
            'Content-Digest must use sha-256=:BASE64: format per RFC 9530'
        );
    }

    public function testCreateContentDigestIsDeterministic(): void
    {
        $body = '{"test":"deterministic"}';

        $digest1 = $this->service->createContentDigest($body);
        $digest2 = $this->service->createContentDigest($body);

        $this->assertSame($digest1, $digest2, 'Content-Digest must be deterministic');
    }

    public function testCreateContentDigestDiffersForDifferentBodies(): void
    {
        $digest1 = $this->service->createContentDigest('{"a":1}');
        $digest2 = $this->service->createContentDigest('{"a":2}');

        $this->assertNotSame($digest1, $digest2, 'Different bodies must produce different digests');
    }

    public function testCreateContentDigestWorksOnEmptyBody(): void
    {
        $digest = $this->service->createContentDigest('');

        $this->assertMatchesRegularExpression('/^sha-256=:[A-Za-z0-9+\/=]+:$/', $digest);

        // SHA-256 of empty string is known
        $expected = 'sha-256=:' . base64_encode(hash('sha256', '', true)) . ':';
        $this->assertSame($expected, $digest);
    }

    public function testCreateContentDigestHashesRawBytes(): void
    {
        // Per RFC 9530, the digest is computed over the raw body bytes
        $body = '{"key":"value"}';
        $expectedHash = hash('sha256', $body, true);
        $expected = 'sha-256=:' . base64_encode($expectedHash) . ':';

        $this->assertSame($expected, $this->service->createContentDigest($body));
    }

    // =====================================================================
    // Response Signing Tests
    // =====================================================================

    public function testCreateResponseSignatureReturnsRequiredHeaders(): void
    {
        $headers = $this->service->createResponseSignature(
            200,
            'application/json',
            '{"test":"data"}',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $this->assertArrayHasKey('Signature-Input', $headers);
        $this->assertArrayHasKey('Signature', $headers);
        $this->assertArrayHasKey('Content-Digest', $headers);
    }

    public function testCreateResponseSignatureInputFormat(): void
    {
        $headers = $this->service->createResponseSignature(
            201,
            'application/json',
            '{"checkout":{"id":"chk_123"}}',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $sigInput = $headers['Signature-Input'];

        // Must start with sig1=
        $this->assertStringStartsWith('sig1=', $sigInput);

        // Must contain the three response components
        $this->assertStringContainsString('"@status"', $sigInput);
        $this->assertStringContainsString('"content-digest"', $sigInput);
        $this->assertStringContainsString('"content-type"', $sigInput);

        // Must contain created and keyid parameters
        $this->assertMatchesRegularExpression('/created=\d+/', $sigInput);
        $this->assertStringContainsString('keyid="' . $this->testKeyId . '"', $sigInput);
    }

    public function testCreateResponseSignatureValueFormat(): void
    {
        $headers = $this->service->createResponseSignature(
            200,
            'application/json',
            '{"test":"data"}',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Signature must use sig1=:BASE64: format
        $this->assertMatchesRegularExpression(
            '/^sig1=:[A-Za-z0-9+\/=]+:$/',
            $headers['Signature'],
            'Signature must use sig1=:BASE64: format per RFC 9421'
        );
    }

    public function testCreateResponseSignatureEs256RawFormat(): void
    {
        $headers = $this->service->createResponseSignature(
            200,
            'application/json',
            '{"test":"data"}',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Extract raw signature bytes
        preg_match('/^sig1=:([A-Za-z0-9+\/=]+):$/', $headers['Signature'], $matches);
        $signatureRaw = base64_decode($matches[1]);

        // ES256 raw r||s signature must be exactly 64 bytes
        $this->assertEquals(
            64,
            \strlen($signatureRaw),
            'ES256 signature must be 64 bytes (32 r + 32 s) in raw r||s encoding'
        );
    }

    public function testCreateResponseSignatureContentDigestMatchesBody(): void
    {
        $body = '{"checkout":{"id":"chk_abc"}}';

        $headers = $this->service->createResponseSignature(
            200,
            'application/json',
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Content-Digest must match what createContentDigest produces
        $expectedDigest = $this->service->createContentDigest($body);
        $this->assertSame($expectedDigest, $headers['Content-Digest']);
    }

    // =====================================================================
    // Request Signing Tests
    // =====================================================================

    public function testCreateRequestSignature9421WithBody(): void
    {
        $headers = $this->service->createRequestSignature9421(
            'POST',
            'merchant.example.com',
            '/ucp/checkout-sessions',
            [
                'ucp-agent' => 'profile="https://platform.example/.well-known/ucp"',
                'idempotency-key' => '550e8400-e29b-41d4-a716-446655440000',
                'content-type' => 'application/json',
            ],
            '{"checkout":{"line_items":[{"id":"prod_123","quantity":2}]}}',
            $this->testPrivateKeyPem,
            'platform-2026',
        );

        $this->assertArrayHasKey('Signature-Input', $headers);
        $this->assertArrayHasKey('Signature', $headers);
        $this->assertArrayHasKey('Content-Digest', $headers);

        $sigInput = $headers['Signature-Input'];
        $this->assertStringContainsString('"@method"', $sigInput);
        $this->assertStringContainsString('"@authority"', $sigInput);
        $this->assertStringContainsString('"@path"', $sigInput);
        $this->assertStringContainsString('"ucp-agent"', $sigInput);
        $this->assertStringContainsString('"idempotency-key"', $sigInput);
        $this->assertStringContainsString('"content-digest"', $sigInput);
        $this->assertStringContainsString('"content-type"', $sigInput);
    }

    public function testCreateRequestSignature9421WithoutBody(): void
    {
        $headers = $this->service->createRequestSignature9421(
            'GET',
            'merchant.example.com',
            '/ucp/checkout-sessions/chk_123',
            [],
            '',
            $this->testPrivateKeyPem,
            'platform-2026',
        );

        $this->assertArrayHasKey('Signature-Input', $headers);
        $this->assertArrayHasKey('Signature', $headers);
        $this->assertArrayNotHasKey('Content-Digest', $headers);

        $sigInput = $headers['Signature-Input'];
        $this->assertStringContainsString('"@method"', $sigInput);
        $this->assertStringContainsString('"@authority"', $sigInput);
        $this->assertStringContainsString('"@path"', $sigInput);
        $this->assertStringNotContainsString('"content-digest"', $sigInput);
        $this->assertStringNotContainsString('"content-type"', $sigInput);
    }

    // =====================================================================
    // Signature Base Construction Tests
    // =====================================================================

    public function testSignatureBaseStringForResponse(): void
    {
        // We can verify the base string construction by signing and verifying
        // with the same parameters
        $body = '{"checkout":{"id":"chk_123","status":"ready_for_complete"}}';
        $statusCode = 201;
        $contentType = 'application/json';

        $headers = $this->service->createResponseSignature(
            $statusCode,
            $contentType,
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // The signature should be verifiable if we reconstruct the same base
        // We verify this via the round-trip test below
        $this->assertNotEmpty($headers['Signature']);
    }

    // =====================================================================
    // Request Verification Tests
    // =====================================================================

    public function testVerifyRequestSignature9421RoundTrip(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"checkout":{"line_items":[{"id":"prod_123","quantity":2}]}}';

        $requestHeaders = [
            'ucp-agent' => 'UCP/2026-01-11 profile="https://api.openai.com/.well-known/ucp"',
            'content-type' => 'application/json',
        ];

        // Create signature
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            $requestHeaders,
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Get public key in JWK format
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // Build verification headers
        $verifyHeaders = array_merge($requestHeaders, [
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ]);

        // Verify
        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertTrue($result, 'RFC 9421 sign-then-verify round-trip must succeed');
    }

    public function testVerifyRequestSignature9421RejectsTamperedBody(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $originalBody = '{"checkout":{"line_items":[{"id":"prod_123","quantity":2}]}}';

        // Sign with original body
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $originalBody,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // Tamper with the body
        $tamperedBody = '{"checkout":{"line_items":[{"id":"prod_999","quantity":99}]}}';
        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $tamperedBody,
            'content-digest' => $this->service->createContentDigest($tamperedBody),
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject signature when body is tampered');
    }

    public function testVerifyRequestSignature9421RejectsTamperedContentDigest(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"checkout":{"id":"chk_123"}}';

        // Sign normally
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // Provide correct body but wrong content-digest header
        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => 'sha-256=:TAMPERED_DIGEST_VALUE=:',
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject when Content-Digest header is tampered');
    }

    public function testVerifyRequestSignature9421RejectsWrongKey(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"test":"data"}';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Generate a different key pair
        $wrongKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $wrongJwk = $this->keyManagementService->pemToJwk($wrongKeyPair['public'], $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$wrongJwk],
        );

        $this->assertFalse($result, 'Must reject signature verified with wrong key');
    }

    public function testVerifyRequestSignature9421RejectsTamperedMethod(): void
    {
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"test":"data"}';

        // Sign with POST
        $sigHeaders = $this->service->createRequestSignature9421(
            'POST',
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        // Verify with PUT (method confusion attack)
        $result = $this->service->verifyRequestSignature9421(
            'PUT',
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject when HTTP method differs (method confusion attack)');
    }

    public function testVerifyRequestSignature9421RejectsTamperedPath(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $body = '{"test":"data"}';

        // Sign with /ucp/checkout-sessions
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            '/ucp/checkout-sessions',
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        // Verify with different path (endpoint confusion attack)
        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            '/ucp/orders',
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject when request path differs (endpoint confusion attack)');
    }

    public function testVerifyRequestSignature9421RejectsTamperedAuthority(): void
    {
        $method = 'POST';
        $path = '/ucp/checkout-sessions';
        $body = '{"test":"data"}';

        // Sign with shop.ddev.site
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            'shop.ddev.site',
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        // Verify with different authority (cross-host relay attack)
        $result = $this->service->verifyRequestSignature9421(
            $method,
            'evil.example.com',
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject when authority differs (cross-host relay attack)');
    }

    public function testVerifyRequestSignature9421FindsKeyByKid(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"test":"data"}';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Create array with wrong key first, correct key second
        $wrongKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $wrongJwk = $this->keyManagementService->pemToJwk($wrongKeyPair['public'], 'wrong-key-id');
        $correctJwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$wrongJwk, $correctJwk],
        );

        $this->assertTrue($result, 'Must find the correct key by kid in the signing_keys array');
    }

    public function testVerifyRequestSignature9421RejectsKeyNotFound(): void
    {
        $method = 'GET';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions/chk_123';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            [],
            '',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Provide keys with different key IDs only
        $otherKeyPair = $this->keyManagementService->generateEcP256KeyPair();
        $otherJwk = $this->keyManagementService->pemToJwk($otherKeyPair['public'], 'other-key-id');

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            [],
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$otherJwk],
        );

        $this->assertFalse($result, 'Must reject when keyid is not found in signing_keys');
    }

    public function testVerifyRequestSignature9421RejectsInvalidSignatureFormat(): void
    {
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $result = $this->service->verifyRequestSignature9421(
            'GET',
            'shop.ddev.site',
            '/ucp/checkout-sessions/chk_123',
            [],
            'sig1=("@method" "@authority" "@path");keyid="' . $this->testKeyId . '"',
            'invalid-signature-format',
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject invalid signature format');
    }

    public function testVerifyRequestSignature9421RejectsInvalidSignatureInputFormat(): void
    {
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $result = $this->service->verifyRequestSignature9421(
            'GET',
            'shop.ddev.site',
            '/ucp/checkout-sessions/chk_123',
            [],
            'malformed-input-without-equals',
            'sig1=:AAAA:',
            [$jwk],
        );

        $this->assertFalse($result, 'Must reject malformed Signature-Input');
    }

    // =====================================================================
    // Response Signing + Verification Round-Trip Test
    // =====================================================================

    public function testResponseSigningVerificationRoundTrip(): void
    {
        $body = '{"checkout":{"id":"chk_123","status":"ready_for_complete"}}';
        $statusCode = 201;
        $contentType = 'application/json';

        // Sign the response
        $sigHeaders = $this->service->createResponseSignature(
            $statusCode,
            $contentType,
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        // Parse and verify manually
        // 1. Verify Content-Digest
        $expectedDigest = $this->service->createContentDigest($body);
        $this->assertSame($expectedDigest, $sigHeaders['Content-Digest']);

        // 2. Parse Signature-Input
        $sigInput = $sigHeaders['Signature-Input'];
        $this->assertStringStartsWith('sig1=', $sigInput);

        // 3. Reconstruct signature base
        $sigInputValue = substr($sigInput, 5); // Remove "sig1="
        $signatureBase = '"@status": ' . $statusCode . "\n"
            . '"content-digest": ' . $sigHeaders['Content-Digest'] . "\n"
            . '"content-type": ' . $contentType . "\n"
            . '"@signature-params": ' . $sigInputValue;

        // 4. Extract raw signature
        preg_match('/^sig1=:([A-Za-z0-9+\/=]+):$/', $sigHeaders['Signature'], $matches);
        $signatureRaw = base64_decode($matches[1]);

        // 5. Verify using the public key
        $publicKey = openssl_pkey_get_public($this->testPublicKeyPem);
        $this->assertNotFalse($publicKey);

        // Convert raw r||s to DER for OpenSSL
        $r = substr($signatureRaw, 0, 32);
        $s = substr($signatureRaw, 32, 32);
        $r = ltrim($r, "\x00") ?: "\x00";
        $s = ltrim($s, "\x00") ?: "\x00";
        if (\ord($r[0]) & 0x80) {
            $r = "\x00" . $r;
        }
        if (\ord($s[0]) & 0x80) {
            $s = "\x00" . $s;
        }
        $rLen = \strlen($r);
        $sLen = \strlen($s);
        $totalLen = 4 + $rLen + $sLen;
        $derSignature = "\x30" . \chr($totalLen) . "\x02" . \chr($rLen) . $r . "\x02" . \chr($sLen) . $s;

        $verifyResult = openssl_verify($signatureBase, $derSignature, $publicKey, \OPENSSL_ALGO_SHA256);
        $this->assertEquals(1, $verifyResult, 'Response signature must verify against reconstructed base string');
    }

    // =====================================================================
    // GET Request (No Body) Round-Trip Test
    // =====================================================================

    public function testGetRequestSignatureRoundTrip(): void
    {
        $method = 'GET';
        $authority = 'merchant.example.com';
        $path = '/ucp/checkout-sessions/chk_123';

        // Sign GET request (no body, no idempotency key)
        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            [],
            '',
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // Verify
        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            [],
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertTrue($result, 'GET request signature round-trip must succeed');
    }

    // =====================================================================
    // Backward Compatibility Tests
    // =====================================================================

    public function testLegacyDetachedJwsStillWorks(): void
    {
        $this->configureTestKeys();

        $body = '{"order_id":"order123","event":"shipped"}';

        // Create legacy detached JWS signature
        $signature = $this->service->createRequestSignature($body, 'test-channel');

        // Verify with legacy method
        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);
        $result = $this->service->verifyRequestSignature($signature, $body, [$jwk]);

        $this->assertTrue($result, 'Legacy detached JWS signing+verification must still work');
    }

    public function testLegacyAndRfc9421Coexist(): void
    {
        $this->configureTestKeys();

        $body = '{"test":"coexistence"}';

        // Create both signature types
        $legacySignature = $this->service->createRequestSignature($body, 'test-channel');
        $rfc9421Headers = $this->service->createRequestSignature9421(
            'POST',
            'shop.example.com',
            '/ucp/webhooks',
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        // Both should verify independently
        $legacyResult = $this->service->verifyRequestSignature($legacySignature, $body, [$jwk]);
        $this->assertTrue($legacyResult, 'Legacy signature must verify');

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $rfc9421Headers['Content-Digest'],
        ];
        $rfc9421Result = $this->service->verifyRequestSignature9421(
            'POST',
            'shop.example.com',
            '/ucp/webhooks',
            $verifyHeaders,
            $rfc9421Headers['Signature-Input'],
            $rfc9421Headers['Signature'],
            [$jwk],
        );
        $this->assertTrue($rfc9421Result, 'RFC 9421 signature must verify');
    }

    // =====================================================================
    // Edge Case Tests
    // =====================================================================

    public function testSignatureWithUcpAgentHeader(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"checkout":{}}';
        $ucpAgent = 'UCP/2026-01-11 profile="https://api.openai.com/.well-known/ucp"';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            [
                'ucp-agent' => $ucpAgent,
                'content-type' => 'application/json',
            ],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $this->assertStringContainsString('"ucp-agent"', $sigHeaders['Signature-Input']);

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'ucp-agent' => $ucpAgent,
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertTrue($result, 'Signature with UCP-Agent header must verify');
    }

    public function testSignatureWithIdempotencyKey(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"checkout":{}}';
        $idempotencyKey = '550e8400-e29b-41d4-a716-446655440000';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            [
                'idempotency-key' => $idempotencyKey,
                'content-type' => 'application/json',
            ],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $this->assertStringContainsString('"idempotency-key"', $sigHeaders['Signature-Input']);

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'idempotency-key' => $idempotencyKey,
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        $result = $this->service->verifyRequestSignature9421(
            $method,
            $authority,
            $path,
            $verifyHeaders,
            $sigHeaders['Signature-Input'],
            $sigHeaders['Signature'],
            [$jwk],
        );

        $this->assertTrue($result, 'Signature with Idempotency-Key header must verify');
    }

    public function testVerifyRejectsEmptyPublicKeyArray(): void
    {
        $result = $this->service->verifyRequestSignature9421(
            'GET',
            'shop.ddev.site',
            '/ucp/test',
            [],
            'sig1=("@method" "@authority" "@path");keyid="test"',
            'sig1=:AAAA:',
            [],
        );

        $this->assertFalse($result, 'Must reject when no public keys are provided');
    }

    public function testMultipleVerificationsDeterministic(): void
    {
        $method = 'POST';
        $authority = 'shop.ddev.site';
        $path = '/ucp/checkout-sessions';
        $body = '{"deterministic":"test"}';

        $sigHeaders = $this->service->createRequestSignature9421(
            $method,
            $authority,
            $path,
            ['content-type' => 'application/json'],
            $body,
            $this->testPrivateKeyPem,
            $this->testKeyId,
        );

        $jwk = $this->keyManagementService->pemToJwk($this->testPublicKeyPem, $this->testKeyId);

        $verifyHeaders = [
            'content-type' => 'application/json',
            '_body' => $body,
            'content-digest' => $sigHeaders['Content-Digest'],
        ];

        for ($i = 0; $i < 5; $i++) {
            $result = $this->service->verifyRequestSignature9421(
                $method,
                $authority,
                $path,
                $verifyHeaders,
                $sigHeaders['Signature-Input'],
                $sigHeaders['Signature'],
                [$jwk],
            );
            $this->assertTrue($result, "Verification must be deterministic (iteration $i)");
        }
    }

    // =====================================================================
    // Helper Methods
    // =====================================================================

    private function configureTestKeys(): void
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
}
