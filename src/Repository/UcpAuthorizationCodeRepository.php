<?php

declare(strict_types=1);

namespace SwagUcp\Repository;

use Doctrine\DBAL\Connection;
use SwagUcp\Entity\UcpAuthorizationCode;

class UcpAuthorizationCodeRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function save(UcpAuthorizationCode $authCode): void
    {
        $this->connection->insert('ucp_authorization_code', [
            'code' => $authCode->code,
            'client_id' => $authCode->clientId,
            'redirect_uri' => $authCode->redirectUri,
            'scope' => $authCode->scope,
            'code_challenge' => $authCode->codeChallenge,
            'customer_id' => $authCode->customerId,
            'expires_at' => $authCode->expiresAt->format('Y-m-d H:i:s'),
            'created_at' => $authCode->createdAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function findByCode(string $code): ?UcpAuthorizationCode
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ucp_authorization_code WHERE code = ?',
            [$code]
        );

        if (!$row) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function deleteByCode(string $code): void
    {
        $this->connection->delete('ucp_authorization_code', ['code' => $code]);
    }

    /**
     * Delete expired authorization codes (housekeeping).
     */
    public function deleteExpired(): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM ucp_authorization_code WHERE expires_at < NOW()'
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): UcpAuthorizationCode
    {
        return new UcpAuthorizationCode(
            code: $row['code'],
            clientId: $row['client_id'],
            redirectUri: $row['redirect_uri'],
            scope: $row['scope'],
            codeChallenge: $row['code_challenge'],
            customerId: $row['customer_id'],
            expiresAt: new \DateTimeImmutable($row['expires_at']),
            createdAt: new \DateTimeImmutable($row['created_at']),
        );
    }
}
