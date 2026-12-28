<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Factory\Exception\Client404NotFoundExceptionFactory;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\RenditionDefinitionConfiguration;
use EmberNexusBundle\Service\RenditionsConfiguration;
use stdClass;

/**
 * The rendition definitions of the configuration. They are read only, changing them requires a restart.
 */
class RenditionDefinitionService
{
    /**
     * The global upload limit and 100 MB are the hard caps of a rendition.
     */
    public const int HARD_MAX_SIZE = RenditionsConfiguration::MAX_SIZE_LIMIT;

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    public function exists(string $name): bool
    {
        return null !== $this->emberNexusConfiguration->getRenditions()->getDefinition($name);
    }

    public function find(string $name): ?RenditionDefinitionConfiguration
    {
        return $this->emberNexusConfiguration->getRenditions()->getDefinition($name);
    }

    public function getOrFail(string $name): RenditionDefinitionConfiguration
    {
        return $this->find($name) ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
    }

    /**
     * Ordered by name.
     *
     * @return array{total: int, definitions: list<RenditionDefinitionConfiguration>}
     */
    public function list(int $page, int $pageSize): array
    {
        $definitions = $this->emberNexusConfiguration->getRenditions()->definitions;
        ksort($definitions, SORT_STRING);
        $definitions = array_values($definitions);

        return [
            'total' => count($definitions),
            'definitions' => array_slice($definitions, max(0, $page - 1) * $pageSize, $pageSize),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponseArray(RenditionDefinitionConfiguration $definition): array
    {
        return [
            'type' => '_RenditionDefinition',
            'name' => $definition->name,
            'description' => $definition->description,
            'maxSize' => $definition->maxSize,
            'config' => [] === $definition->config ? new stdClass() : $definition->config,
        ];
    }

    public function getRetryAfterInSeconds(): int
    {
        return $this->emberNexusConfiguration->getRenditions()->retryAfterInSeconds;
    }
}
