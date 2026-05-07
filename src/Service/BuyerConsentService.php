<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use SwagUcp\Entity\UcpCheckoutSession;

class BuyerConsentService
{
    /**
     * Known consent categories per the UCP buyer_consent specification.
     */
    private const VALID_CONSENT_FIELDS = [
        'analytics',
        'preferences',
        'marketing',
        'sale_of_data',
    ];

    /**
     * Validate and normalize consent data from the request.
     *
     * All consent values must be booleans. Unknown fields are stripped.
     *
     * @param array<string, mixed> $consentData
     *
     * @return array<string, bool> Validated consent data
     *
     * @throws \InvalidArgumentException if any consent value is not a boolean
     */
    public function validateConsent(array $consentData): array
    {
        $validated = [];

        foreach ($consentData as $field => $value) {
            if (!in_array($field, self::VALID_CONSENT_FIELDS, true)) {
                // Ignore unknown consent fields per spec (extensible)
                continue;
            }

            if (!is_bool($value)) {
                throw new \InvalidArgumentException(
                    sprintf('Consent field "%s" must be a boolean, got %s', $field, gettype($value))
                );
            }

            $validated[$field] = $value;
        }

        return $validated;
    }

    /**
     * Store consent data into the checkout session's checkoutData.
     *
     * Merges consent into buyer.consent within the session's checkoutData array.
     *
     * @param array<string, bool> $consentData Validated consent data
     */
    public function storeConsent(UcpCheckoutSession $session, array $consentData): void
    {
        if (!isset($session->checkoutData['buyer'])) {
            $session->checkoutData['buyer'] = [];
        }

        $session->checkoutData['buyer']['consent'] = $consentData;
    }

    /**
     * Extract consent data from checkout session data, if present.
     *
     * @param array<string, mixed> $checkoutData
     *
     * @return array<string, bool>|null
     */
    public function getConsentFromSession(array $checkoutData): ?array
    {
        return $checkoutData['buyer']['consent'] ?? null;
    }

    /**
     * Check if a specific consent is granted.
     *
     * @param array<string, bool> $consentData
     */
    public function isConsentGranted(array $consentData, string $field): bool
    {
        return $consentData[$field] ?? false;
    }

    /**
     * Determine if marketing consent is granted (useful for newsletter opt-in on order completion).
     *
     * @param array<string, mixed> $checkoutData
     */
    public function hasMarketingConsent(array $checkoutData): bool
    {
        $consent = $this->getConsentFromSession($checkoutData);
        if ($consent === null) {
            return false;
        }

        return $this->isConsentGranted($consent, 'marketing');
    }
}
