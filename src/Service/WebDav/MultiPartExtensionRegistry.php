<?php

declare(strict_types=1);

namespace App\Service\WebDav;

/**
 * Finds the multi part extension (`tar.gz`) at the end of a file name.
 */
class MultiPartExtensionRegistry
{
    /**
     * @var array{maxParts: int, extensions: array<string, true>}
     */
    private array $table;

    /**
     * @param array{maxParts: int, extensions: array<string, true>}|null $table the compiled table, defaults to the one of
     *                                                                          the configuration file
     */
    public function __construct(?array $table = null)
    {
        $this->table = $table ?? MultiPartExtensionCompiler::load();
    }

    /**
     * The longest known multi part extension of the name, in the casing of the name, or null. The dot in front of the
     * extension is not part of the result; the name may consist of the extension only (`.tar.gz`).
     */
    public function findExtension(string $name): ?string
    {
        $lowerName = strtolower($name);
        $head = $lowerName;
        $partStarts = [];
        // walk the dots from the right, a suffix with k parts starts behind the k-th dot
        for ($parts = 1; $parts <= $this->table['maxParts']; ++$parts) {
            $dot = strrpos($head, '.');
            if (false === $dot) {
                break;
            }
            $partStarts[$parts] = $dot + 1;
            $head = substr($head, 0, $dot);
        }
        for ($parts = count($partStarts); $parts >= 2; --$parts) {
            if (isset($this->table['extensions'][substr($lowerName, $partStarts[$parts])])) {
                return substr($name, $partStarts[$parts]);
            }
        }

        return null;
    }
}
