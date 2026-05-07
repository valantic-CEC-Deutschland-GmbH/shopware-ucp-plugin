# Shopware UCP Plugin

A spec-complete [Universal Commerce Protocol (UCP)](https://ucp.dev/specification/overview) integration for Shopware 6, implementing all 10 UCP capabilities. This plugin enables AI shopping agents to discover products, manage carts, process checkouts, and read orders through a standardized REST API.

## Capabilities

This plugin implements the full UCP specification:

| # | Capability ID | Description |
|---|---|---|
| 1 | `dev.ucp.shopping.checkout` | Create, update, complete, and cancel checkout sessions |
| 2 | `dev.ucp.shopping.fulfillment` | Fulfillment tracking via webhooks on order status changes |
| 3 | `dev.ucp.shopping.catalog.search` | Full-text product search with filters and cursor pagination |
| 4 | `dev.ucp.shopping.catalog.lookup` | Batch product lookup and single product detail with variant selection |
| 5 | `dev.ucp.shopping.cart` | Full cart CRUD with line item management and checkout conversion |
| 6 | `dev.ucp.shopping.order` | Order read with fulfillment events and status tracking |
| 7 | `dev.ucp.shopping.discount` | Promotion/coupon code support (extends cart and checkout) |
| 8 | `dev.ucp.shopping.buyer_consent` | GDPR consent collection (extends checkout) |
| 9 | `dev.ucp.shopping.ap2_mandate` | Cryptographic purchase mandates with JCS canonicalization |
| 10 | `dev.ucp.common.identity_linking` | OAuth 2.0 with PKCE for buyer authentication |

## Specification Reference

Each capability maps to the official UCP specification:

| Capability | Spec | REST Binding | Status |
|---|---|---|---|
| Checkout | [checkout](https://ucp.dev/specification/checkout) | [checkout-rest](https://ucp.dev/specification/checkout-rest) | Complete |
| Fulfillment | [fulfillment](https://ucp.dev/specification/fulfillment) | -- (webhook-based) | Complete |
| Catalog Search | [catalog/search](https://ucp.dev/specification/catalog/search) | [catalog/rest](https://ucp.dev/specification/catalog/rest) | Complete |
| Catalog Lookup | [catalog/lookup](https://ucp.dev/specification/catalog/lookup) | [catalog/rest](https://ucp.dev/specification/catalog/rest) | Complete |
| Cart | [cart](https://ucp.dev/specification/cart) | [cart-rest](https://ucp.dev/specification/cart-rest) | Complete |
| Order | [order](https://ucp.dev/specification/order) | [order-rest](https://ucp.dev/specification/order-rest) | Complete |
| Discount | [discount](https://ucp.dev/specification/discount) | -- (extends cart/checkout) | Complete |
| Buyer Consent | [buyer-consent](https://ucp.dev/specification/buyer-consent) | -- (extends checkout) | Complete |
| AP2 Mandates | [ap2-mandates](https://ucp.dev/specification/ap2-mandates) | -- (extends checkout) | Complete |
| Identity Linking | [identity-linking](https://ucp.dev/specification/identity-linking) | -- (OAuth 2.0 flow) | Complete |
| HTTP Signatures | [signatures](https://ucp.dev/specification/signatures) | -- (RFC 9421) | Complete |

See also: [Payment Handler Guide](https://ucp.dev/specification/payment-handler-guide)

## REST API Reference

### Discovery

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/.well-known/ucp` | UCP discovery profile (capabilities, signing keys, OAuth metadata) |
| `GET` | `/.well-known/oauth-authorization-server` | OAuth 2.0 authorization server metadata |

### Catalog ([spec](https://ucp.dev/specification/catalog/rest))

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/ucp/catalog/search` | Search products by query, filters, cursor pagination |
| `POST` | `/ucp/catalog/lookup` | Batch lookup by product IDs (max 50) |
| `POST` | `/ucp/catalog/product` | Single product detail with variant/option selection |

### Cart ([spec](https://ucp.dev/specification/cart-rest))

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/ucp/carts` | Create a new cart with line items |
| `GET` | `/ucp/carts/{id}` | Retrieve cart by ID |
| `PUT` | `/ucp/carts/{id}` | Update cart (add/remove/update items, apply discounts) |
| `POST` | `/ucp/carts/{id}/cancel` | Cancel/delete a cart |

### Checkout ([spec](https://ucp.dev/specification/checkout-rest))

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/ucp/checkout-sessions` | Create checkout session (from line items or cart) |
| `GET` | `/ucp/checkout-sessions/{id}` | Retrieve checkout session |
| `PUT` | `/ucp/checkout-sessions/{id}` | Update checkout (shipping, payment, consent, discounts) |
| `POST` | `/ucp/checkout-sessions/{id}/complete` | Complete checkout and place order |
| `POST` | `/ucp/checkout-sessions/{id}/cancel` | Cancel checkout session |

### Order ([spec](https://ucp.dev/specification/order-rest))

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/ucp/orders/{id}` | Retrieve order with fulfillment events |

### Identity Linking ([spec](https://ucp.dev/specification/identity-linking))

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/ucp/oauth/authorize` | OAuth 2.0 authorization endpoint (PKCE) |
| `POST` | `/ucp/oauth/token` | OAuth 2.0 token exchange |

## Installation

### Requirements

- Shopware 6.5, 6.6, or 6.7
- PHP 8.1 or higher
- OpenSSL extension (for ES256 key generation)

### Via Composer

From your Shopware project root:

```bash
composer config repositories.swagucp vcs https://github.com/valantic-CEC-Deutschland-GmbH/shopware-ucp-plugin.git
composer require shopware/ucp-integration:dev-main
```

Install and activate:

```bash
bin/console plugin:refresh
bin/console plugin:install --activate SwagUcp
bin/console cache:clear
```

### Development Setup (ddev)

```bash
# Symlink the plugin into your Shopware custom/plugins directory
ln -s /path/to/swag-ucp /path/to/shopware/custom/plugins/SwagUcp

# Inside the ddev container
ddev ssh
bin/console plugin:refresh
bin/console plugin:install --activate SwagUcp
bin/console cache:clear
```

## Configuration

Configure in Shopware Admin under **Extensions > My extensions > UCP Integration > Configure**.

### Protocol Settings

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| UCP Protocol Version | Text | `2026-01-11` | Protocol version advertised in discovery and responses |

### Security Settings

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| Enable Agent Whitelist | Boolean | `false` | Restrict UCP endpoints to whitelisted agent domains |
| Whitelisted Agent Domains | Textarea | (empty) | One domain per line, supports wildcards (`*.openai.com`) |
| Require Agent Signature | Boolean | `false` | Require cryptographic `Request-Signature` header on all requests |

### Signing Keys

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| Signing Key ID | Text | (auto) | Key identifier published in JWK `kid` field |
| Signing Public Key (PEM) | Textarea | (auto) | EC P-256 public key for signature verification |
| Signing Private Key (PEM) | Password | (auto) | EC P-256 private key for signing responses and webhooks |

Keys are auto-generated on first access to `/.well-known/ucp`. For manual generation:

```bash
openssl ecparam -genkey -name prime256v1 -noout -out private.pem
openssl ec -in private.pem -pubout -out public.pem
```

### Advanced Settings

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| Checkout Session TTL | Integer | `30` | Session validity in minutes |
| Enable Webhooks | Boolean | `true` | Send signed webhooks on order status changes |

## Architecture

```
Controller/              # HTTP layer — route handling, auth, response signing
  ├── DiscoveryController    → /.well-known/ucp
  ├── CatalogController      → /ucp/catalog/*
  ├── CartController         → /ucp/carts/*
  ├── CheckoutController     → /ucp/checkout-sessions/*
  ├── OrderController        → /ucp/orders/*
  └── IdentityController     → /ucp/oauth/*

Service/                 # Business logic
  ├── CatalogSearchService       Shopware product search → UCP search results
  ├── CatalogLookupService       Product lookup with variant resolution
  ├── CartManagementService      Cart CRUD via Shopware CartService
  ├── CheckoutService            Checkout lifecycle, cart conversion
  ├── OrderReadService           Order retrieval with fulfillment events
  ├── DiscountService            Promotion code application
  ├── BuyerConsentService        GDPR consent validation
  ├── Ap2MandateService          JCS-canonicalized purchase mandates
  ├── IdentityLinkingService     OAuth 2.0 + PKCE flow
  ├── DiscoveryService           Discovery profile assembly
  ├── KeyManagementService       ES256 key generation and storage
  ├── ResponseSigningService     RFC 9421 response signing
  ├── SignatureVerificationService  Request signature verification
  └── AgentAuthorizationService  Domain whitelist + signature checks

Mapper/                  # Shopware entity → UCP schema translation
  ├── ProductMapper          SalesChannelProductEntity → UCP product
  ├── CartMapper             Shopware Cart → UCP cart
  ├── OrderMapper            OrderEntity → UCP order
  └── CheckoutMapper        Checkout session → UCP checkout

Entity/                  # DBAL value objects
  ├── UcpCheckoutSession
  ├── UcpCart
  └── UcpAuthorizationCode

Repository/              # Database access (DBAL, no DAL)
  ├── UcpCheckoutSessionRepository
  ├── UcpCartRepository
  └── UcpAuthorizationCodeRepository
```

The flow for any request is: **Controller** (auth + parse) -> **Service** (business logic via Shopware APIs) -> **Mapper** (entity translation) -> **Controller** (response signing + JSON response).

## Security

### ES256 Response Signing

All JSON responses include an RFC 9421 `Signature` header signed with the shop's ES256 private key. Agents verify responses using the public key published at `/.well-known/ucp`.

### Request Signature Verification

When enabled, agents must sign requests using Detached JWS (`Request-Signature` header). The plugin fetches the agent's public keys from their `/.well-known/ucp` profile and verifies the signature.

### Agent Whitelist

Agents identify themselves via the `UCP-Agent` header. When the whitelist is enabled, only agents from configured domains (or known AI platforms by default) are allowed.

### OAuth 2.0 with PKCE

Identity linking uses the Authorization Code flow with PKCE (`S256` challenge method) for buyer authentication without exposing credentials to agents.

## Testing

### Unit Tests

```bash
vendor/bin/phpunit tests/Unit --testdox
```

230 tests, 869 assertions covering all services, mappers, and security protocols.

### Integration Tests

```bash
vendor/bin/phpunit tests/Integration --testdox
```

Requires a running Shopware instance with test database.

### Live Flow Test

```bash
./tests/run_live_flow_test.sh
```

End-to-end test exercising discovery, catalog search, cart creation, checkout, and order read against a running shop.

## License

[Apache License 2.0](LICENSE)

## Links

- [UCP Specification](https://ucp.dev/specification/overview)
- [UCP Website](https://ucp.dev/)
