<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Service\AccessListReducer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(AccessListReducer::class)]
class AccessListReducerTest extends TestCase
{
    public function testNothingToReduce(): void
    {
        $this->assertSame(['groups' => [], 'users' => []], (new AccessListReducer())->reduce([], [], []));
    }

    public function testResultIsSortedAndWithoutDuplicates(): void
    {
        $this->assertSame(
            ['groups' => ['a', 'b'], 'users' => ['x', 'y']],
            (new AccessListReducer())->reduce(['b', 'a', 'b'], ['y', 'x', 'y'], [])
        );
    }

    public function testGroupWhichIsMemberOfAnotherListedGroupIsDropped(): void
    {
        $this->assertSame(
            ['groups' => ['outer'], 'users' => []],
            (new AccessListReducer())->reduce(['inner', 'outer'], [], ['inner' => ['outer']])
        );
    }

    public function testMembershipThroughAGroupWhichIsNotListedDoesNotCover(): void
    {
        $this->assertSame(
            ['groups' => ['inner', 'outer'], 'users' => []],
            (new AccessListReducer())->reduce(['inner', 'outer'], [], ['inner' => ['unlisted']])
        );
    }

    public function testUserWhichIsMemberOfAListedGroupIsDropped(): void
    {
        $this->assertSame(
            ['groups' => ['g'], 'users' => ['alone']],
            (new AccessListReducer())->reduce(['g'], ['member', 'alone'], ['member' => ['other', 'g']])
        );
    }

    public function testUserIsOnlyCoveredByGroupsListedForTheSameAccess(): void
    {
        $reducer = new AccessListReducer();
        $ancestors = ['bob' => ['editors']];
        // read: bob is covered by the group; update: the group is not listed, bob stays
        $this->assertSame(['groups' => ['editors'], 'users' => []], $reducer->reduce(['editors'], ['bob'], $ancestors));
        $this->assertSame(['groups' => [], 'users' => ['bob']], $reducer->reduce([], ['bob'], $ancestors));
    }

    public function testGroupsWhichAreMembersOfEachOtherKeepTheSmallestId(): void
    {
        $this->assertSame(
            ['groups' => ['a'], 'users' => []],
            (new AccessListReducer())->reduce(['a', 'b'], [], ['a' => ['b'], 'b' => ['a']])
        );
    }

    public function testGroupIsNotCoveredByItself(): void
    {
        $this->assertSame(
            ['groups' => ['a'], 'users' => []],
            (new AccessListReducer())->reduce(['a'], [], ['a' => ['a']])
        );
    }

    public function testLimitKeepsEverythingBelowTheLimit(): void
    {
        $access = ['read' => ['a', 'b'], 'update' => ['a']];
        $this->assertSame(['access' => $access, 'truncated' => false], (new AccessListReducer())->limit($access, 2));
    }

    public function testLimitCutsDistinctPrincipalsInOrderOfAccessTypes(): void
    {
        $result = (new AccessListReducer())->limit(['read' => ['a', 'b', 'c'], 'update' => ['a', 'c', 'd'], 'delete' => []], 2);

        $this->assertSame(['read' => ['a', 'b'], 'update' => ['a'], 'delete' => []], $result['access']);
        $this->assertTrue($result['truncated']);
    }
}
