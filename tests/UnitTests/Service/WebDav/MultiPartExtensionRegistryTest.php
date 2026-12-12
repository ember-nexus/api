<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\MultiPartExtensionCompiler;
use App\Service\WebDav\MultiPartExtensionRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Safe\Exceptions\FilesystemException;

#[Small]
#[CoversClass(MultiPartExtensionRegistry::class)]
#[CoversClass(MultiPartExtensionCompiler::class)]
class MultiPartExtensionRegistryTest extends TestCase
{
    public function testCompileIgnoresCommentsAndBlankLinesAndLowercasesEntries(): void
    {
        $table = MultiPartExtensionCompiler::compile("# comment\n\n  tar.GZ \r\nd.ts\nfoo.bar.baz\n");
        $this->assertSame(['maxParts' => 3, 'extensions' => ['d.ts' => true, 'foo.bar.baz' => true, 'tar.gz' => true]], $table);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEntryProvider(): iterable
    {
        yield 'single part' => ['gz'];
        yield 'leading dot' => ['.tar.gz'];
        yield 'trailing dot' => ['tar.gz.'];
        yield 'empty part' => ['tar..gz'];
        yield 'slash' => ['a/b.c'];
    }

    #[DataProvider('invalidEntryProvider')]
    public function testCompileRejectsInvalidEntries(string $entry): void
    {
        $this->expectException(InvalidArgumentException::class);
        MultiPartExtensionCompiler::compile($entry);
    }

    public function testShippedListIsValidAndHasOnlyMultiPartEntries(): void
    {
        $table = MultiPartExtensionCompiler::compileFile(dirname(__DIR__, 4).'/'.MultiPartExtensionCompiler::SOURCE_FILE);
        $this->assertArrayHasKey('tar.gz', $table['extensions']);
        $this->assertArrayHasKey('module.bazel', $table['extensions']);
        $this->assertArrayHasKey('7z.001', $table['extensions']);
        $this->assertSame($table, MultiPartExtensionCompiler::load());
    }

    /**
     * @SuppressWarnings("PHPMD.ErrorControlOperator")
     */
    public function testMissingSourceFileThrows(): void
    {
        $this->expectException(FilesystemException::class);
        // the warning of file_get_contents is converted into the exception by thecodingmachine/safe
        @MultiPartExtensionCompiler::compileFile('/does/not/exist.txt');
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function findProvider(): iterable
    {
        yield 'simple' => ['a.tar.gz', 'tar.gz'];
        yield 'casing is kept' => ['a.TAR.Gz', 'TAR.Gz'];
        yield 'name is only the extension' => ['.tar.gz', 'tar.gz'];
        yield 'dots in the base' => ['my.archive.v2.tar.xz', 'tar.xz'];
        yield 'three parts win over two' => ['x.a.b.c', 'a.b.c'];
        yield 'two parts when the third does not match' => ['x.y.a.b', 'a.b'];
        yield 'single part is not known' => ['a.gz', null];
        yield 'no dot' => ['tar', null];
        yield 'extension without leading dot' => ['tar.gz', null];
        yield 'unknown' => ['a.foo.bar', null];
        yield 'suffix of a longer last part' => ['a.xtar.gz', null];
        yield 'from the list: module bazel' => ['x.MODULE.bazel', 'MODULE.bazel'];
        yield 'from the list: sf3' => ['a.log.sf3', 'log.sf3'];
        yield 'from the list: hyphen' => ['disk.raw-disk-image.xz', 'raw-disk-image.xz'];
        yield 'empty' => ['', null];
    }

    #[DataProvider('findProvider')]
    public function testFindExtension(string $name, ?string $expected): void
    {
        $registry = new MultiPartExtensionRegistry(MultiPartExtensionCompiler::compile("a.b.c\na.b\ntar.gz\ntar.xz\nlog.sf3\nMODULE.bazel\nraw-disk-image.xz\n"));
        $this->assertSame($expected, $registry->findExtension($name));
    }

    public function testDefaultRegistryUsesTheShippedList(): void
    {
        $registry = new MultiPartExtensionRegistry();
        $this->assertSame('tar.gz', $registry->findExtension('a.tar.gz'));
        $this->assertSame('d.ts', $registry->findExtension('index.d.ts'));
        $this->assertSame('blade.php', $registry->findExtension('home.blade.php'));
    }
}
