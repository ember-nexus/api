<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\MultiPartExtensionRegistry;
use App\Service\WebDav\WebDavNameService;
use App\Tests\UnitTests\AssertLoggerTrait;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;
use App\Type\WebDav\WebDavNodeKind;
use Beste\Psr\Log\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavNameService::class)]
#[CoversClass(WebDavNode::class)]
#[CoversClass(WebDavNodeKind::class)]
class WebDavNameServiceTest extends TestCase
{
    use AssertLoggerTrait;

    private TestLogger $logger;

    private function createService(): WebDavNameService
    {
        $this->logger = TestLogger::create();

        return new WebDavNameService($this->logger, new MultiPartExtensionRegistry());
    }

    private function node(mixed $name, ?Uuid $id = null): WebDavNode
    {
        return new WebDavNode($id ?? Uuid::generate(), $name, false, true, false, true);
    }

    /**
     * A second valid uuid with the same last 8 base62 characters. The value is `timestamp * 2^136 + random`, and
     * 62^8 = 2^8 * 31^8 divides `31^8 * 2^136`, so moving the timestamp by 31^8 leaves the tail untouched.
     */
    public static function uuidWithSameTail(Uuid $uuid): Uuid
    {
        $step = 31 ** 8;
        $timestamp = $uuid->getTimestampMs();
        $timestamp = $timestamp > $step ? $timestamp - $step : $timestamp + $step;
        $bytes = $uuid->toBytes();

        return Uuid::fromBytes(substr($bytes, 0, 4).substr(pack('J', $timestamp), 2).substr($bytes, 10));
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function splitProvider(): iterable
    {
        yield 'simple' => ['report.pdf', 'report', 'pdf'];
        yield 'dotfile' => ['.gitignore', '', 'gitignore'];
        yield 'trailing dot' => ['foo.', 'foo.', null];
        yield 'dot inside of text' => ['v1.2 notes', 'v1.2 notes', null];
        yield 'no dot' => ['Makefile', 'Makefile', null];
        yield 'multi part' => ['a.tar.gz', 'a', 'tar.gz'];
        yield 'configured multi part' => ['home.blade.php', 'home', 'blade.php'];
        yield 'multi part keeps casing' => ['a.TAR.GZ', 'a', 'TAR.GZ'];
        yield 'multi part beats single' => ['archive.v2.tar.xz', 'archive.v2', 'tar.xz'];
        yield 'unknown double extension' => ['a.foo.bar', 'a.foo', 'bar'];
        yield 'too long extension' => ['a.abcdefghijk', 'a.abcdefghijk', null];
        yield 'extension with special character' => ['a.p-f', 'a.p-f', null];
    }

    #[DataProvider('splitProvider')]
    public function testSplitName(string $name, string $base, ?string $extension): void
    {
        $this->assertSame([$base, $extension], $this->createService()->splitName($name));
    }

    public function testNormalizeConvertsToNfcAndRejectsInvalidUtf8(): void
    {
        $service = $this->createService();
        $this->assertSame("\u{00E9}", $service->normalize("e\u{0301}"));
        $this->assertSame("\u{00E9}", $service->normalize("\u{00E9}"));
        $this->assertNull($service->normalize("\xFF\xFE"));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function segmentProvider(): iterable
    {
        yield 'plain' => ['report.pdf', true];
        yield 'empty' => ['', false];
        yield 'dot' => ['.', false];
        yield 'double dot' => ['..', false];
        yield 'dotfile is fine' => ['.gitignore', true];
        yield 'slash' => ['a/b', false];
        yield 'backslash' => ['a\\b', false];
        yield 'colon' => ['a:b', false];
        yield 'question mark' => ['a?', false];
        yield 'nul' => ["a\0b", false];
        yield 'unicode' => ['Übergrößenträger', true];
    }

    #[DataProvider('segmentProvider')]
    public function testIsValidSegment(string $segment, bool $valid): void
    {
        $this->assertSame($valid, $this->createService()->isValidSegment($segment));
    }

    public function testEndsWithFullUuidSuffix(): void
    {
        $service = $this->createService();
        $uuid = Uuid::generate()->toString();
        $this->assertTrue($service->endsWithFullUuidSuffix('report ('.$uuid.')'));
        $this->assertTrue($service->endsWithFullUuidSuffix('('.$uuid.')'));
        // a name which is a uuid is common and fine, as is a uuid somewhere else
        $this->assertFalse($service->endsWithFullUuidSuffix($uuid));
        $this->assertFalse($service->endsWithFullUuidSuffix('copy of '.$uuid));
        $this->assertFalse($service->endsWithFullUuidSuffix('report ('.$uuid.').pdf'));
        $this->assertFalse($service->endsWithFullUuidSuffix(Uuid::generate()->toHex()));
        $this->assertFalse($service->endsWithFullUuidSuffix('report (x7Kq9mPa)'));
        $this->assertFalse($service->endsWithFullUuidSuffix('report ('.str_repeat('a', 37).')'));
    }

    public function testNameWhichIsAUuidIsAValidDisplayName(): void
    {
        $uuid = Uuid::generate();
        $this->assertSame($uuid->toString(), $this->createService()->getDisplayName($this->node($uuid->toString())));
    }

    public function testDisplayNameOfValidNameIsNormalized(): void
    {
        $this->assertSame("caf\u{00E9}.txt", $this->createService()->getDisplayName($this->node("cafe\u{0301}.txt")));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'not a string' => [42];
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'forbidden characters' => ['a*b'];
        yield 'dot segment' => ['..'];
        yield 'invalid utf-8' => ["\xFF"];
        yield 'ends with full uuid suffix' => ['copy ({uuid})'];
    }

    #[DataProvider('invalidNameProvider')]
    public function testInvalidNamesFallBackToTheIdTail(mixed $name): void
    {
        $uuid = Uuid::generate();
        if (is_string($name)) {
            $name = str_replace('{uuid}', Uuid::generate()->toString(), $name);
        }
        $service = $this->createService();
        $this->assertSame(substr($uuid->toString(), -8), $service->getDisplayName($this->node($name, $uuid)));
    }

    public function testKindClassification(): void
    {
        $id = Uuid::generate();
        $kind = static fn (bool $folder, bool $file, bool $owns, bool $binary): WebDavNodeKind => new WebDavNode($id, 'x', $folder, $file, $owns, $binary)->getKind();
        $this->assertSame(WebDavNodeKind::FOLDER, $kind(true, true, true, true));
        $this->assertSame(WebDavNodeKind::FILE, $kind(false, true, true, true));
        $this->assertSame(WebDavNodeKind::IMPLICIT_FOLDER, $kind(false, false, true, true));
        $this->assertSame(WebDavNodeKind::IMPLICIT_FILE, $kind(false, false, false, true));
        $this->assertSame(WebDavNodeKind::INVISIBLE, $kind(false, false, false, false));
        $this->assertTrue(WebDavNodeKind::IMPLICIT_FOLDER->isCollection());
        $this->assertFalse(WebDavNodeKind::IMPLICIT_FILE->isCollection());
        $this->assertFalse(WebDavNodeKind::INVISIBLE->isVisible());
    }

    public function testSuffixedNamesKeepWhitespace(): void
    {
        $service = $this->createService();
        $this->assertSame(' a (x7Kq9mPa).pdf', $service->buildSuffixedName(' a.pdf', 'x7Kq9mPa'));
        $this->assertSame('a  (x7Kq9mPa).pdf', $service->buildSuffixedName('a .pdf', 'x7Kq9mPa'));
        $this->assertSame('(x7Kq9mPa).gitignore', $service->buildSuffixedName('.gitignore', 'x7Kq9mPa'));
        foreach ([' a.pdf', 'a .pdf', ' notes ', ' .gitignore'] as $name) {
            $parsed = $service->parseSuffixedSegment($service->buildSuffixedName($name, 'x7Kq9mPa'));
            $this->assertSame($name, $parsed['name'] ?? null);
        }
    }

    public function testSuffixedNames(): void
    {
        $service = $this->createService();
        $this->assertSame('Foo (x7Kq9mPa).pdf', $service->buildSuffixedName('Foo.pdf', 'x7Kq9mPa'));
        $this->assertSame('Makefile (x7Kq9mPa)', $service->buildSuffixedName('Makefile', 'x7Kq9mPa'));
        $this->assertSame('(x7Kq9mPa).gitignore', $service->buildSuffixedName('.gitignore', 'x7Kq9mPa'));
        $this->assertSame('a (x7Kq9mPa).tar.gz', $service->buildSuffixedName('a.tar.gz', 'x7Kq9mPa'));
    }

    public function testParseSuffixedSegment(): void
    {
        $service = $this->createService();
        $full = Uuid::generate()->toString();
        $this->assertSame(['name' => 'Foo.pdf', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment('Foo (x7Kq9mPa).pdf'));
        $this->assertSame(['name' => 'Foo.pdf', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment('Foo(x7Kq9mPa).pdf'));
        $this->assertSame(['name' => 'Foo.pdf', 'fragment' => $full, 'full' => true], $service->parseSuffixedSegment('Foo ('.$full.').pdf'));
        $this->assertSame(['name' => 'a.tar.gz', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment('a (x7Kq9mPa).tar.gz'));
        $this->assertSame(['name' => 'a.tar.gz', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment('a.tar (x7Kq9mPa).gz'));
        $this->assertSame(['name' => '.gitignore', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment('(x7Kq9mPa).gitignore'));
        $this->assertSame(['name' => '.gitignore', 'fragment' => 'x7Kq9mPa', 'full' => false], $service->parseSuffixedSegment(' (x7Kq9mPa).gitignore'));
        $this->assertNull($service->parseSuffixedSegment('Foo.pdf'));
        $this->assertNull($service->parseSuffixedSegment('Foo (short).pdf'));
    }

    public function testUniqueNamesAreUsedUnchanged(): void
    {
        $service = $this->createService();
        $a = $this->node('a.pdf');
        $b = $this->node('b.pdf');
        $this->assertSame([$a->id->toString() => 'a.pdf', $b->id->toString() => 'b.pdf'], $service->generateSegments([$a, $b]));
    }

    public function testSegmentsAreCaseSensitive(): void
    {
        $a = $this->node('A.pdf');
        $b = $this->node('a.pdf');
        $this->assertSame(['A.pdf', 'a.pdf'], array_values($this->createService()->generateSegments([$a, $b])));
    }

    public function testNfdAndNfcNamesAreTheSameName(): void
    {
        $a = $this->node("cafe\u{0301}.txt");
        $b = $this->node("caf\u{00E9}.txt");
        $segments = $this->createService()->generateSegments([$a, $b]);
        $this->assertSame(
            [
                "caf\u{00E9} (".substr($a->id->toString(), -8).').txt',
                "caf\u{00E9} (".substr($b->id->toString(), -8).').txt',
            ],
            [$segments[$a->id->toString()], $segments[$b->id->toString()]]
        );
    }

    public function testConflictingNamesGetTheShortForm(): void
    {
        $a = $this->node('Foo.pdf');
        $b = $this->node('Foo.pdf');
        $segments = $this->createService()->generateSegments([$a, $b]);
        $this->assertSame('Foo ('.substr($a->id->toString(), -8).').pdf', $segments[$a->id->toString()]);
        $this->assertSame('Foo ('.substr($b->id->toString(), -8).').pdf', $segments[$b->id->toString()]);
    }

    public function testNamelessSiblingsWithTheSameTailUseTheFullForm(): void
    {
        $uuid = Uuid::generate();
        $a = $this->node(null, $uuid);
        $b = $this->node(null, self::uuidWithSameTail($uuid));
        $tail = substr($uuid->toString(), -8);
        $segments = $this->createService()->generateSegments([$a, $b]);
        $this->assertSame(sprintf('%s (%s)', $tail, $a->id->toString()), $segments[$a->id->toString()]);
        $this->assertSame(sprintf('%s (%s)', $tail, $b->id->toString()), $segments[$b->id->toString()]);
    }

    public function testNamelessSiblingsWithDifferentTailsUseTheShortForm(): void
    {
        $a = $this->node(null);
        $b = $this->node('');
        $this->assertSame(
            [$a->id->toString() => substr($a->id->toString(), -8), $b->id->toString() => substr($b->id->toString(), -8)],
            $this->createService()->generateSegments([$a, $b])
        );
    }

    public function testShortFormEqualToASingleNameSwitchesToTheFullForm(): void
    {
        $a = $this->node('Foo.pdf');
        $b = $this->node('Foo.pdf');
        $literal = $this->node('Foo ('.substr($a->id->toString(), -8).').pdf');
        $segments = $this->createService()->generateSegments([$a, $b, $literal]);
        $this->assertSame('Foo ('.$a->id->toString().').pdf', $segments[$a->id->toString()]);
        $this->assertSame('Foo ('.substr($b->id->toString(), -8).').pdf', $segments[$b->id->toString()]);
        $this->assertSame($literal->name, $segments[$literal->id->toString()]);
    }

    public function testMemberWhoseFullFormEqualsASingleNameIsUnreachableAndLogged(): void
    {
        $service = $this->createService();
        $a = $this->node('Foo.pdf');
        $b = $this->node('Foo.pdf');
        $short = 'Foo ('.substr($a->id->toString(), -8).').pdf';
        $full = 'Foo ('.$a->id->toString().').pdf';
        // names ending in `.pdf` may contain a full uuid, so a sibling can take both forms of `a`
        $takesShort = $this->node($short);
        $takesFull = $this->node($full);
        $segments = $service->generateSegments([$a, $b, $takesShort, $takesFull]);
        $this->assertArrayNotHasKey($a->id->toString(), $segments);
        $this->assertSame($short, $segments[$takesShort->id->toString()]);
        $this->assertSame($full, $segments[$takesFull->id->toString()]);
        $this->assertSame('Foo ('.substr($b->id->toString(), -8).').pdf', $segments[$b->id->toString()]);
        $this->assertLogHappened($this->logger, 'warning', 'unreachable', false);
    }
}
