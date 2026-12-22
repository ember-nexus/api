<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

/**
 * One rendition definition. The API only interprets name and size limit, `config` is opaque and meant for workers.
 */
final readonly class RenditionDefinitionConfiguration
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        public string $name,
        public string $description,
        public int $maxSize,
        public array $config = [],
    ) {
    }
}
