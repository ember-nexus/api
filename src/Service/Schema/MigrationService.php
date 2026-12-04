<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\NodeElementInterface;
use App\Contract\SchemaBackendInterface;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use App\Service\ElementManager;
use App\Service\QueueService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RabbitMQQueueType;
use App\Type\RelationElement;
use App\Type\Schema\MigrationStatus;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use DateTimeInterface;
use Laudis\Neo4j\Databags\Statement;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Safe\DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Applies the changes of the primary database which the schema of a type needs, see {@see Neo4jMigrationPlanner}, {@see MongoMigrationPlanner} and {@see ElasticsearchMigrationPlanner}.
 *
 * Changing a schema only applies its additive steps right away (see SchemaImmediateApplyService). For everything else a
 * migration is generated (`pending`), which plans the needed steps. Running it is requested (`queued`) and done in the
 * background by `migration:run`, so requests never wait for the database. Steps which fail are recorded on the migration, they never roll back earlier steps.
 *
 * @psalm-suppress MixedAssignment
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class MigrationService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private SchemaService $schemaService,
        /** @var iterable<SchemaBackendInterface> $schemaBackends ordered by priority, which is the order of the steps */
        #[AutowireIterator(SchemaBackendInterface::TAG)]
        private iterable $schemaBackends,
        private MigrationLockService $migrationLockService,
        private TypeWriteLockService $typeWriteLockService,
        private QueueService $queueService,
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
        return $this->planSteps($this->schemaService->getStoredOrFail($type, create: false));
    }

    /**
     * The steps of {@see self::plan()} the way a migration which is created now stores and shows them, so with the
     * state of every step.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Client404NotFoundException if there is no such type
     */
    public function planAsMigrationSteps(string $type): array
    {
        return $this->toMigrationSteps($this->plan($type));
    }

    /**
     * The steps of {@see self::plan()} for a preview: like a migration stores them, with `statement` and `blocking`, but
     * without `status` and `error`, which only a run gives a meaning.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Client404NotFoundException if there is no such type
     */
    public function planAsPreviewSteps(string $type): array
    {
        return array_map(static fn (array $step): array => array_diff_key($step, ['status' => true, 'error' => true]), $this->planAsMigrationSteps($type));
    }

    /**
     * @param list<array<string, mixed>> $steps
     *
     * @return list<array<string, mixed>>
     */
    private function toMigrationSteps(array $steps): array
    {
        // flags are always stated, so the plan shows what is not set as well
        return array_map(static fn (array $step): array => [...$step, 'blocking' => true === ($step['blocking'] ?? false), 'status' => 'pending', 'error' => null], $steps);
    }

    /**
     * Removes the statements of the steps, e.g. for backups: statements are generated for the current state of the
     * schema and the databases, an old one must never be run.
     *
     * @param array<array-key, mixed> $steps
     *
     * @return list<array<string, mixed>>
     */
    public static function withoutStatements(array $steps): array
    {
        $result = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }
            unset($step['statement']);
            /** @var array<string, mixed> $step */
            $result[] = $step;
        }

        return $result;
    }

    /**
     * The steps are ordered by the priority of the backends, Neo4j first, then MongoDB, then Elasticsearch. Within the
     * steps of one backend, blocking steps, which fail whatever is done before them, come first: a backend whose step
     * fails has not changed anything yet. Blocking steps of one backend don't hold back the backends before it, e.g. an
     * incompatible mapping of the secondary Elasticsearch does not stop the indices of Neo4j and MongoDB.
     *
     * @return list<array<string, mixed>>
     */
    private function planSteps(SchemaDefinition $schema): array
    {
        $steps = [];
        if (ElementKind::DEFAULT === $schema->getKind()) {
            // the default schema only holds settings, it has no element which a database would store
            return $steps;
        }
        foreach ($this->schemaBackends as $backend) {
            $backendSteps = $backend->plan($schema);
            array_push(
                $steps,
                ...array_values(array_filter($backendSteps, static fn (array $step): bool => true === ($step['blocking'] ?? false))),
                ...array_values(array_filter($backendSteps, static fn (array $step): bool => true !== ($step['blocking'] ?? false))),
            );
        }

        return $steps;
    }

    /**
     * Creates a pending migration for the schema of the type, or returns null if there is nothing to do. Older pending
     * and failed migrations of the schema are cancelled.
     *
     * @param list<array<string, mixed>>|null $steps the result of {@see self::plan()} if it was calculated already
     *
     * @throws Client404NotFoundException
     */
    public function generate(string $type, ?array $steps = null): ?Uuid
    {
        $schema = $this->schemaService->getStoredOrFail($type);
        $steps ??= $this->planSteps($schema);
        if ([] === $steps) {
            return null;
        }
        $this->cancelOutdatedMigrations($type);
        $migration = (new NodeElement())->setLabel(BuiltInSchemaProvider::MIGRATION_LABEL)->setId(Uuid::generate());
        $migration->addProperties([
            'schemaName' => $schema->getName(),
            'kind' => $schema->getKind()->value,
            'schemaVersion' => $schema->getVersion(),
            'status' => MigrationStatus::PENDING->value,
            'stepCount' => count($steps),
            '_steps' => $this->toMigrationSteps($steps),
        ]);
        $this->elementManager->create($migration);
        $this->elementManager->create(
            (new RelationElement())
                ->setId(Uuid::generate())
                ->setType(BuiltInSchemaProvider::HAS_MIGRATION_TYPE)
                ->setStart($this->schemaService->getIdOrFail($type))
                ->setEnd($migration->getId())
        );
        $this->elementManager->flush();

        return $migration->getId();
    }

    /**
     * Prepares the migrations of a loaded backup, which stores no statements: nobody may run a statement which was
     * planned for another database. Migrations which can still run (pending and failed) get new steps, planned for the
     * current schema and the current state of the databases. If nothing is left to do, the migration is cancelled with
     * an explanation in `error`. Migrations of schemas which do not exist anymore are cancelled. Succeeded and cancelled migrations are
     * history: they keep their steps, without statements.
     *
     * @return array{replanned: int, cancelled: int}
     */
    public function replanAfterBackupLoad(): array
    {
        $result = ['replanned' => 0, 'cancelled' => 0];
        foreach ($this->listIdsByStatus(MigrationStatus::PENDING) as $id) {
            $this->replan($id, $result);
        }
        foreach ($this->listIdsByStatus(MigrationStatus::FAILED) as $id) {
            $this->replan($id, $result);
        }
        foreach ([MigrationStatus::SUCCEEDED, MigrationStatus::CANCELLED] as $status) {
            foreach ($this->listIdsByStatus($status) as $id) {
                $migration = $this->getMigrationOrFail($id);
                if ($migration->hasProperty('_steps')) {
                    $this->update($migration, ['_steps' => self::withoutStatements($this->getSteps($migration))]);
                }
            }
        }

        return $result;
    }

    /**
     * @param array{replanned: int, cancelled: int} $result
     */
    private function replan(Uuid $id, array &$result): void
    {
        $migration = $this->getMigrationOrFail($id);
        $name = $migration->hasProperty('schemaName') ? $migration->getProperty('schemaName') : null;
        $schema = is_string($name) ? $this->schemaService->getStored($name) : null;
        if (null === $schema) {
            $this->update($migration, ['status' => MigrationStatus::CANCELLED->value, 'finishedAt' => $this->now(), 'error' => 'The schema does not exist anymore after the backup was loaded.', '_steps' => self::withoutStatements($this->getSteps($migration))]);
            ++$result['cancelled'];

            return;
        }
        $steps = $this->planSteps($schema);
        if ([] === $steps) {
            $this->update($migration, ['status' => MigrationStatus::CANCELLED->value, 'finishedAt' => $this->now(), 'error' => 'Nothing to do after the backup was loaded, the databases already match the schema.', '_steps' => self::withoutStatements($this->getSteps($migration))]);
            ++$result['cancelled'];

            return;
        }
        $this->update($migration, [
            'schemaVersion' => $schema->getVersion(),
            'stepCount' => count($steps),
            '_steps' => $this->toMigrationSteps($steps),
        ]);
        ++$result['replanned'];
    }

    /**
     * A new migration replaces the migrations of the same schema which did not run yet or failed: their steps were
     * planned for an older state of the schema and the database. A migration which is running right now is left alone,
     * it stops by itself once it notices that the schema changed.
     */
    private function cancelOutdatedMigrations(string $type): void
    {
        $rows = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (s {id: $schemaId})-[:'.BuiltInSchemaProvider::HAS_MIGRATION_TYPE.']->(m:'.BuiltInSchemaProvider::MIGRATION_LABEL.') WHERE m.status IN $statuses RETURN m.id AS id',
            ['schemaId' => $this->schemaService->getIdOrFail($type)->toString(), 'statuses' => [MigrationStatus::PENDING->value, MigrationStatus::QUEUED->value, MigrationStatus::FAILED->value]]
        ));
        foreach ($this->toIds($rows) as $id) {
            $token = $this->migrationLockService->acquire($id);
            if (null === $token) {
                continue;
            }
            try {
                $migration = $this->getMigrationOrFail($id);
                if ($this->getStatus($migration)->canBeCancelled()) {
                    $this->update($migration, ['status' => MigrationStatus::CANCELLED->value, 'finishedAt' => $this->now()]);
                }
            } finally {
                $this->migrationLockService->release($id, $token);
            }
        }
    }

    /**
     * Status changes take the lock of the migration, so they can't interleave with a run or with each other.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Client409ConflictException if the migration is running
     */
    private function withMigrationLock(Uuid $id, callable $callback): mixed
    {
        $token = $this->migrationLockService->acquire($id);
        if (null === $token) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The migration is currently run by somebody else.');
        }
        try {
            return $callback();
        } finally {
            $this->migrationLockService->release($id, $token);
        }
    }

    /**
     * Migrations were planned for one version of the schema, they are never run for another one.
     *
     * @throws Client409ConflictException
     */
    private function assertSchemaVersionIsCurrent(NodeElementInterface $migration): void
    {
        if (!$this->isOutdated($migration)) {
            return;
        }
        throw $this->client409ConflictExceptionFactory->createFromDetail('The schema was changed after the migration was generated, generate a new migration.');
    }

    private function isOutdated(NodeElementInterface $migration): bool
    {
        $name = $migration->hasProperty('schemaName') ? $migration->getProperty('schemaName') : null;
        $version = $migration->hasProperty('schemaVersion') ? $migration->getProperty('schemaVersion') : null;
        // not cached: the schema can have been changed by another process, also while this one runs the migration
        $current = is_string($name) ? $this->schemaService->getStoredWithoutCache($name)?->getVersion() : null;

        return $version !== $current;
    }

    /**
     * Requests that the migration is run in the background. With `$requiredStatus` the migration has to have exactly
     * this status, e.g. `run` only accepts pending and `retry` only failed migrations.
     *
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    public function queue(Uuid $id, ?MigrationStatus $requiredStatus = null): void
    {
        $this->getMigrationOrFail($id);
        $this->withMigrationLock($id, function () use ($id, $requiredStatus): void {
            $this->queueLocked($id, $requiredStatus);
        });
        // only after the lock is released, a listener which gets the message right away must be able to take it
        $this->announceQueuedMigration($id);
    }

    /**
     * @throws Client409ConflictException
     */
    private function queueLocked(Uuid $id, ?MigrationStatus $requiredStatus): void
    {
        $migration = $this->getMigrationOrFail($id);
        $status = $this->getStatus($migration);
        if (null !== $requiredStatus && $status !== $requiredStatus) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be queued here, only migrations with status '%s' can.", $status->value, $requiredStatus->value));
        }
        if (!$status->canBeQueued()) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be queued.", $status->value));
        }
        $this->assertSchemaVersionIsCurrent($migration);
        $this->update($migration, ['status' => MigrationStatus::QUEUED->value, 'queuedAt' => $this->now(), 'error' => null]);
    }

    /**
     * Wakes up `migration:listen`, which runs the migration right away. The message is only a trigger: the listener
     * checks the migration in the database again. If it can't be sent, e.g. while RabbitMQ is down, `migration:run`
     * finds the queued migration with its next sweep.
     */
    private function announceQueuedMigration(Uuid $id): void
    {
        try {
            $this->queueService->publishEvent(RabbitMQQueueType::MIGRATION_QUEUE, ['migrationId' => $id->toString()]);
        } catch (Throwable $throwable) {
            $this->logger->warning('The queued migration could not be announced, the next sweep of migration:run runs it.', ['migration' => $id->toString(), 'exception' => $throwable]);
        }
    }

    /**
     * Runs a migration which `migration:listen` was told about. Messages can be outdated or arrive twice, so a
     * migration which is not queued anymore, which is run by somebody else or whose type is locked right now is
     * skipped; queued ones are found by the next sweep of `migration:run`.
     *
     * @return MigrationStatus|null the status after the run, null if the migration was skipped
     */
    public function runAnnounced(Uuid $id): ?MigrationStatus
    {
        try {
            return $this->run($id);
        } catch (Client404NotFoundException|Client409ConflictException $exception) {
            $this->logger->info('Announced migration skipped.', ['migration' => $id->toString(), 'reason' => $exception->getDetail()]);

            return null;
        }
    }

    /**
     * @throws Client404NotFoundException
     * @throws Client409ConflictException
     */
    public function cancel(Uuid $id): void
    {
        $this->getMigrationOrFail($id);
        $this->withMigrationLock($id, function () use ($id): void {
            $migration = $this->getMigrationOrFail($id);
            $status = $this->getStatus($migration);
            if (!$status->canBeCancelled()) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be cancelled.", $status->value));
            }
            $this->update($migration, ['status' => MigrationStatus::CANCELLED->value, 'finishedAt' => $this->now()]);
        });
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

        $token = $this->migrationLockService->acquire($id);
        if (null === $token) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The migration is currently run by somebody else.');
        }
        try {
            // the status can have changed between the check above and taking the lock, e.g. by another runner or a cancel
            $status = $this->getStatus($this->getMigrationOrFail($id));
            if (!(MigrationStatus::QUEUED === $status || ($force && $status->canBeQueued()))) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("A migration with status '%s' can't be run.", $status->value));
            }

            $migration = $this->getMigrationOrFail($id);
            $this->assertSchemaVersionIsCurrent($migration);

            // element writes of the type wait while the databases of the type are changed
            $type = MixedHelper::toString($migration->hasProperty('schemaName') ? $migration->getProperty('schemaName') : '');
            $typeWriteLockToken = $this->acquireTypeWriteLock($type);
            try {
                return $this->execute($id, $token, $type, $typeWriteLockToken);
            } finally {
                if (null !== $typeWriteLockToken) {
                    $this->typeWriteLockService->release($type, $typeWriteLockToken);
                }
            }
        } finally {
            $this->migrationLockService->release($id, $token);
        }
    }

    /**
     * @return string|null null for types without elements which clients write, e.g. the `default` schema
     *
     * @throws Client409ConflictException if the type is locked, e.g. because its schema is saved right now
     */
    private function acquireTypeWriteLock(string $type): ?string
    {
        if ('' === $type || BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME === $type || in_array($type, BuiltInSchemaProvider::MANAGED_TYPES, true)) {
            return null;
        }
        $token = $this->typeWriteLockService->acquire($type, TypeWriteLockService::MIGRATION_TTL_IN_MILLISECONDS);
        if (null === $token) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The type '%s' is locked right now, e.g. because its schema is saved. The migration stays queued and is run later.", $type));
        }

        return $token;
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
            if ($this->migrationLockService->isLocked($id)) {
                continue;
            }
            $migration = $this->getMigrationOrFail($id);
            $this->update($migration, ['status' => MigrationStatus::FAILED->value, 'finishedAt' => $this->now(), 'error' => 'The migration was interrupted.']);
            ++$result['interrupted'];
        }
        foreach ($this->listIdsByStatus(MigrationStatus::QUEUED) as $id) {
            $migration = $this->getMigrationOrFail($id);
            if ($this->isOutdated($migration)) {
                // queued for an older version of the schema, nobody can run it anymore
                $this->update($migration, ['status' => MigrationStatus::FAILED->value, 'finishedAt' => $this->now(), 'error' => 'The schema was changed after the migration was queued.']);
                ++$result['failed'];
                continue;
            }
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
            'MATCH (m:Migration) RETURN m.id AS id ORDER BY m.createdAt DESC, m.id ASC SKIP $skip LIMIT $limit',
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
            'MATCH (m:Migration {status: $status}) RETURN m.id AS id ORDER BY m.createdAt ASC, m.id ASC',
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

    /**
     * Runs the steps which did not succeed yet. The steps are saved after each step, so a run which is interrupted, e.g.
     * by a crash, is retried after the steps which already succeeded.
     *
     * The locks are refreshed after every step. A run whose migration lock expired meanwhile, e.g. because a step took
     * longer than the TTL, may have been marked as interrupted by another runner already; it stops and leaves the
     * status alone.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function execute(Uuid $id, string $token, string $type, ?string $typeWriteLockToken): MigrationStatus
    {
        $migration = $this->getMigrationOrFail($id);
        $steps = $this->getSteps($migration);
        $this->update($migration, ['status' => MigrationStatus::RUNNING->value, 'startedAt' => $this->now(), 'finishedAt' => null, 'error' => null]);

        $error = null;
        $lockLost = false;
        $executed = 0;
        foreach ($steps as $index => $step) {
            // a retried migration continues after the steps which already succeeded, they are not idempotent everywhere
            if ('succeeded' === ($step['status'] ?? null)) {
                continue;
            }
            // the version was checked before the first step; steps can take long, a schema which was changed meanwhile
            // needs other steps, which a new migration plans
            if ($executed > 0 && $this->isOutdated($migration)) {
                $error = sprintf('The schema was changed while the migration was running, step %d and the following steps were not run. Generate a new migration.', $index + 1);
                $this->logger->warning('Migration stopped, its schema was changed while it was running.', ['migration' => $id->toString()]);
                break;
            }
            ++$executed;
            try {
                if (!array_key_exists('statement', $step) || null === $step['statement']) {
                    throw new RuntimeException('The step has no statement, generate a new migration.');
                }
                $this->getBackendOrFail(MixedHelper::toString($step['target'] ?? ''))->execute($step);
                $steps[$index]['status'] = 'succeeded';
                $steps[$index]['error'] = null;
            } catch (Throwable $throwable) {
                $steps[$index]['status'] = 'failed';
                $steps[$index]['error'] = $throwable->getMessage();
                $error = sprintf("Step %d ('%s') failed: %s", $index + 1, MixedHelper::toString($step['name']), $throwable->getMessage());
                $this->logger->error('Migration step failed.', ['migration' => $id->toString(), 'step' => $step['name'], 'exception' => $throwable]);
                break;
            }
            // the progress is saved right away; other runners only change the status, never the steps
            $this->update($this->getMigrationOrFail($id), ['_steps' => $steps]);
            // steps like index builds can take long, the locks must not expire while the migration is still working
            $typeWriteLockHeld = null === $typeWriteLockToken || $this->typeWriteLockService->refresh($type, $typeWriteLockToken, TypeWriteLockService::MIGRATION_TTL_IN_MILLISECONDS);
            if (!$this->migrationLockService->refresh($id, $token) || !$typeWriteLockHeld) {
                $lockLost = true;
                $this->logger->warning('Migration stopped, its lock expired while a step was running.', ['migration' => $id->toString(), 'step' => $step['name']]);
                break;
            }
        }

        $current = $this->getMigrationOrFail($id);
        if ($lockLost || !$this->migrationLockService->isHeldBy($id, $token) || MigrationStatus::RUNNING !== $this->getStatus($current)) {
            // somebody else decided about the migration meanwhile, e.g. marked it as interrupted; only the steps are saved
            $this->update($current, ['_steps' => $steps]);

            return $this->getStatus($current);
        }
        $status = null === $error ? MigrationStatus::SUCCEEDED : MigrationStatus::FAILED;
        $this->update($current, [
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
        // empty objects of the statements stay empty objects
        $steps = JsonObjectHelper::decode(json_encode($migration->getProperty('_steps'), JSON_THROW_ON_ERROR), 0);

        /** @var list<array<string, mixed>> $list */
        $list = is_array($steps) ? array_values($steps) : [];

        return $list;
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
    }

    private function getBackendOrFail(string $target): SchemaBackendInterface
    {
        foreach ($this->schemaBackends as $backend) {
            if ($backend->getTarget() === $target) {
                return $backend;
            }
        }

        throw new RuntimeException(sprintf("Unknown target '%s'.", $target));
    }
}
