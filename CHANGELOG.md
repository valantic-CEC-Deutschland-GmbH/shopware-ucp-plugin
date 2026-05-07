# Changelog

All notable changes to this project will be documented in this file.

## [2.0.0] - 2025-05-07

### Added
- Catalog Search capability (`POST /ucp/catalog/search`) with full-text query, filters, and cursor pagination
- Catalog Lookup capability (`POST /ucp/catalog/lookup` batch, `POST /ucp/catalog/product` single) with variant/option selection and relaxation
- Cart capability (`POST/GET/PUT /ucp/carts`, `POST /ucp/carts/{id}/cancel`) with full CRUD and line item management
- Order Read capability (`GET /ucp/orders/{id}`) with fulfillment events and status tracking
- Discount extension for promotion/coupon codes in cart and checkout flows
- Buyer Consent extension for GDPR consent collection in checkout
- AP2 Mandate extension for cryptographic purchase mandates with JCS canonicalization
- Identity Linking via OAuth 2.0 with PKCE (`/ucp/oauth/authorize`, `/ucp/oauth/token`)
- OAuth authorization server metadata at `/.well-known/oauth-authorization-server`
- RFC 9421 HTTP Message Signatures for response signing and request verification
- `ProductMapper` for Shopware product entities to UCP product schema
- `CartMapper` for Shopware cart to UCP cart schema
- `OrderMapper` for Shopware order entities to UCP order schema
- `ResponseSigningService` for ES256 response signing on all controller responses
- `CatalogSearchService` with Shopware product search integration
- `CatalogLookupService` with batch lookup and variant resolution
- `CartManagementService` with cart-to-checkout conversion
- `OrderReadService` for order retrieval with fulfillment event history
- `DiscountService` for promotion code application and validation
- `BuyerConsentService` for GDPR consent validation
- `Ap2MandateService` for JCS-canonicalized mandate signing and verification
- `IdentityLinkingService` for OAuth 2.0 + PKCE authorization flow
- `UcpAuthorizationCode` entity and repository for OAuth authorization codes
- `UcpCart` entity and repository for cart persistence
- Database migrations for cart table and OAuth authorization code table
- 130+ new unit tests (230 total, 869 assertions)
- RFC 9421 signature compliance tests
- Security protocol compliance tests

### Changed
- Discovery endpoint now advertises all 10 UCP capabilities with signing keys and OAuth metadata
- `CheckoutController` now supports discount codes, buyer consent, and AP2 mandates in checkout flow
- `CapabilityNegotiationService` updated for all capability identifiers
- `UcpCompatibilityService` builds profiles with full capability set
- Checkout sessions can now be created from an existing cart via cart-to-checkout conversion

## [1.0.0] - 2026-01-11

### Added
- Initial release of UCP Integration for Shopware 6
- Discovery endpoint at `/.well-known/ucp`
- Complete Checkout API implementation
- Capability negotiation service
- Schema validation service
- Payment handler service
- Signature verification service
- Key management service
- Database migration for checkout sessions
- Unit tests for services
- Integration tests for API endpoints

### Security
- EC P-256 signing keys for webhook verification
- Request signature verification
- Schema-based request validation
