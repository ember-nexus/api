<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type;

use App\Type\CapabilitySet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(CapabilitySet::class)]
class CapabilitySetTest extends TestCase
{
    public function testEmptySetContainsNothing(): void
    {
        $set = CapabilitySet::empty();
        $this->assertTrue($set->isEmpty());
        $this->assertFalse($set->hasWildcard());
        $this->assertFalse($set->contains('index.manage'));
        $this->assertSame([], $set->toList());
    }

    public function testDuplicatesAreRemoved(): void
    {
        $this->assertSame(['index.manage', 'role.assign'], (new CapabilitySet(['index.manage', 'role.assign', 'index.manage']))->toList());
    }

    public function testContains(): void
    {
        $set = new CapabilitySet(['index.manage']);
        $this->assertTrue($set->contains('index.manage'));
        $this->assertFalse($set->contains('role.assign'));
    }

    public function testWildcardContainsEverything(): void
    {
        $set = new CapabilitySet(['*']);
        $this->assertTrue($set->hasWildcard());
        $this->assertTrue($set->contains('index.manage'));
        $this->assertTrue($set->contains('anything.else'));
        $this->assertTrue($set->contains('*'));
    }

    public function testPartialWildcardsAreNotSupported(): void
    {
        $set = new CapabilitySet(['index.*']);
        $this->assertFalse($set->hasWildcard());
        $this->assertFalse($set->contains('index.manage'));
    }

    public function testNonWildcardSetDoesNotContainWildcard(): void
    {
        $this->assertFalse((new CapabilitySet(['index.manage', 'role.assign']))->contains('*'));
    }

    public function testContainsAll(): void
    {
        $set = new CapabilitySet(['index.manage', 'role.assign']);
        $this->assertTrue($set->containsAll([]));
        $this->assertTrue($set->containsAll(['index.manage']));
        $this->assertTrue($set->containsAll(['role.assign', 'index.manage']));
        $this->assertFalse($set->containsAll(['index.manage', 'user.manage']));
        $this->assertFalse($set->containsAll(['*']));
        $this->assertTrue((new CapabilitySet(['*']))->containsAll(['*', 'user.manage']));
    }

    public function testIntersect(): void
    {
        $set = new CapabilitySet(['index.manage', 'role.assign']);
        $this->assertSame(['index.manage'], $set->intersect(['index.manage', 'user.manage'])->toList());
        $this->assertSame([], $set->intersect([])->toList());
        $this->assertSame([], $set->intersect(['user.manage'])->toList());
    }

    public function testIntersectWithWildcardOfThisSetReturnsTheOtherSet(): void
    {
        $this->assertSame(['index.manage'], (new CapabilitySet(['*']))->intersect(['index.manage'])->toList());
        $this->assertSame([], (new CapabilitySet(['*']))->intersect([])->toList());
    }

    public function testIntersectWithWildcardOfTheOtherSetReturnsThisSet(): void
    {
        $this->assertSame(['index.manage'], (new CapabilitySet(['index.manage']))->intersect(['*'])->toList());
    }

    public function testUnion(): void
    {
        $union = (new CapabilitySet(['index.manage']))->union(new CapabilitySet(['role.assign', 'index.manage']));
        $this->assertSame(['index.manage', 'role.assign'], $union->toList());
    }
}
