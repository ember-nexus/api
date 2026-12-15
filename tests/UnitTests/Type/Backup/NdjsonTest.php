<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Backup;

use App\Type\Backup\BackupElementReader;
use App\Type\Backup\NdjsonWriter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(BackupElementReader::class)]
#[CoversClass(NdjsonWriter::class)]
class NdjsonTest extends TestCase
{
    private string $storageRoot;
    private Filesystem $storage;

    protected function setUp(): void
    {
        $this->storageRoot = sys_get_temp_dir().'/ndjson-test-'.bin2hex(random_bytes(6));
        $this->storage = new Filesystem(new LocalFilesystemAdapter($this->storageRoot));
    }

    /**
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    protected function tearDown(): void
    {
        $this->storage->deleteDirectory('');
        @rmdir($this->storageRoot);
    }

    public function testWriterSplitsFilesByTypeAndSize(): void
    {
        $writer = new NdjsonWriter($this->storage, 'node');
        for ($i = 0; $i <= NdjsonWriter::LINES_PER_FILE; ++$i) {
            $writer->add('Tag', sprintf('{"i":%d}', $i));
        }
        $writer->add('../evil', '{}');
        $writer->finish();

        $this->assertSame(NdjsonWriter::LINES_PER_FILE, substr_count($this->storage->read('node/Tag/000.ndjson'), "\n"));
        $this->assertSame(sprintf("{\"i\":%d}\n", NdjsonWriter::LINES_PER_FILE), $this->storage->read('node/Tag/001.ndjson'));
        $this->assertSame("{}\n", $this->storage->read('node/_other/000.ndjson'));
    }

    public function testWriterClosesFilesAtTheByteLimitAndWidensNamesByExpectedCount(): void
    {
        $writer = new NdjsonWriter($this->storage, 'node', 27);
        $writer->expectElements('Big', 500 * 1001);
        foreach (['{"a":"1234567"}', '{"a":"1234567"}', '{"a":"1"}'] as $json) {
            $writer->add('Big', $json);
        }
        $writer->finish();

        $this->assertSame("{\"a\":\"1234567\"}\n", $this->storage->read('node/Big/0000.ndjson'));
        $this->assertSame("{\"a\":\"1234567\"}\n{\"a\":\"1\"}\n", $this->storage->read('node/Big/0001.ndjson'));
    }

    public function testReaderSortsFilesNaturally(): void
    {
        foreach (['99', '100', '9'] as $name) {
            $this->storage->write(sprintf('node/T/%s.ndjson', $name), sprintf('{"n":%s}', $name));
        }

        $this->assertSame(['node/T/9.ndjson', 'node/T/99.ndjson', 'node/T/100.ndjson'], (new BackupElementReader($this->storage))->getPaths('node'));
    }

    public function testReaderReadsBothFormatsInOrderAndIgnoresOtherFiles(): void
    {
        $this->storage->write('node/b/000.ndjson', "{\"a\":1}\r\n\n{\"a\":2}");
        $this->storage->write('node/a.json', "{\n\"a\": 0\n}");
        $this->storage->write('node/.gitignore', '*');

        $this->assertSame(
            [
                'node/a.json' => "{\n\"a\": 0\n}",
                'node/b/000.ndjson:1' => '{"a":1}',
                'node/b/000.ndjson:3' => '{"a":2}',
            ],
            iterator_to_array((new BackupElementReader($this->storage))->read('node'))
        );
        $this->assertSame(['node/a.json'], (new BackupElementReader($this->storage))->getPaths('node', false));
    }
}
