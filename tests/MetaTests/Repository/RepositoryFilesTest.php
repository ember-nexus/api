<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Repository;

use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

use function Safe\exec;

/**
 * Catches files which were committed by accident, e.g. the output of a script which was run in the wrong folder.
 * Checks the files which git tracks or would add, ignored files do not count.
 *
 * This is a meta test: it makes no HTTP request and needs no running services.
 */
#[Small]
class RepositoryFilesTest extends TestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** add a file here only if it has to be at the top level */
    private const array TOP_LEVEL_FILES = [
        '.env',
        '.env.test',
        '.gitignore',
        'CHANGELOG.md',
        'CLAUDE.md',
        'LICENSE',
        'README.md',
        'composer.json',
        'composer.lock',
        'symfony.lock',
        'taskfile.yml',
    ];

    /** add a file here only if it has to be empty */
    private const array EMPTY_FILES = [
        // the instance configuration, all defaults
        'config/packages/ember_nexus.yaml',
        'tests/ExampleGenerationControllerWithDefaultConfiguration/Asset/.gitkeep',
    ];

    /**
     * @return list<string> paths relative to the root of the repository
     */
    private function getRepositoryFiles(): array
    {
        /** @var list<string> $output */
        $output = [];
        $exitCode = 0;
        // the folder is mounted into containers, where it can belong to another user
        exec(sprintf('git -c safe.directory=* -C %s ls-files --cached --others --exclude-standard', escapeshellarg(self::PATH_TO_ROOT)), $output, $exitCode);
        $this->assertSame(0, $exitCode, 'Unable to list the files of the repository.');
        // a deleted file is listed until the deletion is staged
        $files = array_values(array_filter($output, static fn (string $file): bool => is_file(self::PATH_TO_ROOT.$file)));
        $this->assertNotEmpty($files);

        return $files;
    }

    public function testThereAreNoUnexpectedTopLevelFiles(): void
    {
        $topLevelFiles = array_filter($this->getRepositoryFiles(), static fn (string $file): bool => !str_contains($file, '/'));

        $this->assertSame([], array_values(array_diff($topLevelFiles, self::TOP_LEVEL_FILES)), 'Unexpected files in the root of the repository.');
    }

    public function testThereAreNoUnexpectedEmptyFiles(): void
    {
        $emptyFiles = array_filter($this->getRepositoryFiles(), static fn (string $file): bool => 0 === filesize(self::PATH_TO_ROOT.$file));

        $this->assertSame([], array_values(array_diff($emptyFiles, self::EMPTY_FILES)), 'Unexpected empty files.');
    }
}
