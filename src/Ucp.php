<?php

declare(strict_types=1);

namespace SwagUcp;

/**
 * Central constants for UCP (Universal Commerce Protocol) integration.
 *
 * @see https://ucp.dev/specification/overview/
 */
final class Ucp
{
    /**
     * Default UCP version. Can be overridden via plugin config (SwagUcp.config.ucpVersion).
     * Use DiscoveryService::getUcpVersion() to get the configured version.
     */
    public const VERSION = '2026-01-23';

    /** Version that uses array-shaped capabilities and payment.handlers in discovery. */
    public const VERSION_2026_01_11 = '2026-01-11';

    // Plugin config keys
    public const CONFIG_VERSION = 'SwagUcp.config.ucpVersion';

    public const BASE_URL = 'https://ucp.dev';

    // Specification URLs
    public const SPEC_OVERVIEW = self::BASE_URL . '/specification/overview';
    public const SPEC_CHECKOUT = self::BASE_URL . '/specification/checkout';
    public const SPEC_FULFILLMENT = self::BASE_URL . '/specification/fulfillment';
    public const SPEC_PAYMENT_HANDLER_GUIDE = self::BASE_URL . '/specification/payment-handler-guide';
    public const SPEC_ORDER = self::BASE_URL . '/specification/order';
    public const SPEC_CATALOG_SEARCH = self::BASE_URL . '/specification/catalog/search';
    public const SPEC_CATALOG_LOOKUP = self::BASE_URL . '/specification/catalog/lookup';
    public const SPEC_CART = self::BASE_URL . '/specification/cart';
    public const SPEC_IDENTITY_LINKING = self::BASE_URL . '/specification/identity-linking';

    // Schema URLs
    public const SCHEMA_CHECKOUT = self::BASE_URL . '/schemas/shopping/checkout.json';
    public const SCHEMA_FULFILLMENT = self::BASE_URL . '/schemas/shopping/fulfillment.json';
    public const SCHEMA_DELEGATE_PAYMENT = self::BASE_URL . '/schemas/payments/delegate-payment.json';
    public const SCHEMA_CARD_PAYMENT_INSTRUMENT = self::BASE_URL . '/schemas/shopping/types/card_payment_instrument.json';
    public const SCHEMA_ORDER = self::BASE_URL . '/schemas/shopping/order.json';
    public const SCHEMA_CATALOG_SEARCH = self::BASE_URL . '/schemas/shopping/catalog_search.json';
    public const SCHEMA_CATALOG_LOOKUP = self::BASE_URL . '/schemas/shopping/catalog_lookup.json';
    public const SCHEMA_CART = self::BASE_URL . '/schemas/shopping/cart.json';
    public const SCHEMA_IDENTITY_LINKING = self::BASE_URL . '/schemas/common/identity_linking.json';

    // Service Schema URLs
    public const SERVICE_SHOPPING_REST_SCHEMA = self::BASE_URL . '/services/shopping/rest.openapi.json';
    public const SERVICE_SHOPPING_MCP_SCHEMA = self::BASE_URL . '/services/shopping/mcp.openrpc.json';

    // Extension Specification URLs
    public const SPEC_DISCOUNT = self::BASE_URL . '/specification/discount';
    public const SPEC_BUYER_CONSENT = self::BASE_URL . '/specification/buyer-consent';
    public const SPEC_AP2_MANDATE = self::BASE_URL . '/specification/ap2-mandates';

    // Extension Schema URLs
    public const SCHEMA_DISCOUNT = self::BASE_URL . '/schemas/shopping/discount.json';
    public const SCHEMA_BUYER_CONSENT = self::BASE_URL . '/schemas/shopping/buyer_consent.json';
    public const SCHEMA_AP2_MANDATE = self::BASE_URL . '/schemas/shopping/ap2_mandate.json';

    // Capability Names
    public const CAPABILITY_SHOPPING = 'dev.ucp.shopping';
    public const CAPABILITY_CHECKOUT = 'dev.ucp.shopping.checkout';
    public const CAPABILITY_FULFILLMENT = 'dev.ucp.shopping.fulfillment';
    public const CAPABILITY_CATALOG_SEARCH = 'dev.ucp.shopping.catalog.search';
    public const CAPABILITY_CATALOG_LOOKUP = 'dev.ucp.shopping.catalog.lookup';
    public const CAPABILITY_ORDER = 'dev.ucp.shopping.order';
    public const CAPABILITY_CART = 'dev.ucp.shopping.cart';
    public const CAPABILITY_BUSINESS_TOKENIZER = 'dev.ucp.business_tokenizer';
    public const CAPABILITY_DISCOUNT = 'dev.ucp.shopping.discount';
    public const CAPABILITY_BUYER_CONSENT = 'dev.ucp.shopping.buyer_consent';
    public const CAPABILITY_IDENTITY_LINKING = 'dev.ucp.common.identity_linking';
    public const CAPABILITY_AP2_MANDATE = 'dev.ucp.shopping.ap2_mandate';

    // Third-party Payment Handler URLs (Google Pay)
    public const GPAY_SPEC = 'https://developers.google.com/merchant/ucp/guides/gpay-payment-handler';
    public const GPAY_CONFIG_SCHEMA = 'https://pay.google.com/gp/p/ucp/' . self::VERSION . '/schemas/gpay_config.json';
    public const GPAY_CARD_INSTRUMENT_SCHEMA = 'https://pay.google.com/gp/p/ucp/' . self::VERSION . '/schemas/gpay_card_payment_instrument.json';
    public const GPAY_HANDLER_NAME = 'com.google.pay';

    /**
     * Check if a capability is present in the capabilities array.
     *
     * @param list<array<string, mixed>> $capabilities
     */
    public static function hasCapability(array $capabilities, string $capabilityName): bool
    {
        foreach ($capabilities as $cap) {
            if (($cap['name'] ?? null) === $capabilityName) {
                return true;
            }
        }

        return false;
    }
}
