<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SwagUcp\Service\DiscoveryService;
use SwagUcp\Service\KeyManagementService;
use SwagUcp\Ucp;

class DiscoveryServiceTest extends TestCase
{
    private DiscoveryService $service;
    private SystemConfigService $systemConfigService;
    private KeyManagementService $keyManagementService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->keyManagementService = $this->createMock(KeyManagementService::class);

        $this->service = new DiscoveryService(
            $this->systemConfigService,
            $this->keyManagementService
        );
    }

    public function testGetUcpVersion(): void
    {
        $this->systemConfigService
            ->expects($this->once())
            ->method('getString')
            ->with('SwagUcp.config.ucpVersion', 'test-channel')
            ->willReturn('2026-01-11');

        $version = $this->service->getUcpVersion('test-channel');
        $this->assertEquals('2026-01-11', $version);
    }

    public function testGetUcpVersionDefault(): void
    {
        $this->systemConfigService
            ->expects($this->once())
            ->method('getString')
            ->with('SwagUcp.config.ucpVersion', 'test-channel')
            ->willReturn('');

        $version = $this->service->getUcpVersion('test-channel');
        $this->assertEquals(\SwagUcp\Ucp::VERSION, $version);
    }

    public function testGetCapabilities(): void
    {
        $this->systemConfigService
            ->method('getString')
            ->willReturn('2026-01-11');

        $capabilities = $this->service->getCapabilities('test-channel');

        $this->assertIsArray($capabilities);
        $this->assertCount(10, $capabilities, 'All 10 capabilities must be advertised');

        // Verify all expected capability names are present
        $capabilityNames = array_map(fn (array $cap) => $cap['name'], $capabilities);

        $expectedCapabilities = [
            Ucp::CAPABILITY_CHECKOUT,
            Ucp::CAPABILITY_FULFILLMENT,
            Ucp::CAPABILITY_CATALOG_SEARCH,
            Ucp::CAPABILITY_CATALOG_LOOKUP,
            Ucp::CAPABILITY_CART,
            Ucp::CAPABILITY_ORDER,
            Ucp::CAPABILITY_DISCOUNT,
            Ucp::CAPABILITY_BUYER_CONSENT,
            Ucp::CAPABILITY_AP2_MANDATE,
            Ucp::CAPABILITY_IDENTITY_LINKING,
        ];

        foreach ($expectedCapabilities as $expectedName) {
            $this->assertContains($expectedName, $capabilityNames, "Missing capability: $expectedName");
        }

        // Verify each capability has the required fields
        foreach ($capabilities as $cap) {
            $this->assertArrayHasKey('name', $cap);
            $this->assertArrayHasKey('version', $cap);
            $this->assertArrayHasKey('spec', $cap);
            $this->assertArrayHasKey('schema', $cap);
            $this->assertEquals('2026-01-11', $cap['version']);
        }

        // Verify checkout capability specifically
        $checkoutCap = $this->findCapability($capabilities, Ucp::CAPABILITY_CHECKOUT);
        $this->assertNotNull($checkoutCap);
        $this->assertArrayNotHasKey('extends', $checkoutCap);

        // Verify fulfillment extends checkout
        $fulfillmentCap = $this->findCapability($capabilities, Ucp::CAPABILITY_FULFILLMENT);
        $this->assertNotNull($fulfillmentCap);
        $this->assertEquals(Ucp::CAPABILITY_CHECKOUT, $fulfillmentCap['extends']);

        // Verify discount extends both cart and checkout
        $discountCap = $this->findCapability($capabilities, Ucp::CAPABILITY_DISCOUNT);
        $this->assertNotNull($discountCap);
        $this->assertEquals([Ucp::CAPABILITY_CART, Ucp::CAPABILITY_CHECKOUT], $discountCap['extends']);

        // Verify buyer_consent extends checkout
        $buyerConsentCap = $this->findCapability($capabilities, Ucp::CAPABILITY_BUYER_CONSENT);
        $this->assertNotNull($buyerConsentCap);
        $this->assertEquals(Ucp::CAPABILITY_CHECKOUT, $buyerConsentCap['extends']);

        // Verify ap2_mandate extends checkout
        $ap2MandateCap = $this->findCapability($capabilities, Ucp::CAPABILITY_AP2_MANDATE);
        $this->assertNotNull($ap2MandateCap);
        $this->assertEquals(Ucp::CAPABILITY_CHECKOUT, $ap2MandateCap['extends']);

        // Verify root capabilities have no extends
        foreach ([Ucp::CAPABILITY_CHECKOUT, Ucp::CAPABILITY_CATALOG_SEARCH, Ucp::CAPABILITY_CATALOG_LOOKUP, Ucp::CAPABILITY_CART, Ucp::CAPABILITY_ORDER, Ucp::CAPABILITY_IDENTITY_LINKING] as $rootCap) {
            $cap = $this->findCapability($capabilities, $rootCap);
            $this->assertArrayNotHasKey('extends', $cap, "Root capability $rootCap should not have extends");
        }
    }

    /**
     * @param list<array<string, mixed>> $capabilities
     *
     * @return array<string, mixed>|null
     */
    private function findCapability(array $capabilities, string $name): ?array
    {
        foreach ($capabilities as $cap) {
            if (($cap['name'] ?? null) === $name) {
                return $cap;
            }
        }

        return null;
    }

    public function testGetSigningKeys(): void
    {
        $expectedKeys = [
            [
                'kid' => 'test_key',
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => 'test_x',
                'y' => 'test_y',
                'use' => 'sig',
                'alg' => 'ES256'
            ]
        ];

        $this->keyManagementService
            ->expects($this->once())
            ->method('getPublicKeys')
            ->with('test-channel')
            ->willReturn($expectedKeys);

        $keys = $this->service->getSigningKeys('test-channel');
        $this->assertEquals($expectedKeys, $keys);
    }
}
