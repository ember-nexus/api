<?php

declare(strict_types=1);

namespace App\Type\Backup;

use App\Helper\Regex;
use League\Flysystem\FilesystemOperator;

/**
 * Writes elements into `<folder>/<type>/000.ndjson`, `001.ndjson` and so on, grouped by their type. A file is closed
 * after {@see NdjsonWriter::LINES_PER_FILE} elements or {@see NdjsonWriter::BYTES_PER_FILE} bytes, whichever is hit
 * first. Up to {@see NdjsonWriter::MEMORY_BYTES} of the open file of a type are held in memory, the rest in a
 * temporary file.
 *
 * The number of digits of the file names follows the expected element count of the type, at least
 * {@see NdjsonWriter::MIN_DIGITS}. It is only an estimate (the graph may change while a backup is written, and big
 * elements end files early), so readers must sort the files naturally.
 */
class NdjsonWriter
{
    public const int LINES_PER_FILE = 500;
    public const int BYTES_PER_FILE = 536_870_912;
    public const int MIN_DIGITS = 3;
    public const int MEMORY_BYTES = 33_554_432;

    /** Folder of the elements whose type can't be used as folder name; loading only reads the type of the element. */
    private const string FALLBACK_FOLDER = '_other';

    /** @var array<string, resource> files which are not written yet, by type folder */
    private array $streams = [];

    /** @var array<string, int> number of lines in the streams, by type folder */
    private array $lines = [];

    /** @var array<string, int> bytes in the streams, by type folder */
    private array $bytes = [];

    /** @var array<string, int> number of files written, by type folder */
    private array $files = [];

    /** @var array<string, int> digits of the file names, by type folder */
    private array $digits = [];

    public function __construct(
        private FilesystemOperator $backupStorage,
        private string $folder,
        private int $bytesPerFile = self::BYTES_PER_FILE,
    ) {
    }

    /**
     * Optional, must be called before the first element of the type: sets the width of the file numbers.
     */
    public function expectElements(string $type, int $count): void
    {
        $lastFile = max(0, intdiv(max(0, $count) + self::LINES_PER_FILE - 1, self::LINES_PER_FILE) - 1);
        $folder = $this->getTypeFolder($type);
        $this->digits[$folder] = max($this->digits[$folder] ?? 0, self::MIN_DIGITS, strlen((string) $lastFile));
    }

    /**
     * @param string $json the element as JSON without line breaks
     */
    public function add(string $type, string $json): void
    {
        $typeFolder = $this->getTypeFolder($type);
        $size = strlen($json) + 1;
        if (isset($this->streams[$typeFolder]) && $this->bytes[$typeFolder] + $size > $this->bytesPerFile) {
            $this->write($typeFolder);
        }
        if (!isset($this->streams[$typeFolder])) {
            // stays in memory up to MEMORY_BYTES, the rest goes to a temporary file: a file of 512 MiB must not need
            // that much memory
            $this->streams[$typeFolder] = \Safe\fopen(sprintf('php://temp/maxmemory:%d', self::MEMORY_BYTES), 'w+');
            $this->lines[$typeFolder] = 0;
            $this->bytes[$typeFolder] = 0;
        }
        \Safe\fwrite($this->streams[$typeFolder], $json."\n");
        $this->bytes[$typeFolder] += $size;
        if (++$this->lines[$typeFolder] >= self::LINES_PER_FILE) {
            $this->write($typeFolder);
        }
    }

    private function getTypeFolder(string $type): string
    {
        return 1 === \Safe\preg_match(Regex::TYPE, $type) ? $type : self::FALLBACK_FOLDER;
    }

    public function finish(): void
    {
        foreach (array_keys($this->streams) as $typeFolder) {
            $this->write($typeFolder);
        }
    }

    private function write(string $typeFolder): void
    {
        $stream = $this->streams[$typeFolder] ?? null;
        if (null === $stream) {
            return;
        }
        $number = $this->files[$typeFolder] ?? 0;
        try {
            \Safe\rewind($stream);
            $this->backupStorage->writeStream(
                sprintf('%s/%s/%s.ndjson', $this->folder, $typeFolder, str_pad((string) $number, $this->digits[$typeFolder] ?? self::MIN_DIGITS, '0', STR_PAD_LEFT)),
                $stream
            );
        } finally {
            \Safe\fclose($stream);
        }
        $this->files[$typeFolder] = $number + 1;
        unset($this->streams[$typeFolder], $this->lines[$typeFolder], $this->bytes[$typeFolder]);
    }
}
