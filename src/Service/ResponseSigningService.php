<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Service for signing HTTP responses with RFC 9421 HTTP Message Signatures.
 *
 * Provides a convenience method for controllers to create signed JSON responses
 * with Content-Digest, Signature-Input, and Signature headers.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9421
 */
class ResponseSigningService
{
    public function __construct(
        private readonly SignatureVerificationService $signatureService,
        private readonly KeyManagementService $keyManagementService,
    ) {
    }

    /**
     * Create a signed JSON response with RFC 9421 headers.
     *
     * Computes Content-Digest over the JSON-encoded body, signs the response
     * using @status + content-digest + content-type, and returns a JsonResponse
     * with the three signature headers attached.
     *
     * @param array|object $data       Response data to JSON-encode
     * @param int          $status     HTTP status code
     * @param string       $salesChannelId Sales channel for key lookup
     * @param array        $extraHeaders  Additional headers to include
     *
     * @return JsonResponse Signed response with RFC 9421 headers
     */
    public function createSignedJsonResponse(
        array|object $data,
        int $status,
        string $salesChannelId,
        array $extraHeaders = [],
    ): JsonResponse {
        $privateKeyPem = $this->keyManagementService->getPrivateKey($salesChannelId);

        // If no private key is configured, return an unsigned response
        if ($privateKeyPem === null) {
            return new JsonResponse($data, $status, $extraHeaders);
        }

        $keyId = $this->keyManagementService->getKeyId($salesChannelId);

        $body = json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return new JsonResponse($data, $status, $extraHeaders);
        }

        $signatureHeaders = $this->signatureService->createResponseSignature(
            $status,
            'application/json',
            $body,
            $privateKeyPem,
            $keyId,
        );

        $allHeaders = array_merge($extraHeaders, $signatureHeaders);

        // Build the response from the pre-encoded body so the Content-Digest matches
        $response = new JsonResponse(null, $status, $allHeaders);
        $response->setContent($body);
        $response->headers->set('Content-Type', 'application/json');

        return $response;
    }
}
