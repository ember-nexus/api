<?php

declare(strict_types=1);

namespace App\Type;

use DateTimeInterface;
use Exception;
use Safe\DateTimeImmutable;

/**
 * A role attached to a user, including who assigned it. Stored in the internal property `_roles` of the user node.
 */
final readonly class RoleAssignment
{
    public const string ISSUER_CLI = 'cli';
    /**
     * Default roles of the registration, see the configuration `register.defaultRoles`.
     */
    public const string ISSUER_REGISTER = 'register';
    public const string ISSUER_API_USER_PREFIX = 'api:user:';

    public function __construct(
        private string $role,
        private string $issuer,
        private DateTimeImmutable $assigned,
    ) {
    }

    public static function issuerFromApiUser(Uuid $userId): string
    {
        return self::ISSUER_API_USER_PREFIX.$userId->toString();
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getIssuer(): string
    {
        return $this->issuer;
    }

    public function getAssigned(): DateTimeImmutable
    {
        return $this->assigned;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    public static function tryFromArray(array $raw): ?self
    {
        $role = $raw['role'] ?? null;
        $issuer = $raw['issuer'] ?? null;
        $assigned = $raw['assigned'] ?? null;
        if (!is_string($role) || !is_string($issuer) || !is_string($assigned)) {
            return null;
        }
        try {
            $assignedDate = new DateTimeImmutable($assigned);
        } catch (Exception) {
            return null;
        }

        return new self($role, $issuer, $assignedDate);
    }

    /**
     * @return array{role: string, issuer: string, assigned: string}
     */
    public function toArray(): array
    {
        return [
            'role' => $this->role,
            'issuer' => $this->issuer,
            'assigned' => $this->assigned->format(DateTimeInterface::ATOM),
        ];
    }
}
