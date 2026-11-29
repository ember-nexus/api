<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\AccessGrantingRelationTypeHelper;
use App\Type\AccessType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(AccessGrantingRelationTypeHelper::class)]
class AccessGrantingRelationTypeHelperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<AccessType>}>
     */
    public static function relationTypes(): iterable
    {
        yield 'pointer relation' => ['HAS_TAG', []];
        yield 'unknown access name' => ['HAS_FOO_ACCESS', []];
        yield 'lower case' => ['has_read_access', []];
        yield 'state' => ['HAS_STATE', []];
        yield 'read' => ['HAS_READ_ACCESS', [AccessType::READ]];
        yield 'create' => ['HAS_CREATE_ACCESS', [AccessType::CREATE]];
        yield 'update' => ['HAS_UPDATE_ACCESS', [AccessType::UPDATE]];
        yield 'delete' => ['HAS_DELETE_ACCESS', [AccessType::DELETE]];
        yield 'search' => ['HAS_SEARCH_ACCESS', [AccessType::SEARCH]];
        yield 'govern' => ['HAS_GOVERN_ACCESS', [AccessType::GOVERN]];
        yield 'execute' => ['HAS_EXECUTE_ACCESS', [AccessType::EXECUTE]];
        yield 'owns' => ['OWNS', AccessType::cases()];
        yield 'group' => ['IS_IN_GROUP', AccessType::cases()];
    }

    /**
     * @param list<AccessType> $expected
     */
    #[DataProvider('relationTypes')]
    public function testGrantedAccessTypes(string $relationType, array $expected): void
    {
        $this->assertSame($expected, AccessGrantingRelationTypeHelper::getGrantedAccessTypes($relationType));
        $this->assertSame([] !== $expected, AccessGrantingRelationTypeHelper::isAccessGrantingRelationType($relationType));
    }

    public function testOwnershipAndMembershipHandOutGovernAccessToo(): void
    {
        $this->assertContains(AccessType::GOVERN, AccessGrantingRelationTypeHelper::getGrantedAccessTypes('OWNS'));
        $this->assertContains(AccessType::GOVERN, AccessGrantingRelationTypeHelper::getGrantedAccessTypes('IS_IN_GROUP'));
    }
}
