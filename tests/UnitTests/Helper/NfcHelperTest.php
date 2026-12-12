<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Exception\NfcKeyCollisionException;
use App\Helper\NfcHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(NfcHelper::class)]
class NfcHelperTest extends TestCase
{
    public function testNormalizeString(): void
    {
        $this->assertSame("\u{00E9}", NfcHelper::normalizeString("e\u{0301}"));
        $this->assertSame(' a ', NfcHelper::normalizeString(' a '));
        $this->assertSame("\xFF", NfcHelper::normalizeString("\xFF"));
    }

    public function testNormalizeArrayKeepsListsAndOtherTypes(): void
    {
        $this->assertSame(
            [0 => "\u{00E9}", 'k' => [1, null, true, 1.5], "\u{00E5}" => ['x' => "\u{00E5}"]],
            NfcHelper::normalizeArray([0 => "e\u{0301}", 'k' => [1, null, true, 1.5], "a\u{030A}" => ['x' => "a\u{030A}"]])
        );
    }

    public function testCollidingKeysAreRejected(): void
    {
        $this->expectException(NfcKeyCollisionException::class);
        NfcHelper::normalizeArray(["\u{00E9}" => 1, "e\u{0301}" => 2]);
    }

    public function testCollidingKeysInNestedArraysAreRejected(): void
    {
        try {
            NfcHelper::normalizeArray(['a' => ['x' => ["\u{00E9}" => 1, "e\u{0301}" => 2]]]);
            $this->fail('Expected a collision.');
        } catch (NfcKeyCollisionException $exception) {
            $this->assertSame("\u{00E9}", $exception->key);
        }
    }

    public function testSameKeyInDifferentArraysIsNoCollision(): void
    {
        $this->assertSame(
            ['a' => ["\u{00E9}" => 1], 'b' => ["\u{00E9}" => 2]],
            NfcHelper::normalizeArray(['a' => ["e\u{0301}" => 1], 'b' => ["\u{00E9}" => 2]])
        );
    }
}
