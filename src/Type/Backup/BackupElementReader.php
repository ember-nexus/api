<?php

declare(strict_types=1);

namespace App\Type\Backup;

use League\Flysystem\FilesystemOperator;

/**
 * Reads the raw JSON objects of a folder of a backup: `.json` files contain one object, `.ndjson` files one per line.
 * Other files are ignored. Only one object at a time is held in memory.
 */
class BackupElementReader
{
    public function __construct(
        private FilesystemOperator $backupStorage,
    ) {
    }

    /**
     * @return iterable<string, string> JSON by location, which is the path of a `.json` file and `<path>:<line>` for a
     *                                  line of a `.ndjson` file
     */
    public function read(string $folder, bool $deep = true): iterable
    {
        foreach ($this->getPaths($folder, $deep) as $path) {
            if (str_ends_with($path, '.json')) {
                yield $path => $this->backupStorage->read($path);
                continue;
            }
            yield from $this->readLines($path);
        }
    }

    /**
     * @return list<string> sorted naturally, so that a backup is always read in the same order
     */
    public function getPaths(string $folder, bool $deep = true): array
    {
        $paths = [];
        foreach ($this->backupStorage->listContents($folder, $deep) as $item) {
            if ($item->isFile() && (str_ends_with($item->path(), '.json') || str_ends_with($item->path(), '.ndjson'))) {
                $paths[] = $item->path();
            }
        }
        // natural order: the number of digits of file names is only an estimate when the backup is written
        usort($paths, strnatcmp(...));

        return $paths;
    }

    /**
     * @return iterable<string, string>
     */
    private function readLines(string $path): iterable
    {
        $stream = $this->backupStorage->readStream($path);
        try {
            $number = 0;
            // fgets() returns false at the end of the stream, which the Safe variant would turn into an exception
            while (false !== ($line = fgets($stream))) {
                ++$number;
                $line = trim($line);
                if ('' !== $line) {
                    yield $path.':'.$number => $line;
                }
            }
        } finally {
            \Safe\fclose($stream);
        }
    }
}
