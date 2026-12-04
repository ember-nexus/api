<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use MongoDB\Model\CollectionInfo;
use RuntimeException;
use stdClass;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * Reads the state of MongoDB which {@see MongoMigrationPlanner} plans against, and executes its steps.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArrayAccess
 */
class MongoMigrationService
{
    public function __construct(
        private MongoEntityManager $mongoEntityManager,
    ) {
    }

    /**
     * @param string|null $property only documents which contain the top-level property, null for any document
     */
    public function hasDocuments(string $collection, ?string $property): bool
    {
        $filter = null === $property ? [] : [$property => ['$exists' => true]];

        return $this->mongoEntityManager->getClient()
            ->selectCollection((string) $this->mongoEntityManager->getDatabase(), $collection)
            ->countDocuments($filter, ['limit' => 1]) > 0;
    }

    /**
     * @return array{validator: array<string, mixed>|null, indexes: list<array{name: string, key: array<string, mixed>}>}|null null if the collection does not exist
     */
    public function getMongoCollection(string $collection): ?array
    {
        $database = $this->mongoEntityManager->getClient()->selectDatabase((string) $this->mongoEntityManager->getDatabase());
        /** @var CollectionInfo $info */
        foreach ($database->listCollections(['filter' => ['name' => $collection]]) as $info) {
            $options = $info->getOptions();
            $validator = $options['validator'] ?? null;
            $decoded = null === $validator ? null : json_decode(json_encode($validator, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed>|null $result */
            $result = is_array($decoded) ? $decoded : null;

            $indexes = [];
            foreach ($database->selectCollection($collection)->listIndexes() as $index) {
                /** @var array<string, mixed> $key */
                $key = json_decode(json_encode($index->getKey(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                if (array_key_exists('_fts', $key) && $index->offsetExists('weights')) {
                    // text indices report an internal key, their properties are the keys of the weights
                    /** @var array<string, mixed> $weights */
                    $weights = json_decode(json_encode($index['weights'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                    $key = array_fill_keys(array_keys($weights), 'text');
                    ksort($key);
                }
                $indexes[] = ['name' => $index->getName(), 'key' => $key];
            }

            return ['validator' => $result, 'indexes' => $indexes];
        }

        return null;
    }

    /**
     * Executes a step of {@see MongoMigrationPlanner}.
     *
     * @param array<string, mixed> $step
     *
     * @throws RuntimeException if the step fails
     */
    public function execute(array $step): void
    {
        $request = $step['statement'] ?? null;
        if (is_string($request)) {
            // steps which were stored before statements became JSON objects
            $request = JsonObjectHelper::decode($request, 0);
        }
        if ($request instanceof stdClass) {
            $request = get_object_vars($request);
        }
        if (!is_array($request) || [] === $request) {
            throw new RuntimeException('The step has no statement, generate a new migration.');
        }
        $this->executeRequest($request);
    }

    /**
     * @param array<array-key, mixed> $request
     */
    private function executeRequest(array $request): void
    {
        $database = $this->mongoEntityManager->getClient()->selectDatabase((string) $this->mongoEntityManager->getDatabase());
        $collection = MixedHelper::toString($request['collection']);
        $validator = $request['validator'] ?? null;
        $options = ['validationLevel' => 'moderate', 'validationAction' => 'error'];
        switch ($request['operation'] ?? null) {
            case 'create':
                $database->createCollection($collection, ['validator' => $validator, ...$options]);
                break;
            case 'update':
                $database->command(['collMod' => $collection, 'validator' => $validator, ...$options]);
                break;
            case 'remove':
                $database->command(['collMod' => $collection, 'validator' => (object) []]);
                break;
            case 'create-index':
                /** @var array<string, mixed> $key */
                $key = is_array($request['key'] ?? null) ? $request['key'] : [];
                $database->selectCollection($collection)->createIndex($key, ['name' => MixedHelper::toString($request['name'])]);
                break;
            case 'drop-index':
                $database->selectCollection($collection)->dropIndex(MixedHelper::toString($request['name']));
                break;
            default:
                throw new RuntimeException('Unknown MongoDB operation.');
        }
    }
}
