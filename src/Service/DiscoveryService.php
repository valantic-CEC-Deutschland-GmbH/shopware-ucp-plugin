<?php

declare(strict_types=1);

namespace SwagUcp\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use SwagUcp\Ucp;

class DiscoveryService
{
    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly KeyManagementService $keyManagementService,
    ) {
    }

    public function getUcpVersion(string $salesChannelId): string
    {
        $version = $this->systemConfigService->getString(Ucp::CONFIG_VERSION, $salesChannelId);

        return $version !== '' ? $version : Ucp::VERSION;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCapabilities(string $salesChannelId): array
    {
        $version = $this->getUcpVersion($salesChannelId);

        return [
            [
                'name' => Ucp::CAPABILITY_CHECKOUT,
                'version' => $version,
                'spec' => Ucp::SPEC_CHECKOUT,
                'schema' => Ucp::SCHEMA_CHECKOUT,
            ],
            [
                'name' => Ucp::CAPABILITY_FULFILLMENT,
                'version' => $version,
                'spec' => Ucp::SPEC_FULFILLMENT,
                'schema' => Ucp::SCHEMA_FULFILLMENT,
                'extends' => Ucp::CAPABILITY_CHECKOUT,
            ],
            [
                'name' => Ucp::CAPABILITY_CATALOG_SEARCH,
                'version' => $version,
                'spec' => Ucp::SPEC_CATALOG_SEARCH,
                'schema' => Ucp::SCHEMA_CATALOG_SEARCH,
            ],
            [
                'name' => Ucp::CAPABILITY_CATALOG_LOOKUP,
                'version' => $version,
                'spec' => Ucp::SPEC_CATALOG_LOOKUP,
                'schema' => Ucp::SCHEMA_CATALOG_LOOKUP,
            ],
            [
                'name' => Ucp::CAPABILITY_CART,
                'version' => $version,
                'spec' => Ucp::SPEC_CART,
                'schema' => Ucp::SCHEMA_CART,
            ],
            [
                'name' => Ucp::CAPABILITY_ORDER,
                'version' => $version,
                'spec' => Ucp::SPEC_ORDER,
                'schema' => Ucp::SCHEMA_ORDER,
            ],
            [
                'name' => Ucp::CAPABILITY_DISCOUNT,
                'version' => $version,
                'spec' => Ucp::SPEC_DISCOUNT,
                'schema' => Ucp::SCHEMA_DISCOUNT,
                'extends' => [Ucp::CAPABILITY_CART, Ucp::CAPABILITY_CHECKOUT],
            ],
            [
                'name' => Ucp::CAPABILITY_BUYER_CONSENT,
                'version' => $version,
                'spec' => Ucp::SPEC_BUYER_CONSENT,
                'schema' => Ucp::SCHEMA_BUYER_CONSENT,
                'extends' => Ucp::CAPABILITY_CHECKOUT,
            ],
            [
                'name' => Ucp::CAPABILITY_AP2_MANDATE,
                'version' => $version,
                'spec' => Ucp::SPEC_AP2_MANDATE,
                'schema' => Ucp::SCHEMA_AP2_MANDATE,
                'extends' => Ucp::CAPABILITY_CHECKOUT,
            ],
            [
                'name' => Ucp::CAPABILITY_IDENTITY_LINKING,
                'version' => $version,
                'spec' => Ucp::SPEC_IDENTITY_LINKING,
                'schema' => Ucp::SCHEMA_IDENTITY_LINKING,
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    public function getSigningKeys(string $salesChannelId): array
    {
        return $this->keyManagementService->getPublicKeys($salesChannelId);
    }
}
