<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

use InvalidArgumentException;

use function Safe\preg_match;

/**
 * Settings and definitions of renditions, the configuration key `renditions`.
 */
final readonly class RenditionsConfiguration
{
    public const int MAX_SIZE_LIMIT = 104857600;
    public const int MAX_NAME_LENGTH = 64;
    public const string NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]*$/';

    /**
     * Same shapes as the element id routes: base62sort, hex with dashes and hex without dashes.
     */
    private const string ELEMENT_ID_PATTERN = '/^(?:[0-9A-Za-z]{37}|[0-9a-fA-F]{8}\-[0-9a-fA-F]{8}\-[0-9a-fA-F]{4}\-[0-9a-fA-F]{4}\-[0-9a-fA-F]{4}\-[0-9a-fA-F]{12}\-[0-9a-fA-F]{14}|[0-9a-fA-F]{54})$/';

    public const array DEFAULT_DEFINITIONS = [
        'thumbnail' => [
            'description' => 'Square preview image of the file, 384 x 384 px, WebP',
            'maxSize' => 1048576,
            'config' => ['width' => 384, 'height' => 384, 'format' => 'webp', 'stripMetadata' => true, 'fit' => 'cover'],
        ],
        'thumbnail-small' => [
            'description' => 'Small square preview image of the file, 128 x 128 px, WebP',
            'maxSize' => 262144,
            'config' => ['width' => 128, 'height' => 128, 'format' => 'webp', 'stripMetadata' => true, 'fit' => 'cover'],
        ],
    ];

    /**
     * @param array<string, RenditionDefinitionConfiguration> $definitions by name
     */
    public function __construct(
        public int $retryAfterInSeconds = 360,
        public array $definitions = [],
    ) {
    }

    public static function isValidName(string $name): bool
    {
        return strlen($name) <= self::MAX_NAME_LENGTH
            && 1 === preg_match(self::NAME_PATTERN, $name)
            && 1 !== preg_match(self::ELEMENT_ID_PATTERN, $name);
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertValidName(string $name): void
    {
        if (!self::isValidName($name)) {
            throw new InvalidArgumentException(sprintf("Invalid rendition name '%s': it must match [a-z0-9][a-z0-9._-]*, have at most %d characters and must not be a valid element id.", $name, self::MAX_NAME_LENGTH));
        }
    }

    public function getDefinition(string $name): ?RenditionDefinitionConfiguration
    {
        return $this->definitions[$name] ?? null;
    }
}
