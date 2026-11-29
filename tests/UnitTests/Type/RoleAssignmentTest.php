<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type;

use App\Type\RoleAssignment;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

#[Small]
#[CoversClass(RoleAssignment::class)]
class RoleAssignmentTest extends TestCase
{
    public function testGetters(): void
    {
        $assigned = new DateTimeImmutable('2026-11-29T21:00:00+00:00');
        $assignment = new RoleAssignment('admin', 'cli', $assigned);
        $this->assertSame('admin', $assignment->getRole());
        $this->assertSame('cli', $assignment->getIssuer());
        $this->assertSame($assigned, $assignment->getAssigned());
    }

    public function testToArrayAndBack(): void
    {
        $assignment = new RoleAssignment('editor', 'api:user:02IiNr0G8viOVKjzAMjHS4DASb93nrGVPG8KU', new DateTimeImmutable('2026-11-29T21:05:00+00:00'));
        $raw = $assignment->toArray();
        $this->assertSame(
            ['role' => 'editor', 'issuer' => 'api:user:02IiNr0G8viOVKjzAMjHS4DASb93nrGVPG8KU', 'assigned' => '2026-11-29T21:05:00+00:00'],
            $raw
        );
        $parsed = RoleAssignment::tryFromArray($raw);
        $this->assertNotNull($parsed);
        $this->assertSame($raw, $parsed->toArray());
    }

    public function testIssuerFromApiUser(): void
    {
        $this->assertSame(
            'api:user:02IiNr0G8viOVKjzAMjHS4DASb93nrGVPG8KU',
            RoleAssignment::issuerFromApiUser(Uuid::fromString('02IiNr0G8viOVKjzAMjHS4DASb93nrGVPG8KU'))
        );
    }

    /**
     * @param array<string, mixed> $raw
     */
    #[DataProvider('malformedProvider')]
    public function testMalformedDataIsRejected(array $raw): void
    {
        $this->assertNull(RoleAssignment::tryFromArray($raw));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedProvider(): array
    {
        return [
            'empty' => [[]],
            'missing role' => [['issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']],
            'missing issuer' => [['role' => 'admin', 'assigned' => '2026-11-29T21:00:00+00:00']],
            'missing assigned' => [['role' => 'admin', 'issuer' => 'cli']],
            'role is not a string' => [['role' => 1, 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']],
            'assigned is not a date' => [['role' => 'admin', 'issuer' => 'cli', 'assigned' => 'not a date']],
        ];
    }
}
