<?php

declare(strict_types=1);

namespace App\Type\Backup;

use App\Service\StorageService;
use App\Type\Uuid;
use League\Flysystem\FilesystemOperator;
use LogicException;
use stdClass;

/**
 * Converts the nodes or relations of a backup between the formats of {@see BackupFormat}, without changing them. Both
 * folders may be the same, then the converted files replace the original ones.
 */
class BackupFormatConverter
{
    public function __construct(
        private FilesystemOperator $backupStorage,
        private StorageService $storageService,
    ) {
    }

    /**
     * Files which are in the requested format already are copied as they are. Files which don't contain an element are
     * copied as well, loading the backup reports them.
     *
     * @return int number of converted elements
     */
    public function convert(string $sourceFolder, string $targetFolder, BackupFormat $format): int
    {
        return BackupFormat::NDJSON === $format
            ? $this->convertToNdjson($sourceFolder, $targetFolder)
            : $this->convertToJson($sourceFolder, $targetFolder);
    }

    private function convertToNdjson(string $sourceFolder, string $targetFolder): int
    {
        $reader = new BackupElementReader($this->backupStorage);
        /** @var array<string, array<string, string>> $paths path by id, by type */
        $paths = [];
        foreach ($reader->getPaths($sourceFolder) as $path) {
            $element = str_ends_with($path, '.json') ? $this->decode($this->backupStorage->read($path)) : null;
            $type = $element->type ?? null;
            $id = $element->id ?? null;
            if (!is_string($type) || !is_string($id)) {
                $this->copy($path, $sourceFolder, $targetFolder);
                continue;
            }
            $paths[$type][$id] = $path;
        }
        ksort($paths, SORT_STRING);
        $writer = new NdjsonWriter($this->backupStorage, $targetFolder);
        $count = 0;
        foreach ($paths as $type => $pathsById) {
            ksort($pathsById, SORT_STRING);
            foreach ($pathsById as $path) {
                $writer->add($type, $this->encode($this->decode($this->backupStorage->read($path))));
                if ($sourceFolder === $targetFolder) {
                    $this->backupStorage->delete($path);
                }
                ++$count;
            }
        }
        $writer->finish();

        return $count;
    }

    private function convertToJson(string $sourceFolder, string $targetFolder): int
    {
        $reader = new BackupElementReader($this->backupStorage);
        $paths = $reader->getPaths($sourceFolder);
        $count = 0;
        foreach ($paths as $path) {
            $count += str_ends_with($path, '.ndjson') ? substr_count($this->backupStorage->read($path), "\n") : 1;
        }
        // same nesting depth as backup:create
        $levels = max(0, (int) ceil(log(max(1, $count), 256)) - 1);
        $converted = 0;
        foreach ($paths as $path) {
            if (!str_ends_with($path, '.ndjson')) {
                $this->copy($path, $sourceFolder, $targetFolder);
                continue;
            }
            foreach (explode("\n", $this->backupStorage->read($path)) as $number => $line) {
                if ('' === trim($line)) {
                    continue;
                }
                $element = $this->decode($line);
                $id = $element->id ?? null;
                if (!is_string($id) || !Uuid::isValid($id)) {
                    throw new LogicException(sprintf("Line %d of '%s' is not an element with a valid id", $number + 1, $path));
                }
                $this->backupStorage->write(
                    sprintf('%s/%s.json', $targetFolder, $this->storageService->uuidToNestedFolderStructure(Uuid::fromString($id), $levels)),
                    $this->encode($element, true)
                );
                ++$converted;
            }
            if ($sourceFolder === $targetFolder) {
                $this->backupStorage->delete($path);
            }
        }

        return $converted;
    }

    private function copy(string $path, string $sourceFolder, string $targetFolder): void
    {
        if ($sourceFolder === $targetFolder) {
            return;
        }
        $this->backupStorage->copy($path, $targetFolder.substr($path, strlen($sourceFolder)));
    }

    /**
     * Objects are decoded as objects, so that empty objects stay objects.
     */
    private function decode(string $json): ?stdClass
    {
        try {
            /** @psalm-suppress MixedAssignment */
            $element = \Safe\json_decode($json, false);
        } catch (\Safe\Exceptions\JsonException) {
            return null;
        }

        return $element instanceof stdClass ? $element : null;
    }

    private function encode(?stdClass $element, bool $pretty = false): string
    {
        return \Safe\json_encode($element, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | ($pretty ? JSON_PRETTY_PRINT : 0));
    }
}
