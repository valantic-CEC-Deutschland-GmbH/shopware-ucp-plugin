<?php

declare(strict_types=1);

namespace SwagUcp\Entity;

class UcpAuthorizationCode
{
    public function __construct(
        public readonly string $code,
        public readonly string $clientId,
        public readonly string $redirectUri,
        public readonly string $scope,
        public readonly string $codeChallenge,
        public readonly string $customerId,
        public readonly \DateTimeInterface $expiresAt,
        public readonly \DateTimeInterface $createdAt,
    ) {
    }

    public function isExpired(): bool
    {
        return $this->expiresAt < new \DateTimeImmutable();
    }
}
