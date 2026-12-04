<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\TestConfiguration;

use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;

use function Safe\file_get_contents;

/**
 * The command example generation lists its test files explicitly, in two parts which run in parallel in CI (see
 * `tests/phpunit.example-generation-command.xml.dist`). A test file missing there would silently never run.
 *
 * This is a meta test: it makes no HTTP request and needs no running services.
 */
#[Small]
class ExampleGenerationCommandPartsTest extends TestCase
{
    private const string PATH_TO_TESTS = __DIR__.'/../../';
    private const string CONFIGURATION = 'phpunit.example-generation-command.xml.dist';
    private const string TEST_DIRECTORY = 'ExampleGenerationCommand';

    public function testEveryTestFileIsListedInExactlyOnePart(): void
    {
        $configuration = new SimpleXMLElement(file_get_contents(self::PATH_TO_TESTS.self::CONFIGURATION));
        $listedFiles = [];
        foreach ($configuration->testsuites->testsuite as $testsuite) {
            foreach ($testsuite->file as $file) {
                $listedFiles[] = (string) $file;
            }
        }

        $testFiles = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::PATH_TO_TESTS.self::TEST_DIRECTORY));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $testFiles[] = substr($file->getPathname(), strlen(self::PATH_TO_TESTS));
            }
        }

        sort($testFiles);
        $sortedListedFiles = $listedFiles;
        sort($sortedListedFiles);
        $this->assertSame(
            $testFiles,
            $sortedListedFiles,
            sprintf('Every test file in tests/%s has to be listed exactly once in tests/%s.', self::TEST_DIRECTORY, self::CONFIGURATION)
        );
    }
}
