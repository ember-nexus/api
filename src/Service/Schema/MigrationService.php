<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Helper\MixedHelper;
use App\Service\ElementManager;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\MigrationStatus;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use DateTimeInterface;
use Laudis\Neo4j\Databags\Statement;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Safe\DateTimeImmutable;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Applies the changes of the primary database which the schema of a type needs, see {@see SchemaMigrationPlanner}.
 *
 * Changing a schema never changes the database. Instead, a migration is generated (`pending`), which plans the needed
 * steps. Running it is requested (`queued`) and done in the background by `migration:run`, so requests never wait for
 * the database. Steps which fail are recorded on the migration, they never roll back earlier steps.
 *
 * @psalm-suppress MixedAssignment
 */
class MigrationService
{
    public const int LOCK_TTL_IN_MILLISECONDS = 900_000;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private SchemaService $schemaService,
        private SchemaMigrationPlanner $schemaMigrationPlanner,
        private ElasticsearchMigrationPlanner $elasticsearchMigrationPlanner,
        private MongoMigrationPlanner $mongoMigrationPlanner,
        private SecondaryDatabaseMigrationService $secondaryDatabaseMigrationService,
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private LoggerInterface $logger,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    /**
     * The steps which the schema of the type needs right now.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Client404NotFoundException if there is no such type
     */
    public function plan(string $type): array
    {
        return $this->planSteps($this->schemaService->getStoredOrFail($type));
    }

    /**
     * Neo4j first, then MongoDB, then Elasticsearch; the order of the databases is the order of the steps.
     *
     * @return list<array<string, mixed>>
     */
    private function planSteps(SchemaDefinition $schema): array
    {
        return [
            ...$this->schemaMigrationPlanner->plan($schema, $this->getExistingIndices($schema->getName())),
            ...$this->mongoMigrationPlanner->plan($schema, $this->secondaryDatabaseMigrationService->getMongoCollection($schema->getName())),
            ...$this->elasticsearchMigrationPlanner->plan($schema, $this->secondaryDatabaseMigrationService->getElasticsearchProperties($this->elasticsearchMigrationPlanner->getIndexName($schema))),
        ];
    }

    /**
     * Creates a pending migration for the schema of the type, or returns null if there is nothing to do.
     *
     * @throws Client404NotFoundException
     */
    public function generate(string $type): ?Uuid
    {
        $schema = $this->schemaService->getStoredOrFail($type);
        $steps = $this->planSteps($schema);
        if ([] === $steps) {
            return null;
        }
        $migration = (new NodeElement())->setLabel(BuiltInSchemaProvider::MIGRATION_LABEL)->setId(Uuid::generate());
        $migration->addProperties([
            'schemaName' => $schema->getName(),
            'kind' => $schema->getKind()->value,
            'schemaVersion' => $schema->getVersion(),
            'status' => MigrationStatus::PENDING->value,
            'stepCount' => count($steps),
            '_steps' => array_map(static fn (array $step): array => [...$step, 'status' => 'pending', 'error' => null], $steps),
        ]);
        $this->elementManager->create($migration);
        $this->elementManager->create(
            (new RelationElement())
                ->setId(Uuid::generate())
                ->setType(BuiltInSchemaProvider::HAS_MIGRATIONS_TYPE)
                ->setStart($this->schemaService->getIdOrFail($type))
                ->setEnd($migration->getId())
        );
        $this->elementManager->flush();

        return $migration->getId();
    }

    /**
     * Requests that the migration is run in the background.
     *
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    public function queue(Uuid $id): void
    {
        $migration = $this->getMigrationOrFail($id);
        $status = $this->getStatus($migration);
        if (!$status->canBeQueued()) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be queued.", $status->value));
        }
        $this->update($migration, ['status' => MigrationStatus::QUEUED->value, 'queuedAt' => $this->now(), 'error' => null]);
    }

    /**
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    public function cancel(Uuid $id): void
    {
        $migration = $this->getMigrationOrFail($id);
        $status = $this->getStatus($migration);
        if (!$status->canBeCancelled()) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be cancelled.", $status->value));
        }
        $this->update($migration, ['status' => MigrationStatus::CANCELLED->value, 'finishedAt' => $this->now()]);
    }

    /**
     * Runs the migration now. Only queued migrations are run unless `$force` is set, which also runs pending and failed
     * ones.
     *
     * @return MigrationStatus the status after the run
     *
     * @throws Client404NotFoundException
     * @throws Client409ConflictException if the migration can't be run or is run by somebody else
     */
    public function run(Uuid $id, bool $force = false): MigrationStatus
    {
        $migration = $this->getMigrationOrFail($id);
        $status = $this->getStatus($migration);
        $runnable = MigrationStatus::QUEUED === $status || ($force && $status->canBeQueued());
        if (!$runnable) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be run.", $status->value));
        }

        $key = (string) $this->redisKeyFactory->getMigrationLockRedisKey($id->toString());
        $token = bin2hex(random_bytes(16));
        if (null === $this->redisClient->set($key, $token, 'PX', self::LOCK_TTL_IN_MILLISECONDS, 'NX')) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The migration is currently run by somebody else.');
        }
        try {
            return $this->execute($id);
        } finally {
            if ($this->redisClient->get($key) === $token) {
                $this->redisClient->del([$key]);
            }
        }
    }

    /**
     * Runs all queued migrations, oldest first. Migrations which are `running` without anybody holding their lock
     * were interrupted, e.g. by a crash, and are marked as failed so that they can be queued again.
     *
     * @return array{succeeded: int, failed: int, interrupted: int}
     */
    public function runQueued(?callable $progress = null): array
    {
        $result = ['succeeded' => 0, 'failed' => 0, 'interrupted' => 0];
        foreach ($this->listIdsByStatus(MigrationStatus::RUNNING) as $id) {
            if (null !== $this->redisClient->get((string) $this->redisKeyFactory->getMigrationLockRedisKey($id->toString()))) {
                continue;
            }
            $migration = $this->getMigrationOrFail($id);
            $this->update($migration, ['status' => MigrationStatus::FAILED->value, 'finishedAt' => $this->now(), 'error' => 'The migration was interrupted.']);
            ++$result['interrupted'];
        }
        foreach ($this->listIdsByStatus(MigrationStatus::QUEUED) as $id) {
            try {
                $status = $this->run($id);
            } catch (Client409ConflictException) {
                continue;
            }
            null === $progress || $progress($id, $status);
            MigrationStatus::SUCCEEDED === $status ? ++$result['succeeded'] : ++$result['failed'];
        }

        return $result;
    }

    /**
     * @return array{ids: list<Uuid>, total: int} newest migrations first
     */
    public function listIds(int $page, int $pageSize): array
    {
        $client = $this->cypherEntityManager->getClient();
        $total = $client->runStatement(Statement::create('MATCH (m:Migration) RETURN count(m) AS total'))->first()->get('total');
        $result = $client->runStatement(Statement::create(
            'MATCH (m:Migration) RETURN m.id AS id ORDER BY m.created DESC, m.id ASC SKIP $skip LIMIT $limit',
            ['skip' => max(0, ($page - 1) * $pageSize), 'limit' => $pageSize]
        ));

        return ['ids' => $this->toIds($result), 'total' => is_int($total) ? $total : 0];
    }

    /**
     * @throws Client404NotFoundException
     */
    public function assertMigrationExists(Uuid $id): void
    {
        $this->getMigrationOrFail($id);
    }

    /**
     * @return list<Uuid>
     */
    private function listIdsByStatus(MigrationStatus $status): array
    {
        return $this->toIds($this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (m:Migration {status: $status}) RETURN m.id AS id ORDER BY m.created ASC, m.id ASC',
            ['status' => $status->value]
        )));
    }

    /**
     * @param iterable<mixed> $rows
     *
     * @return list<Uuid>
     */
    private function toIds(iterable $rows): array
    {
        $ids = [];
        /** @var \Laudis\Neo4j\Types\CypherMap<mixed> $row */
        foreach ($rows as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return $ids;
    }

    private function execute(Uuid $id): MigrationStatus
    {
        $migration = $this->getMigrationOrFail($id);
        $steps = $this->getSteps($migration);
        $this->update($migration, ['status' => MigrationStatus::RUNNING->value, 'startedAt' => $this->now(), 'finishedAt' => null, 'error' => null]);

        $client = $this->cypherEntityManager->getClient();
        $error = null;
        foreach ($steps as $index => $step) {
            try {
                if (SchemaMigrationPlanner::TARGET === ($step['target'] ?? SchemaMigrationPlanner::TARGET)) {
                    $client->runStatement(Statement::create(MixedHelper::toString($step['statement'])));
                } else {
                    $this->secondaryDatabaseMigrationService->execute($step);
                }
                $steps[$index]['status'] = 'succeeded';
                $steps[$index]['error'] = null;
            } catch (Throwable $throwable) {
                $steps[$index]['status'] = 'failed';
                $steps[$index]['error'] = $throwable->getMessage();
                $error = sprintf("Step %d ('%s') failed: %s", $index + 1, MixedHelper::toString($step['name']), $throwable->getMessage());
                $this->logger->error('Migration step failed.', ['migration' => $id->toString(), 'step' => $step['name'], 'exception' => $throwable]);
                break;
            }
        }

        $status = null === $error ? MigrationStatus::SUCCEEDED : MigrationStatus::FAILED;
        $this->update($this->getMigrationOrFail($id), [
            'status' => $status->value,
            'finishedAt' => $this->now(),
            'error' => $error,
            '_steps' => $steps,
        ]);

        return $status;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function update(NodeElementInterface $migration, array $properties): void
    {
        $migration->addProperties($properties);
        $this->elementManager->merge($migration);
        $this->elementManager->flush();
    }

    private function getMigrationOrFail(Uuid $id): NodeElementInterface
    {
        $element = $this->elementManager->getElement($id);
        if (!($element instanceof NodeElementInterface) || BuiltInSchemaProvider::MIGRATION_LABEL !== $element->getLabel()) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $element;
    }

    private function getStatus(NodeElementInterface $migration): MigrationStatus
    {
        $status = $migration->hasProperty('status') ? $migration->getProperty('status') : null;

        return is_string($status) ? (MigrationStatus::tryFrom($status) ?? MigrationStatus::FAILED) : MigrationStatus::FAILED;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getSteps(NodeElementInterface $migration): array
    {
        if (!$migration->hasProperty('_steps')) {
            return [];
        }
        $steps = json_decode(json_encode($migration->getProperty('_steps'), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        /** @var list<array<string, mixed>> $list */
        $list = is_array($steps) ? array_values($steps) : [];

        return $list;
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
    }

    /**
     * @return list<array{name: string, labelsOrTypes: list<string>}>
     */
    private function getExistingIndices(string $type): array
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'SHOW INDEXES YIELD name, labelsOrTypes WHERE name STARTS WITH $prefix AND $type IN labelsOrTypes RETURN name, labelsOrTypes',
            ['prefix' => SchemaMigrationPlanner::INDEX_PREFIX, 'type' => $type]
        ));
        $indices = [];
        foreach ($result as $row) {
            $labelsOrTypes = $row->get('labelsOrTypes');
            $indices[] = [
                'name' => MixedHelper::toString($row->get('name')),
                'labelsOrTypes' => array_values(array_map(static fn (mixed $label): string => MixedHelper::toString($label), is_iterable($labelsOrTypes) ? [...$labelsOrTypes] : [])),
            ];
        }

        return $indices;
    }
}
