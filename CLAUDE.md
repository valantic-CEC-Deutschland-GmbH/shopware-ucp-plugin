# CLAUDE.md — Shopware UCP Plugin

This is the development guide for AI assistants working on the Shopware UCP plugin.

## What This Is

A Shopware 6 plugin implementing all 10 capabilities of the [Universal Commerce Protocol (UCP)](https://ucp.dev/specification/overview). It exposes REST endpoints that let AI shopping agents interact with a Shopware store: search products, manage carts, process checkouts, and read orders.

## Project Structure

```
src/
  Controller/          6 controllers (one per endpoint group)
  Service/             25 services (business logic, auth, signing, mappers)
  Mapper/              4 mappers (Shopware entity → UCP schema)
  Entity/              3 DBAL value objects (checkout session, cart, auth code)
  Repository/          3 repositories (DBAL-based, no DAL)
  Resources/
    config/
      config.xml       Plugin configuration fields
      routes.xml       Symfony route imports
      services.xml     DI container service definitions
    schemas/
      checkout.json    JSON Schema for checkout validation
  Migration/           3 database migrations
  SwagUcp.php          Plugin bootstrap class
  Ucp.php              Constants (capability IDs, version)

tests/
  Unit/                Unit tests with mocks (no Shopware kernel)
    Mapper/            CartMapper, OrderMapper, ProductMapper tests
    Service/           All service tests
  Integration/         Tests requiring Shopware kernel
    Controller/        Checkout and Discovery controller tests
```

## Key Architectural Patterns

### Request Flow

```
HTTP Request
  → Controller (auth check via AgentAuthorizationService)
  → Service (business logic using Shopware APIs: CartService, ProductRepository, etc.)
  → Mapper (translate Shopware entities to UCP schema)
  → Controller (wrap in UCP envelope, sign response via ResponseSigningService)
  → JSON Response with Signature header
```

### Controllers

Controllers handle HTTP concerns only: parse request, authorize agent, delegate to service, sign and return response. They do NOT contain business logic.

Each controller method follows this pattern:
1. `$this->agentAuthorizationService->authorizeRequest(...)` — check agent whitelist + signature
2. Parse and validate JSON body
3. Call the appropriate service method
4. Build UCP envelope (`ucp.version`, `ucp.capabilities`)
5. Return via `$this->signedResponse(...)` for RFC 9421 signing

### Services

Services contain all business logic and interact with Shopware's internal APIs:
- `CartService` for cart operations
- `ProductRepository` (SalesChannel) for product queries
- `OrderRepository` for order reads
- `SystemConfigService` for plugin configuration

Services never access `Request` or return `Response` objects — they work with arrays and value objects.

### Mappers

Mappers translate between Shopware entities and UCP schema:
- `ProductMapper::mapProduct(SalesChannelProductEntity)` → UCP product array
- `CartMapper::mapCart(Cart, UcpCart)` → UCP cart array
- `OrderMapper::mapOrder(OrderEntity)` → UCP order array
- `CheckoutMapper` handles checkout session mapping

### Repositories

DBAL repositories (not Shopware DAL) for UCP-specific tables:
- `UcpCheckoutSessionRepository` — checkout session persistence
- `UcpCartRepository` — cart metadata persistence
- `UcpAuthorizationCodeRepository` — OAuth authorization codes

They use `Doctrine\DBAL\Connection` directly with raw SQL for simplicity and performance.

### Entity Value Objects

Simple PHP classes with typed properties and constructor initialization. NOT Shopware DAL entities — these are plain objects hydrated from DBAL query results.

## UCP Capability IDs

Defined as constants in `src/Ucp.php`:

```php
CAPABILITY_CHECKOUT          = 'dev.ucp.shopping.checkout'
CAPABILITY_FULFILLMENT       = 'dev.ucp.shopping.fulfillment'
CAPABILITY_CATALOG_SEARCH    = 'dev.ucp.shopping.catalog.search'
CAPABILITY_CATALOG_LOOKUP    = 'dev.ucp.shopping.catalog.lookup'
CAPABILITY_CART              = 'dev.ucp.shopping.cart'
CAPABILITY_ORDER             = 'dev.ucp.shopping.order'
CAPABILITY_DISCOUNT          = 'dev.ucp.shopping.discount'
CAPABILITY_BUYER_CONSENT     = 'dev.ucp.shopping.buyer_consent'
CAPABILITY_AP2_MANDATE       = 'dev.ucp.shopping.ap2_mandate'
CAPABILITY_IDENTITY_LINKING  = 'dev.ucp.common.identity_linking'
```

## How to Add a New UCP Capability

1. **Add capability constant** to `src/Ucp.php`
2. **Create service** in `src/Service/` implementing the business logic
3. **Create mapper** in `src/Mapper/` if new entity translation is needed
4. **Create controller** (or add methods to existing one) in `src/Controller/`
   - Add `#[Route(...)]` attributes with `auth_required => false`, `XmlHttpRequest => true`
   - Use `StorefrontRouteScope` for storefront-accessible routes
5. **Register service** in `src/Resources/config/services.xml` with proper DI
6. **Add route import** in `src/Resources/config/routes.xml` if new controller
7. **Update DiscoveryService** to advertise the new capability in the discovery profile
8. **Update CapabilityNegotiationService** to recognize the new capability ID
9. **Add database migration** in `src/Migration/` if new persistence is needed
10. **Write unit tests** in `tests/Unit/Service/` with full mock coverage
11. **Update CHANGELOG.md** with the new capability

## Testing Patterns

### Unit Tests

Unit tests mock all Shopware dependencies. Example pattern:

```php
class MyServiceTest extends TestCase
{
    private MyService $service;
    private MockObject $someRepository;

    protected function setUp(): void
    {
        $this->someRepository = $this->createMock(SomeRepository::class);
        $this->service = new MyService($this->someRepository);
    }

    public function testSomething(): void
    {
        $this->someRepository->method('find')
            ->willReturn($expectedData);

        $result = $this->service->doSomething('input');

        $this->assertSame('expected', $result['key']);
    }
}
```

### Running Tests

```bash
# All unit tests
vendor/bin/phpunit tests/Unit --testdox

# Specific test file
vendor/bin/phpunit tests/Unit/Service/CatalogSearchServiceTest.php --testdox

# Integration tests (requires Shopware kernel)
vendor/bin/phpunit tests/Integration --testdox
```

## Shopware 6 Specifics

- **SalesChannelContext**: passed to all storefront controller methods, provides sales channel ID, currency, customer, etc.
- **CartService**: Shopware's cart management — use `getCart()`, `add()`, `remove()`, `order()`
- **Route attributes**: use `#[Route(...)]` PHP 8 attributes, NOT annotation comments
- **StorefrontRouteScope**: required for routes accessible without admin API token
- **SystemConfigService**: read plugin config with `get('SwagUcp.config.keyName', $salesChannelId)`
- **Plugin config keys** are prefixed with `SwagUcp.config.` (e.g., `SwagUcp.config.ucpVersion`)

## UCP Specification Reference

The official UCP specification is at https://ucp.dev/specification/overview

Local copy of the spec (for offline reference):
`/home/patrickjaja/development/agentic-commerce/ucp/docs/specification/`

## Important Files

| File | Role |
|------|------|
| `src/Ucp.php` | All capability ID constants and version |
| `src/Service/DiscoveryService.php` | Builds the `/.well-known/ucp` profile |
| `src/Service/ResponseSigningService.php` | RFC 9421 response signing |
| `src/Service/KeyManagementService.php` | ES256 key generation and retrieval |
| `src/Resources/config/services.xml` | All DI service definitions |
| `src/Resources/config/config.xml` | Plugin configuration fields |
| `composer.json` | Dependencies: Shopware 6.5-6.7, PHP 8.1+ |
