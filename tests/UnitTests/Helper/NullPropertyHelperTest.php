<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\NullPropertyHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(NullPropertyHelper::class)]
class NullPropertyHelperTest extends TestCase
{
    public function testNullKeysOfNestedObjectsAreDropped(): void
    {
        $this->assertSame(['a' => ['b' => 1, 'd' => ['e' => 2]]], NullPropertyHelper::strip(['a' => ['b' => 1, 'c' => null, 'd' => ['e' => 2, 'f' => null]]]));
    }

    public function testListsKeepTheirItemsButObjectsInThemAreCleaned(): void
    {
        $this->assertSame([1, null, ['a' => 1]], NullPropertyHelper::strip([1, null, ['a' => 1, 'b' => null]]));
    }

    public function testScalarsAreReturnedAsTheyAre(): void
    {
        $this->assertSame('x', NullPropertyHelper::strip('x'));
        $this->assertNull(NullPropertyHelper::strip(null));
        $this->assertSame([], NullPropertyHelper::strip([]));
    }
}
