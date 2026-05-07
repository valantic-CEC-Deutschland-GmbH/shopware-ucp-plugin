<?php

declare(strict_types=1);

namespace SwagUcp\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use SwagUcp\Entity\UcpCheckoutSession;
use SwagUcp\Service\BuyerConsentService;

class BuyerConsentServiceTest extends TestCase
{
    private BuyerConsentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new BuyerConsentService();
    }

    public function testValidateConsentWithValidData(): void
    {
        $consentData = [
            'analytics' => true,
            'preferences' => true,
            'marketing' => false,
            'sale_of_data' => false,
        ];

        $result = $this->service->validateConsent($consentData);

        $this->assertEquals($consentData, $result);
    }

    public function testValidateConsentStripsUnknownFields(): void
    {
        $consentData = [
            'analytics' => true,
            'unknown_field' => true,
            'another_unknown' => false,
        ];

        $result = $this->service->validateConsent($consentData);

        $this->assertArrayHasKey('analytics', $result);
        $this->assertArrayNotHasKey('unknown_field', $result);
        $this->assertArrayNotHasKey('another_unknown', $result);
        $this->assertCount(1, $result);
    }

    public function testValidateConsentThrowsOnNonBooleanValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Consent field "analytics" must be a boolean');

        $this->service->validateConsent([
            'analytics' => 'yes',
        ]);
    }

    public function testValidateConsentThrowsOnIntegerValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Consent field "marketing" must be a boolean');

        $this->service->validateConsent([
            'marketing' => 1,
        ]);
    }

    public function testValidateConsentWithEmptyData(): void
    {
        $result = $this->service->validateConsent([]);

        $this->assertEmpty($result);
    }

    public function testValidateConsentPartialFields(): void
    {
        $consentData = [
            'analytics' => true,
            'marketing' => false,
        ];

        $result = $this->service->validateConsent($consentData);

        $this->assertCount(2, $result);
        $this->assertTrue($result['analytics']);
        $this->assertFalse($result['marketing']);
    }

    public function testStoreConsentInSession(): void
    {
        $session = new UcpCheckoutSession(
            id: 'chk_test123',
            cartToken: 'token_abc',
            status: 'incomplete',
            capabilities: [],
            checkoutData: [
                'buyer' => [
                    'email' => 'jane@example.com',
                    'first_name' => 'Jane',
                    'last_name' => 'Doe',
                ],
            ],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $consentData = [
            'analytics' => true,
            'preferences' => true,
            'marketing' => false,
            'sale_of_data' => false,
        ];

        $this->service->storeConsent($session, $consentData);

        $this->assertArrayHasKey('consent', $session->checkoutData['buyer']);
        $this->assertEquals($consentData, $session->checkoutData['buyer']['consent']);
        // Verify existing buyer data is preserved
        $this->assertEquals('jane@example.com', $session->checkoutData['buyer']['email']);
    }

    public function testStoreConsentCreatesBuyerKeyIfMissing(): void
    {
        $session = new UcpCheckoutSession(
            id: 'chk_test456',
            cartToken: 'token_def',
            status: 'incomplete',
            capabilities: [],
            checkoutData: [],
            expiresAt: new \DateTimeImmutable('+30 minutes'),
            createdAt: new \DateTimeImmutable(),
        );

        $consentData = ['analytics' => true];

        $this->service->storeConsent($session, $consentData);

        $this->assertArrayHasKey('buyer', $session->checkoutData);
        $this->assertArrayHasKey('consent', $session->checkoutData['buyer']);
        $this->assertEquals(['analytics' => true], $session->checkoutData['buyer']['consent']);
    }

    public function testGetConsentFromSessionWhenPresent(): void
    {
        $checkoutData = [
            'buyer' => [
                'email' => 'user@example.com',
                'consent' => [
                    'analytics' => true,
                    'marketing' => false,
                ],
            ],
        ];

        $result = $this->service->getConsentFromSession($checkoutData);

        $this->assertNotNull($result);
        $this->assertTrue($result['analytics']);
        $this->assertFalse($result['marketing']);
    }

    public function testGetConsentFromSessionWhenAbsent(): void
    {
        $checkoutData = [
            'buyer' => [
                'email' => 'user@example.com',
            ],
        ];

        $result = $this->service->getConsentFromSession($checkoutData);

        $this->assertNull($result);
    }

    public function testGetConsentFromSessionWhenNoBuyer(): void
    {
        $checkoutData = [];

        $result = $this->service->getConsentFromSession($checkoutData);

        $this->assertNull($result);
    }

    public function testIsConsentGrantedTrue(): void
    {
        $consentData = [
            'analytics' => true,
            'marketing' => false,
        ];

        $this->assertTrue($this->service->isConsentGranted($consentData, 'analytics'));
    }

    public function testIsConsentGrantedFalse(): void
    {
        $consentData = [
            'analytics' => true,
            'marketing' => false,
        ];

        $this->assertFalse($this->service->isConsentGranted($consentData, 'marketing'));
    }

    public function testIsConsentGrantedMissingField(): void
    {
        $consentData = [
            'analytics' => true,
        ];

        $this->assertFalse($this->service->isConsentGranted($consentData, 'preferences'));
    }

    public function testHasMarketingConsentTrue(): void
    {
        $checkoutData = [
            'buyer' => [
                'consent' => [
                    'marketing' => true,
                ],
            ],
        ];

        $this->assertTrue($this->service->hasMarketingConsent($checkoutData));
    }

    public function testHasMarketingConsentFalse(): void
    {
        $checkoutData = [
            'buyer' => [
                'consent' => [
                    'marketing' => false,
                    'analytics' => true,
                ],
            ],
        ];

        $this->assertFalse($this->service->hasMarketingConsent($checkoutData));
    }

    public function testHasMarketingConsentNoConsent(): void
    {
        $checkoutData = [
            'buyer' => [
                'email' => 'user@example.com',
            ],
        ];

        $this->assertFalse($this->service->hasMarketingConsent($checkoutData));
    }

    public function testHasMarketingConsentNoBuyer(): void
    {
        $this->assertFalse($this->service->hasMarketingConsent([]));
    }
}
