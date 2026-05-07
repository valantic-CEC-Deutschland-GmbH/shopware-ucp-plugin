<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use SwagUcp\Ucp;

/**
 * AP2 Mandate Service for UCP.
 *
 * Provides merchant authorization signing, checkout mandate verification,
 * and JCS (RFC 8785) canonicalization for the AP2 Mandate extension.
 *
 * This service wraps SignatureVerificationService for cryptographic operations
 * and adds AP2-specific logic: JCS canonicalization, mandate JWT verification,
 * scope matching, and expiration checking.
 *
 * @see https://ucp.dev/specification/ap2-mandates
 * @see https://datatracker.ietf.org/doc/html/rfc8785
 */
class Ap2MandateService
{
    use Base64UrlTrait;

    public function __construct(
        private readonly SignatureVerificationService $signatureVerificationService,
        private readonly KeyManagementService $keyManagementService,
        private readonly PlatformProfileService $platformProfileService,
    ) {
    }

    /**
     * Check if the AP2 mandate capability is active in the negotiated capabilities.
     *
     * @param list<array<string, mixed>> $capabilities
     */
    public function isAp2Active(array $capabilities): bool
    {
        return Ucp::hasCapability($capabilities, Ucp::CAPABILITY_AP2_MANDATE);
    }

    /**
     * Create a merchant authorization signature for the checkout data.
     *
     * Signs the checkout payload (excluding the `ap2` field) using ES256
     * with the shop's private key and returns a detached JWS.
     *
     * Flow:
     * 1. Remove the `ap2` key from checkout data
     * 2. Canonicalize via JCS (RFC 8785)
     * 3. Sign canonical JSON with ES256
     * 4. Return detached JWS: base64url(header)..base64url(signature)
     *
     * @param array<string, mixed> $checkoutData Checkout response data
     * @param SalesChannelContext $context Sales channel context
     *
     * @throws \RuntimeException If signing fails
     *
     * @return string Detached JWS (header..signature)
     */
    public function createMerchantAuthorization(array $checkoutData, SalesChannelContext $context): string
    {
        // Remove ap2 field before signing (per UCP AP2 spec)
        $payload = $checkoutData;
        unset($payload['ap2']);

        // Canonicalize using JCS (RFC 8785)
        $canonicalJson = $this->canonicalize($payload);

        // Sign using the existing request signature infrastructure
        // createRequestSignature produces a detached JWS over the canonical bytes
        return $this->signatureVerificationService->createRequestSignature(
            $canonicalJson,
            $context->getSalesChannelId()
        );
    }

    /**
     * Verify a checkout mandate from the platform.
     *
     * The mandate is a signed JWT/credential from the platform proving
     * user authorization. This method:
     * 1. Decodes the JWT header to find the signing key ID
     * 2. Resolves the platform's public keys
     * 3. Verifies the JWT signature
     * 4. Checks expiration (exp claim)
     * 5. Verifies scope (checkout_id matches the session)
     *
     * @param string $mandate The checkout mandate JWT from the platform
     * @param array<string, mixed> $checkoutData Current checkout session data
     * @param SalesChannelContext $context Sales channel context
     * @param string|null $platformProfileUrl Platform profile URL for key fetching
     *
     * @return array{valid: bool, error_code: string|null} Validation result with error code
     */
    public function verifyCheckoutMandate(
        string $mandate,
        array $checkoutData,
        SalesChannelContext $context,
        ?string $platformProfileUrl = null,
    ): array {
        try {
            // Decode JWT parts
            $parts = explode('.', $mandate);
            if (\count($parts) !== 3) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            [$headerB64, $payloadB64, $signatureB64] = $parts;

            // Decode and validate header
            $headerJson = $this->base64UrlDecode($headerB64);
            if ($headerJson === false) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            $header = json_decode($headerJson, true);
            if (!\is_array($header)) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            // Verify algorithm is ES256/ES384/ES512
            $alg = $header['alg'] ?? '';
            if (!\in_array($alg, ['ES256', 'ES384', 'ES512'], true)) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            $kid = $header['kid'] ?? null;

            // Resolve platform signing keys
            $platformKeys = $this->resolvePlatformKeys($platformProfileUrl);
            if (empty($platformKeys)) {
                return ['valid' => false, 'error_code' => 'agent_missing_key'];
            }

            // Find matching key by kid
            $matchingKey = null;
            foreach ($platformKeys as $key) {
                if ($kid === null || ($key['kid'] ?? '') === $kid) {
                    $matchingKey = $key;
                    break;
                }
            }

            if ($matchingKey === null) {
                return ['valid' => false, 'error_code' => 'agent_missing_key'];
            }

            // Convert JWK to PEM for verification
            $publicKeyPem = $this->keyManagementService->jwkToPem($matchingKey);
            if ($publicKeyPem === null) {
                return ['valid' => false, 'error_code' => 'agent_missing_key'];
            }

            // Verify signature
            $signingInput = $headerB64 . '.' . $payloadB64;
            $signatureRaw = $this->base64UrlDecode($signatureB64);
            if ($signatureRaw === false) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            if (!$this->verifySignature($signingInput, $signatureRaw, $publicKeyPem)) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            // Decode payload
            $payloadJson = $this->base64UrlDecode($payloadB64);
            if ($payloadJson === false) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            $payload = json_decode($payloadJson, true);
            if (!\is_array($payload)) {
                return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
            }

            // Verify expiration
            if (isset($payload['exp'])) {
                if ($payload['exp'] < time()) {
                    return ['valid' => false, 'error_code' => 'mandate_expired'];
                }
            }

            // Verify scope: checkout_id must match the session
            $checkoutId = $checkoutData['id'] ?? null;
            $mandateCheckoutId = $payload['checkout_id'] ?? null;

            if ($checkoutId !== null && $mandateCheckoutId !== null && $checkoutId !== $mandateCheckoutId) {
                return ['valid' => false, 'error_code' => 'mandate_scope_mismatch'];
            }

            return ['valid' => true, 'error_code' => null];
        } catch (\Exception $e) {
            return ['valid' => false, 'error_code' => 'mandate_invalid_signature'];
        }
    }

    /**
     * Canonicalize JSON data per RFC 8785 (JSON Canonicalization Scheme).
     *
     * JCS requires:
     * - Object keys sorted lexicographically (recursively)
     * - No extra whitespace
     * - Unescaped slashes and unicode
     * - Sequential arrays (lists) preserve their order
     *
     * @param array<string, mixed> $data Data to canonicalize
     *
     * @return string Canonical JSON string
     */
    public function canonicalize(array $data): string
    {
        $sorted = $this->sortRecursive($data);

        return json_encode($sorted, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * Add merchant authorization to a checkout response array.
     *
     * Convenience method that creates the authorization and embeds it
     * in the response under ap2.merchant_authorization.
     *
     * @param array<string, mixed> $ucpCheckout The UCP checkout response
     * @param SalesChannelContext $context Sales channel context
     *
     * @return array<string, mixed> Checkout response with ap2.merchant_authorization
     */
    public function embedMerchantAuthorization(array $ucpCheckout, SalesChannelContext $context): array
    {
        $authorization = $this->createMerchantAuthorization($ucpCheckout, $context);

        $ucpCheckout['ap2'] = [
            'merchant_authorization' => $authorization,
        ];

        return $ucpCheckout;
    }

    /**
     * Recursively sort array keys for JCS canonicalization.
     *
     * Associative arrays (objects) have their keys sorted lexicographically.
     * Sequential arrays (lists) preserve their element order.
     *
     * @param mixed $data
     *
     * @return mixed
     */
    private function sortRecursive(mixed $data): mixed
    {
        if (!\is_array($data)) {
            return $data;
        }

        // Process values recursively first
        foreach ($data as $key => $value) {
            if (\is_array($value)) {
                $data[$key] = $this->sortRecursive($value);
            }
        }

        // Only sort associative arrays (objects), not sequential arrays (lists)
        if (!array_is_list($data)) {
            ksort($data, \SORT_STRING);
        }

        return $data;
    }

    /**
     * Resolve platform signing keys from the platform profile.
     *
     * @param string|null $platformProfileUrl Platform profile URL
     *
     * @return list<array<string, string>> Array of JWK public keys
     */
    private function resolvePlatformKeys(?string $platformProfileUrl): array
    {
        if ($platformProfileUrl === null || $platformProfileUrl === '') {
            return [];
        }

        return $this->platformProfileService->getSigningKeys($platformProfileUrl);
    }

    /**
     * Verify an ES256 signature using OpenSSL.
     *
     * @param string $signingInput The signed data (header.payload)
     * @param string $signatureRaw Raw signature bytes (r || s format, 64 bytes)
     * @param string $publicKeyPem Public key in PEM format
     *
     * @return bool True if signature is valid
     */
    private function verifySignature(string $signingInput, string $signatureRaw, string $publicKeyPem): bool
    {
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            return false;
        }

        // Convert raw signature (r || s) to DER format for OpenSSL
        $derSignature = $this->rawToDer($signatureRaw);

        return openssl_verify($signingInput, $derSignature, $publicKey, \OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Convert raw signature (r || s) to DER format.
     *
     * OpenSSL expects DER-encoded signatures for verification.
     */
    private function rawToDer(string $raw): string
    {
        if (\strlen($raw) !== 64) {
            $halfLen = (int) (\strlen($raw) / 2);
            $r = substr($raw, 0, $halfLen);
            $s = substr($raw, $halfLen);
        } else {
            $r = substr($raw, 0, 32);
            $s = substr($raw, 32, 32);
        }

        // Remove leading zeros but keep at least one byte
        $r = ltrim($r, "\x00") ?: "\x00";
        $s = ltrim($s, "\x00") ?: "\x00";

        // Add leading zero if high bit is set (to keep positive)
        if (\ord($r[0]) & 0x80) {
            $r = "\x00" . $r;
        }
        if (\ord($s[0]) & 0x80) {
            $s = "\x00" . $s;
        }

        $rLen = \strlen($r);
        $sLen = \strlen($s);
        $totalLen = 4 + $rLen + $sLen;

        return "\x30" . \chr($totalLen) . "\x02" . \chr($rLen) . $r . "\x02" . \chr($sLen) . $s;
    }
}
