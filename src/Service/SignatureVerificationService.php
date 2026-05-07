<?php

declare(strict_types=1);

namespace SwagUcp\Service;

/**
 * Signature Verification and Signing Service for UCP.
 *
 * Implements ES256 (ECDSA P-256 + SHA-256) signatures using:
 * - Standard JWT for internal tokens
 * - Detached JWS (RFC 7797) for webhook Request-Signature headers
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7515
 * @see https://datatracker.ietf.org/doc/html/rfc7797
 */
class SignatureVerificationService
{
    use Base64UrlTrait;

    public function __construct(
        private readonly KeyManagementService $keyManagementService,
    ) {
    }

    /**
     * Verify a Request-Signature header against a request body.
     *
     * Used by platforms to verify incoming webhooks from businesses.
     * The signature is a Detached JWS where the payload is transmitted
     * separately as the request body.
     *
     * @param string $signature The Request-Signature header value (detached JWS)
     * @param string $body The request body that was signed
     * @param list<array<string, string>> $signerPublicKeys Array of JWK public keys from signer's profile
     *
     * @return bool True if signature is valid
     */
    public function verifyRequestSignature(string $signature, string $body, array $signerPublicKeys): bool
    {
        try {
            // Parse detached JWS (header..signature - note double dot)
            $parts = explode('.', $signature);

            // Detached JWS has format: header..signature (payload is empty)
            if (\count($parts) !== 3 || $parts[1] !== '') {
                // Not a detached JWS, might be a regular JWT
                if (\count($parts) !== 3) {
                    return false;
                }
            }

            $headerB64 = $parts[0];
            $signatureB64 = $parts[2];

            // Decode and validate header
            $header = json_decode($this->base64UrlDecode($headerB64), true);
            if (!$header) {
                return false;
            }

            // Verify algorithm is ES256 (required by UCP spec)
            $alg = $header['alg'] ?? '';
            if (!\in_array($alg, ['ES256', 'ES384', 'ES512'], true)) {
                return false;
            }

            // Get key ID from header
            $kid = $header['kid'] ?? null;

            // Find matching key
            $publicKey = null;
            foreach ($signerPublicKeys as $key) {
                if ($kid === null || ($key['kid'] ?? '') === $kid) {
                    $publicKey = $key;
                    break;
                }
            }

            if ($publicKey === null) {
                return false;
            }

            // Convert JWK to PEM
            $publicKeyPem = $this->keyManagementService->jwkToPem($publicKey);
            if ($publicKeyPem === null) {
                return false;
            }

            // Reconstruct signing input for detached JWS:
            // header_base64url . "." . payload_base64url
            $payloadB64 = $this->base64UrlEncode($body);
            $signingInput = $headerB64 . '.' . $payloadB64;

            // Decode signature
            $signatureRaw = $this->base64UrlDecode($signatureB64);
            if ($signatureRaw === false) {
                return false;
            }

            // Verify based on algorithm
            return $this->verifyEs256($signingInput, $signatureRaw, $publicKeyPem);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Create a Request-Signature header for a webhook payload.
     *
     * Creates a Detached JWS (RFC 7797) where the payload is transmitted
     * separately as the request body, not in the JWS itself.
     *
     * @param string $body The request body to sign
     * @param string $salesChannelId Sales channel ID for key lookup
     *
     * @throws \RuntimeException If signing fails
     *
     * @return string Detached JWS signature (header..signature format)
     */
    public function createRequestSignature(string $body, string $salesChannelId): string
    {
        $privateKeyPem = $this->keyManagementService->getPrivateKey($salesChannelId);
        if (!$privateKeyPem) {
            throw new \RuntimeException('Private key not configured for signing');
        }

        $keyId = $this->keyManagementService->getKeyId($salesChannelId);

        // Create JWS header with key ID
        $header = [
            'alg' => 'ES256',
            'typ' => 'JWT',
            'kid' => $keyId,
        ];

        $headerB64 = $this->base64UrlEncode(json_encode($header));
        $payloadB64 = $this->base64UrlEncode($body);

        // Signing input is header.payload (per JWS spec)
        $signingInput = $headerB64 . '.' . $payloadB64;

        // Sign
        $signature = $this->signEs256($signingInput, $privateKeyPem);

        // Return detached JWS (header..signature, empty payload section)
        return $headerB64 . '..' . $this->base64UrlEncode($signature);
    }

    /**
     * Create a merchant authorization signature for AP2 mandate support.
     *
     * Signs the checkout payload (excluding ap2 field) and returns
     * a detached JWS for inclusion in ap2.merchant_authorization.
     *
     * @param array $checkout Checkout data to sign (ap2 field will be excluded)
     * @param string $salesChannelId Sales channel ID for key lookup
     *
     * @return string Detached JWS signature
     */
    public function signMerchantAuthorization(array $checkout, string $salesChannelId): string
    {
        // Remove ap2 field before signing (per UCP spec)
        $payload = $checkout;
        unset($payload['ap2']);

        // Canonicalize JSON (simple approach - sort keys recursively)
        $canonicalJson = $this->canonicalizeJson($payload);

        return $this->createRequestSignature($canonicalJson, $salesChannelId);
    }

    /**
     * Verify a merchant authorization signature.
     *
     * @param array $checkout Checkout data with ap2.merchant_authorization
     * @param array $merchantPublicKeys Merchant's public keys from their profile
     *
     * @return bool True if signature is valid
     */
    public function verifyMerchantAuthorization(array $checkout, array $merchantPublicKeys): bool
    {
        if (!isset($checkout['ap2']['merchant_authorization'])) {
            return false;
        }

        $signature = $checkout['ap2']['merchant_authorization'];

        // Remove ap2 field to reconstruct signed payload
        $payload = $checkout;
        unset($payload['ap2']);

        $canonicalJson = $this->canonicalizeJson($payload);

        return $this->verifyRequestSignature($signature, $canonicalJson, $merchantPublicKeys);
    }

    /**
     * Verify a standard JWT token signature.
     *
     * @param string $token JWT token
     * @param string $salesChannelId Sales channel ID for key lookup
     *
     * @return array|null Decoded payload if valid, null otherwise
     */
    public function verifyJwt(string $token, string $salesChannelId): ?array
    {
        try {
            $parts = explode('.', $token);
            if (\count($parts) !== 3) {
                return null;
            }

            [$headerB64, $payloadB64, $signatureB64] = $parts;

            // Decode header
            $header = json_decode($this->base64UrlDecode($headerB64), true);
            if (!$header || ($header['alg'] ?? '') !== 'ES256') {
                return null;
            }

            // Get our public keys
            $publicKeys = $this->keyManagementService->getPublicKeys($salesChannelId);

            // Try to verify with each key
            foreach ($publicKeys as $keyData) {
                $publicKeyPem = $this->keyManagementService->jwkToPem($keyData);
                if ($publicKeyPem === null) {
                    continue;
                }

                $signingInput = $headerB64 . '.' . $payloadB64;
                $signatureRaw = $this->base64UrlDecode($signatureB64);

                if ($signatureRaw !== false && $this->verifyEs256($signingInput, $signatureRaw, $publicKeyPem)) {
                    // Signature valid, return decoded payload
                    $payload = json_decode($this->base64UrlDecode($payloadB64), true);

                    return \is_array($payload) ? $payload : null;
                }
            }

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Create a JWT token.
     *
     * @param array $payload JWT payload
     * @param string $salesChannelId Sales channel ID for key lookup
     *
     * @return string JWT token
     */
    public function createJwt(array $payload, string $salesChannelId): string
    {
        $privateKeyPem = $this->keyManagementService->getPrivateKey($salesChannelId);
        if (!$privateKeyPem) {
            throw new \RuntimeException('Private key not configured');
        }

        $keyId = $this->keyManagementService->getKeyId($salesChannelId);

        $header = [
            'alg' => 'ES256',
            'typ' => 'JWT',
            'kid' => $keyId,
        ];

        $headerB64 = $this->base64UrlEncode(json_encode($header));
        $payloadB64 = $this->base64UrlEncode(json_encode($payload));

        $signingInput = $headerB64 . '.' . $payloadB64;
        $signature = $this->signEs256($signingInput, $privateKeyPem);

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    /**
     * Sign data using ES256 (ECDSA P-256 + SHA-256).
     *
     * @param string $data Data to sign
     * @param string $privateKeyPem Private key in PEM format
     *
     * @return string Raw signature (r || s format, 64 bytes)
     */
    private function signEs256(string $data, string $privateKeyPem): string
    {
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false) {
            throw new \RuntimeException('Invalid private key');
        }

        $signature = '';
        if (!openssl_sign($data, $signature, $privateKey, \OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Failed to create signature');
        }

        // Convert DER signature to raw format for ES256/JWT
        return $this->derToRaw($signature);
    }

    /**
     * Verify ES256 signature.
     *
     * @param string $data Signed data
     * @param string $signatureRaw Raw signature (r || s format)
     * @param string $publicKeyPem Public key in PEM format
     *
     * @return bool True if signature is valid
     */
    private function verifyEs256(string $data, string $signatureRaw, string $publicKeyPem): bool
    {
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            return false;
        }

        // Convert raw signature to DER format for OpenSSL
        $derSignature = $this->rawToDer($signatureRaw);

        return openssl_verify($data, $derSignature, $publicKey, \OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Convert DER-encoded ECDSA signature to raw format (r || s).
     *
     * ES256 uses 64-byte raw signatures (32 bytes r + 32 bytes s).
     * OpenSSL produces DER-encoded signatures that need conversion.
     */
    private function derToRaw(string $der): string
    {
        // DER format: 0x30 <length> 0x02 <r-length> <r> 0x02 <s-length> <s>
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

    /**
     * Convert raw signature (r || s) to DER format.
     *
     * OpenSSL expects DER-encoded signatures for verification.
     */
    private function rawToDer(string $raw): string
    {
        if (\strlen($raw) !== 64) {
            // Handle variable-length signatures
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

    // =====================================================================
    // RFC 9421 HTTP Message Signatures
    // =====================================================================

    /**
     * Create Content-Digest header value for an HTTP body (RFC 9530).
     *
     * The digest is computed over the raw body bytes — no JSON
     * canonicalization is needed.
     *
     * @param string $body Raw HTTP body bytes
     *
     * @return string Content-Digest header value, e.g. sha-256=:BASE64:
     */
    public function createContentDigest(string $body): string
    {
        $digest = hash('sha256', $body, true);

        return 'sha-256=:' . base64_encode($digest) . ':';
    }

    /**
     * Create RFC 9421 signature headers for an HTTP response.
     *
     * Signed components: @status, content-digest, content-type.
     *
     * @param int    $statusCode    HTTP status code (200, 201, etc.)
     * @param string $contentType   Content-Type header value
     * @param string $body          Raw response body bytes
     * @param string $privateKeyPem Private key in PEM format
     * @param string $keyId         Key ID (kid) for Signature-Input
     *
     * @return array{Signature-Input: string, Signature: string, Content-Digest: string}
     */
    public function createResponseSignature(
        int $statusCode,
        string $contentType,
        string $body,
        string $privateKeyPem,
        string $keyId,
    ): array {
        $contentDigest = $this->createContentDigest($body);
        $created = time();

        // Build component list for responses
        $components = ['"@status"', '"content-digest"', '"content-type"'];
        $componentList = '(' . implode(' ', $components) . ')';

        // Build Signature-Input value
        $signatureInputValue = $componentList
            . ';created=' . $created
            . ';keyid="' . $keyId . '"';

        // Build the signature base string (RFC 9421 Section 2.5)
        $signatureBase = '"@status": ' . $statusCode . "\n"
            . '"content-digest": ' . $contentDigest . "\n"
            . '"content-type": ' . $contentType . "\n"
            . '"@signature-params": ' . $signatureInputValue;

        // Sign the base string
        $signatureRaw = $this->signEs256($signatureBase, $privateKeyPem);
        $signatureB64 = base64_encode($signatureRaw);

        return [
            'Signature-Input' => 'sig1=' . $signatureInputValue,
            'Signature' => 'sig1=:' . $signatureB64 . ':',
            'Content-Digest' => $contentDigest,
        ];
    }

    /**
     * Create RFC 9421 signature headers for an HTTP request.
     *
     * Signed components vary depending on the request (body present,
     * idempotency key present, UCP-Agent present, etc.).
     *
     * @param string      $method       HTTP method (POST, GET, etc.)
     * @param string      $authority    Host / authority
     * @param string      $path         Request path
     * @param array       $headers      Associative array of headers (lowercase keys)
     * @param string      $body         Raw request body (empty string if none)
     * @param string      $privateKeyPem Private key in PEM format
     * @param string      $keyId        Key ID for Signature-Input
     *
     * @return array{Signature-Input: string, Signature: string, Content-Digest?: string}
     */
    public function createRequestSignature9421(
        string $method,
        string $authority,
        string $path,
        array $headers,
        string $body,
        string $privateKeyPem,
        string $keyId,
    ): array {
        $components = ['"@method"', '"@authority"', '"@path"'];
        $baseLines = [
            '"@method": ' . strtoupper($method),
            '"@authority": ' . $authority,
            '"@path": ' . $path,
        ];

        // Conditionally add query if present
        $query = $headers['@query'] ?? null;
        if ($query !== null) {
            $components[] = '"@query"';
            $baseLines[] = '"@query": ?' . ltrim($query, '?');
        }

        // Add UCP-Agent if present
        $ucpAgent = $headers['ucp-agent'] ?? null;
        if ($ucpAgent !== null) {
            $components[] = '"ucp-agent"';
            $baseLines[] = '"ucp-agent": ' . $ucpAgent;
        }

        // Add idempotency-key for state-changing methods
        $idempotencyKey = $headers['idempotency-key'] ?? null;
        if ($idempotencyKey !== null) {
            $components[] = '"idempotency-key"';
            $baseLines[] = '"idempotency-key": ' . $idempotencyKey;
        }

        $resultHeaders = [];

        // Add body-related components if body is present
        if ($body !== '') {
            $contentDigest = $this->createContentDigest($body);
            $resultHeaders['Content-Digest'] = $contentDigest;

            $contentType = $headers['content-type'] ?? 'application/json';

            $components[] = '"content-digest"';
            $baseLines[] = '"content-digest": ' . $contentDigest;

            $components[] = '"content-type"';
            $baseLines[] = '"content-type": ' . $contentType;
        }

        $created = time();
        $componentList = '(' . implode(' ', $components) . ')';
        $signatureInputValue = $componentList
            . ';created=' . $created
            . ';keyid="' . $keyId . '"';

        $baseLines[] = '"@signature-params": ' . $signatureInputValue;
        $signatureBase = implode("\n", $baseLines);

        $signatureRaw = $this->signEs256($signatureBase, $privateKeyPem);
        $signatureB64 = base64_encode($signatureRaw);

        $resultHeaders['Signature-Input'] = 'sig1=' . $signatureInputValue;
        $resultHeaders['Signature'] = 'sig1=:' . $signatureB64 . ':';

        return $resultHeaders;
    }

    /**
     * Verify an incoming RFC 9421 HTTP Message Signature on a request.
     *
     * @param string $method         HTTP method
     * @param string $authority       Host / authority
     * @param string $path            Request path
     * @param array  $headers         Request headers (lowercase keys => values)
     * @param string $signatureInput  Signature-Input header value
     * @param string $signature       Signature header value
     * @param array  $publicKeys      Array of JWK public keys from signer profile
     *
     * @return bool True if signature is valid
     */
    public function verifyRequestSignature9421(
        string $method,
        string $authority,
        string $path,
        array $headers,
        string $signatureInput,
        string $signature,
        array $publicKeys,
    ): bool {
        try {
            // Parse Signature-Input to extract components and parameters
            // Format: sig1=("@method" "@authority" "@path" ...);keyid="...";created=...
            $parsed = $this->parseSignatureInput($signatureInput);
            if ($parsed === null) {
                return false;
            }

            $components = $parsed['components'];
            $params = $parsed['params'];
            $sigInputValue = $parsed['raw_value'];

            // Extract keyid
            $keyId = $params['keyid'] ?? null;

            // Find matching public key
            $publicKey = null;
            foreach ($publicKeys as $key) {
                if ($keyId === null || ($key['kid'] ?? '') === $keyId) {
                    $publicKey = $key;
                    break;
                }
            }

            if ($publicKey === null) {
                return false;
            }

            // Convert JWK to PEM
            $publicKeyPem = $this->keyManagementService->jwkToPem($publicKey);
            if ($publicKeyPem === null) {
                return false;
            }

            // Verify Content-Digest if it's in the signed components
            if (\in_array('content-digest', $components, true)) {
                $body = $headers['_body'] ?? '';
                $expectedDigest = $this->createContentDigest($body);
                $actualDigest = $headers['content-digest'] ?? '';
                if ($actualDigest !== $expectedDigest) {
                    return false;
                }
            }

            // Reconstruct the signature base string
            $baseLines = [];
            foreach ($components as $component) {
                $value = $this->resolveComponentValue($component, $method, $authority, $path, $headers);
                if ($value === null) {
                    return false;
                }
                $baseLines[] = '"' . $component . '": ' . $value;
            }
            $baseLines[] = '"@signature-params": ' . $sigInputValue;
            $signatureBase = implode("\n", $baseLines);

            // Parse the signature value
            // Format: sig1=:BASE64VALUE:
            $signatureRaw = $this->parseSignatureValue($signature);
            if ($signatureRaw === null) {
                return false;
            }

            // Verify
            return $this->verifyEs256($signatureBase, $signatureRaw, $publicKeyPem);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Parse a Signature-Input header value.
     *
     * @param string $signatureInput e.g. sig1=("@method" "@authority" "@path");keyid="merchant-2026";created=123
     *
     * @return array{components: list<string>, params: array<string, string>, raw_value: string}|null
     */
    private function parseSignatureInput(string $signatureInput): ?array
    {
        // Remove the label prefix (e.g., "sig1=")
        $labelEnd = strpos($signatureInput, '=');
        if ($labelEnd === false) {
            return null;
        }
        $value = substr($signatureInput, $labelEnd + 1);

        // Extract the component list from parentheses
        if (!str_starts_with($value, '(')) {
            return null;
        }

        $closeParenPos = strpos($value, ')');
        if ($closeParenPos === false) {
            return null;
        }

        $componentStr = substr($value, 1, $closeParenPos - 1);
        $components = [];

        // Parse quoted component identifiers
        if (preg_match_all('/"([^"]+)"/', $componentStr, $matches)) {
            $components = $matches[1];
        }

        // Parse parameters after the parenthesized list
        $paramStr = substr($value, $closeParenPos + 1);
        $params = [];
        // Match ;key="value" or ;key=value
        if (preg_match_all('/;(\w+)=(?:"([^"]+)"|(\d+))/', $paramStr, $paramMatches, \PREG_SET_ORDER)) {
            foreach ($paramMatches as $match) {
                $params[$match[1]] = $match[2] !== '' ? $match[2] : $match[3];
            }
        }

        return [
            'components' => $components,
            'params' => $params,
            'raw_value' => $value,
        ];
    }

    /**
     * Resolve the value of a component for the signature base string.
     *
     * @param string $component  Component identifier (e.g., "@method", "content-type")
     * @param string $method     HTTP method
     * @param string $authority  Host / authority
     * @param string $path       Request path
     * @param array  $headers    Request headers (lowercase keys)
     *
     * @return string|null Resolved value or null if not available
     */
    private function resolveComponentValue(
        string $component,
        string $method,
        string $authority,
        string $path,
        array $headers,
    ): ?string {
        return match ($component) {
            '@method' => strtoupper($method),
            '@authority' => $authority,
            '@path' => $path,
            '@query' => '?' . ltrim($headers['@query'] ?? '', '?'),
            '@status' => $headers['@status'] ?? null,
            default => $headers[$component] ?? null,
        };
    }

    /**
     * Parse the Signature header value and return the raw signature bytes.
     *
     * @param string $signatureHeader e.g. sig1=:BASE64VALUE:
     *
     * @return string|null Raw signature bytes or null on failure
     */
    private function parseSignatureValue(string $signatureHeader): ?string
    {
        // Format: sig1=:BASE64VALUE:
        if (preg_match('/^sig1=:([A-Za-z0-9+\/=]+):$/', $signatureHeader, $matches)) {
            $decoded = base64_decode($matches[1], true);

            return $decoded !== false ? $decoded : null;
        }

        return null;
    }

    /**
     * Canonicalize JSON for consistent signing.
     *
     * Simple implementation that sorts keys recursively.
     * For full JCS (RFC 8785) compliance, a proper library should be used.
     */
    private function canonicalizeJson(array $data): string
    {
        $sorted = $this->sortArrayRecursive($data);

        return json_encode($sorted, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sort array keys recursively.
     */
    private function sortArrayRecursive(array $array): array
    {
        foreach ($array as $key => $value) {
            if (\is_array($value)) {
                $array[$key] = $this->sortArrayRecursive($value);
            }
        }
        ksort($array);

        return $array;
    }
}
