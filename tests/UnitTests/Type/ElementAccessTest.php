<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type;

use App\Type\ElementAccess;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(ElementAccess::class)]
class ElementAccessTest extends TestCase
{
    public function testToArray(): void
    {
        $elementId = Uuid::generate();
        $access = ['read' => ['a'], 'search' => [], 'create' => [], 'update' => [], 'delete' => [], 'govern' => [], 'execute' => []];
        $principals = ['a' => ['type' => 'User', 'name' => null]];
        $elementAccess = new ElementAccess($elementId, true, false, $access, $principals);

        $this->assertSame($elementId, $elementAccess->getElementId());
        $this->assertTrue($elementAccess->isPublic());
        $this->assertFalse($elementAccess->isTruncated());
        $this->assertSame($access, $elementAccess->getAccess());
        $this->assertSame($principals, $elementAccess->getPrincipals());
        $this->assertSame([
            'type' => '_ElementAccess',
            'id' => '/x/access',
            'element' => $elementId->toString(),
            'public' => true,
            'truncated' => false,
            'access' => $access,
            'principals' => $principals,
        ], $elementAccess->toArray('/x/access'));
    }

    public function testNoPrincipalsAreAnEmptyJsonObject(): void
    {
        $elementAccess = new ElementAccess(Uuid::generate(), false, false, ['read' => []], []);

        $this->assertSame('{}', json_encode($elementAccess->toArray('/x/access')['principals']));
    }
}
