<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Documentation;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;

use function Safe\file_get_contents;
use function Safe\preg_match;

/**
 * Every command has a docs page (`docs/src/data/commands`) with a recorded help output and example.
 *
 * This is a meta test: it makes no HTTP request and needs no running services.
 */
#[Small]
class CommandDocumentationTest extends TestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /**
     * @return list<string> the files below the folder with the given extension
     */
    private function findFiles(string $folder, string $extension): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::PATH_TO_ROOT.$folder, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function getCommandNames(): array
    {
        $names = [];
        foreach ($this->findFiles('src/Command', 'php') as $file) {
            $relativePath = substr($file, strlen(self::PATH_TO_ROOT.'src/'), -strlen('.php'));
            /** @var class-string $class */
            $class = 'App\\'.str_replace('/', '\\', $relativePath);
            foreach ((new ReflectionClass($class))->getAttributes(AsCommand::class) as $attribute) {
                $names[] = $attribute->newInstance()->name;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @return array<string, array<string, string>> the front matter of the docs pages, by command
     */
    private function getDocumentationPages(): array
    {
        $pages = [];
        foreach ($this->findFiles('docs/src/data/commands', 'mdx') as $file) {
            $this->assertSame(1, preg_match('/\A---\n(.*?)\n---\n/s', file_get_contents($file), $matches), sprintf('%s has no front matter.', $file));
            $frontMatter = [];
            foreach (explode("\n", $matches[1]) as $line) {
                [$key, $value] = explode(':', $line, 2);
                $frontMatter[$key] = trim($value);
            }
            $this->assertArrayHasKey('command', $frontMatter, sprintf('%s names no command.', $file));
            $pages[$frontMatter['command']] = $frontMatter;
        }
        ksort($pages);

        return $pages;
    }

    public function testEveryCommandHasADocumentationPage(): void
    {
        $commands = $this->getCommandNames();
        $this->assertNotEmpty($commands);
        $documented = array_keys($this->getDocumentationPages());

        $this->assertSame([], array_values(array_diff($commands, $documented)), 'Commands without a page in docs/src/data/commands.');
        $this->assertSame([], array_values(array_diff($documented, $commands)), 'Pages of commands which do not exist.');
    }

    public function testEveryDocumentationPageHasRecordedOutputs(): void
    {
        foreach ($this->getDocumentationPages() as $command => $page) {
            foreach (['helpOutput', 'exampleOutput'] as $key) {
                $this->assertArrayHasKey($key, $page, sprintf('The page of %s has no %s.', $command, $key));
                $recording = 'tests/Recordings/commands/assets/'.$page[$key];
                $this->assertFileExists(self::PATH_TO_ROOT.$recording);
                $this->assertNotSame('', trim(file_get_contents(self::PATH_TO_ROOT.$recording)), sprintf('%s is empty.', $recording));
            }
        }
    }
}
