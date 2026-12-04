<?php

declare(strict_types=1);

namespace App\Service\Placement;

use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use App\Type\Schema\StorageLayout;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the {@see StorageLayout} of a type. Where the properties of a type are stored never changes once its schema
 * exists, so layouts are kept for the rest of the process, layouts of types without a schema are not.
 */
class StorageLayoutService implements ResetInterface
{
    /**
     * @var array<string, StorageLayout>
     */
    private array $layouts = [];

    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
    ) {
    }

    public function reset(): void
    {
        $this->layouts = [];
    }

    public function getLayout(string $typeName): StorageLayout
    {
        if (array_key_exists($typeName, $this->layouts)) {
            return $this->layouts[$typeName];
        }
        if (in_array($typeName, BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return $this->layouts[$typeName] = new StorageLayout();
        }
        $schema = $this->schemaService->getEffective($typeName);
        $layout = StorageLayout::fromSchema($schema, $this->schemaService->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)?->getPlacement());

        // a type without schema, e.g. the first element of a type, already follows the placement of the `default` schema
        if (null === $schema) {
            return $layout;
        }

        return $this->layouts[$typeName] = $layout;
    }
}
