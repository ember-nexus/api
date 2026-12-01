<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\FileHashAlgorithm;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Applies the `files` settings of the schema of an element: files can be disabled for a type, limited in their size,
 * and limited to a list of mime types (`image/png`, or a whole group like `image/*`). The global maximum file size
 * always applies in addition. The rules of the schema are evaluated for every new file, see
 * {@see SchemaRuleService::evaluateFile()}.
 *
 * @psalm-suppress MixedAssignment
 */
class SchemaFileRuleService
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private SchemaRuleService $schemaRuleService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @throws Client400BadContentException
     */
    public function assertFilesEnabled(NodeElementInterface|RelationElementInterface $element): void
    {
        $files = $this->getFileSettings($element);
        if (null !== $files && false === ($files['enabled'] ?? true)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Elements of type '%s' can't have files, files are disabled by its schema.", $this->getTypeName($element)));
        }
    }

    /**
     * @throws Client400BadContentException
     */
    public function assertSizeAllowed(NodeElementInterface|RelationElementInterface $element, int $sizeInBytes): void
    {
        $maxSize = $this->getFileSettings($element)['maxSize'] ?? null;
        if (is_int($maxSize) && $sizeInBytes > $maxSize) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Uploaded file has to be at most %d bytes long for elements of type '%s', got %d.", $maxSize, $this->getTypeName($element), $sizeInBytes));
        }
    }

    /**
     * @throws Client400BadContentException
     */
    public function assertMimeTypeAllowed(NodeElementInterface|RelationElementInterface $element, string $mimeType): void
    {
        $allowed = $this->getFileSettings($element)['mimeTypes'] ?? null;
        if (!is_array($allowed) || [] === $allowed) {
            return;
        }
        $mimeType = strtolower($mimeType);
        /** @psalm-suppress MixedAssignment */
        foreach ($allowed as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            if ($pattern === $mimeType || (str_ends_with($pattern, '/*') && str_starts_with($mimeType, substr($pattern, 0, -1)))) {
                return;
            }
        }
        throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Uploaded file of mime type '%s' is not allowed for elements of type '%s', allowed are: %s.", $mimeType, $this->getTypeName($element), implode(', ', array_filter($allowed, 'is_string'))));
    }

    /**
     * Evaluates the rules of the schema for a new file of the element, before the file is stored.
     *
     * @throws Client400BadContentException
     */
    public function assertRulesAllowFile(NodeElementInterface|RelationElementInterface $element, int $sizeInBytes, string $mimeType, string $extension, string $sha256): void
    {
        $name = $this->getTypeName($element);
        if ('' === $name || in_array($name, BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return;
        }
        $schema = $this->schemaService->getEffective($name);
        if (null === $schema) {
            return;
        }
        $this->schemaRuleService->evaluateFile($schema, $element->getProperties(), [
            'contentLength' => $sizeInBytes,
            'extension' => $extension,
            'mimeType' => $mimeType,
            'hash' => [FileHashAlgorithm::SHA_256->value => $sha256],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getFileSettings(NodeElementInterface|RelationElementInterface $element): ?array
    {
        $name = $this->getTypeName($element);
        if ('' === $name) {
            return null;
        }

        return $this->schemaService->getEffective($name)?->getFiles();
    }

    private function getTypeName(NodeElementInterface|RelationElementInterface $element): string
    {
        return ($element instanceof NodeElementInterface ? $element->getLabel() : $element->getType()) ?? '';
    }
}
