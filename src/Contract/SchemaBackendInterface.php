<?php

declare(strict_types=1);

namespace App\Contract;

use App\Type\Schema\SchemaDefinition;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One database which has to be prepared for the schema of a type, e.g. with indices.
 *
 * A backend translates the generic definition of a schema into what its database needs, reads the state of the database
 * and plans the difference. The steps are executed later and in the background by the same backend, which is selected
 * by the `target` of the step.
 *
 * Backends are collected by the tag, their priority (higher first) is the order of their steps in a plan.
 */
#[AutoconfigureTag(self::TAG)]
interface SchemaBackendInterface
{
    public const string TAG = 'ember.schema_backend';

    /**
     * Identifies the backend in the steps which it plans, e.g. `neo4j`.
     */
    public function getTarget(): string;

    /**
     * The steps which the schema needs right now, calculated from the schema and the state of the database.
     *
     * @return list<array<string, mixed>> steps with `target`, `action`, `name`, `description` and `statement`
     */
    public function plan(SchemaDefinition $schema): array;

    /**
     * Whether the step may be run right away when a schema is saved, instead of waiting for a migration. That is only
     * the case for steps which are cheap, don't change existing data and can't fail because of it, like creating an
     * empty index or adding fields to a mapping. Index builds and everything which is incompatible with the existing
     * data are not additive.
     *
     * @param array<string, mixed> $step a step which this backend has planned
     */
    public function isAdditive(array $step): bool;

    /**
     * @param array<string, mixed> $step a step which this backend has planned
     *
     * @throws RuntimeException if the step fails
     */
    public function execute(array $step): void;

    /**
     * Whether the database stores values of the type, used to decide if where properties are stored may still be
     * changed. Secondary databases like the search, which can be rebuilt from the primary ones, answer false.
     *
     * @param string|null $property a top-level property, null for any element of the type
     */
    public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool;

    /**
     * Problems which make the schema impossible for the database, e.g. limits of the database. A schema with problems
     * is refused when it is saved.
     *
     * @return list<string>
     */
    public function findSchemaProblems(SchemaDefinition $schema): array;
}
