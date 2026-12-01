<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Contract\SchemaBackendInterface;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

/**
 * Applies the additive steps of the schema backends right away, when a schema is saved and after a backup load.
 *
 * The rule, also stated on the reference page of migrations: a step is applied right away if it only adds structure,
 * does not build an index over existing data, and would otherwise be decided wrongly by the next write. Every other step
 * is part of a migration.
 *
 * Without it, the first element of a type would create its Elasticsearch index with a dynamic mapping, which can
 * contradict the schema and can't be changed afterwards. Which steps are additive is decided by the backends, see
 * {@see SchemaBackendInterface::isAdditive()}: creating the Elasticsearch index, adding fields and dynamic templates
 * to its mapping, and creating the MongoDB collection or setting its validator. Indices and everything else stay
 * part of the migration, and a backend with blocking steps is not touched at all.
 *
 * Failures never fail the operation which saved the schema: they are logged, and the migration of the schema plans
 * the steps again and reports them.
 *
 * A caller which holds the schema lock passes a callback which refreshes it. It is called before every backend is
 * planned and before every step, so the lock covers the whole phase. Once it reports the lock as lost, nothing more is
 * applied: another request may have changed the schema meanwhile, and steps of the outdated schema must not be
 * applied, as e.g. Elasticsearch fields can not be removed again. The remaining steps are left to the migration.
 */
class SchemaImmediateApplyService
{
    public function __construct(
        /** @var iterable<SchemaBackendInterface> $schemaBackends */
        #[AutowireIterator(SchemaBackendInterface::TAG)]
        private iterable $schemaBackends,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param (callable(): bool)|null $keepLock refreshes the schema lock, false if it is lost; null if the caller holds no lock
     *
     * @return int the number of applied steps
     */
    public function apply(SchemaDefinition $schema, ?callable $keepLock = null): int
    {
        if (ElementKind::DEFAULT === $schema->getKind()) {
            return 0;
        }
        $applied = 0;
        foreach ($this->schemaBackends as $backend) {
            if (null !== $keepLock && !$keepLock()) {
                return $applied;
            }
            try {
                $steps = $backend->plan($schema);
                if (array_any($steps, static fn (array $step): bool => true === ($step['blocking'] ?? false))) {
                    // the schema can't be provided by this database as it is, its migration fails anyway and nothing is changed before
                    continue;
                }
                foreach ($steps as $step) {
                    if (!$backend->isAdditive($step)) {
                        continue;
                    }
                    if (null !== $keepLock && !$keepLock()) {
                        return $applied;
                    }
                    $backend->execute($step);
                    ++$applied;
                }
            } catch (Throwable $throwable) {
                $this->logger->warning('Unable to apply the additive steps of a schema, the migration of the schema reports them.', [
                    'schema' => $schema->getName(),
                    'target' => $backend->getTarget(),
                    'exception' => $throwable,
                ]);
            }
        }

        return $applied;
    }
}
