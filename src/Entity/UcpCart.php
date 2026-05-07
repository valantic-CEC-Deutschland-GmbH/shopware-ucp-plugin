<?php

declare(strict_types=1);

namespace SwagUcp\Entity;

class UcpCart
{
    /**
     * @var array<string, mixed>
     */
    public array $cartData;

    /**
     * @param array<string, mixed> $cartData
     */
    public function __construct(
        public readonly string $id,
        public readonly string $cartToken,
        array $cartData,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly \DateTimeImmutable $createdAt,
    ) {
        $this->cartData = $cartData;
    }
}
