<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\JsonMergePatchHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(JsonMergePatchHelper::class)]
class JsonMergePatchHelperTest extends TestCase
{
    public function testObjectsAreMergedRecursively(): void
    {
        $target = ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'integer']]];
        $patch = ['properties' => ['b' => ['type' => 'number'], 'c' => ['type' => 'boolean']]];

        $this->assertSame(
            ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'number'], 'c' => ['type' => 'boolean']]],
            JsonMergePatchHelper::apply($target, $patch)
        );
    }

    public function testNullRemovesKeys(): void
    {
        $this->assertSame(['b' => 2], JsonMergePatchHelper::apply(['a' => 1, 'b' => 2], ['a' => null, 'c' => null]));
        $this->assertSame(['x' => []], JsonMergePatchHelper::apply(['x' => ['a' => 1]], ['x' => ['a' => null]]));
    }

    public function testListsAreReplaced(): void
    {
        $this->assertSame(['mimeTypes' => ['b/c']], JsonMergePatchHelper::apply(['mimeTypes' => ['a/b', 'a/c']], ['mimeTypes' => ['b/c']]));
    }

    public function testScalarsReplaceObjectsAndTheOtherWayAround(): void
    {
        $this->assertSame(['a' => 'x'], JsonMergePatchHelper::apply(['a' => ['b' => 1]], ['a' => 'x']));
        $this->assertSame(['a' => ['b' => 1]], JsonMergePatchHelper::apply(['a' => 'x'], ['a' => ['b' => 1]]));
    }

    public function testEmptyPatchOfAnObjectKeepsTheObject(): void
    {
        $this->assertSame(['a' => ['b' => 1]], JsonMergePatchHelper::apply(['a' => ['b' => 1]], ['a' => []]));
    }

    public function testEmptyPatchOfAScalarSetsTheEmptyArray(): void
    {
        $this->assertSame(['a' => []], JsonMergePatchHelper::apply(['a' => null], ['a' => []]));
    }
}
