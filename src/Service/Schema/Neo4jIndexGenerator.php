<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Type\Schema\IndexStrategy;
use App\Type\Schema\SchemaIndexIntent;

/**
 * Knows which Neo4j indices provide an index intent, best first. It does not read or change the database, so that
 * newer indices can be added in front of older ones: the first strategy which the version of the database supports is
 * used, and an intent without a supported strategy can not be provided.
 */
class Neo4jIndexGenerator
{
    /**
     * Range indices can be created since Neo4j 4.4, but its planner does not use them yet, so they need Neo4j 5.0; the
     * other indices are required in the same version, so that one version supports every intent.
     *
     * `fulltext` is a full-text index (Lucene, `CREATE FULLTEXT INDEX`), which finds the words of a string and is
     * queried with `db.index.fulltext.queryNodes()` / `queryRelationships()`. A text index (`CREATE TEXT INDEX`) is not
     * used for it: it serves `=`, `STARTS WITH`, `ENDS WITH` and `CONTAINS`, but no word lookups. It stays available as
     * a raw index, `{"neo4j": {"type": "text"}}`.
     *
     * @return list<IndexStrategy> best first, empty if Neo4j has no index for the intent
     */
    public function getStrategies(SchemaIndexIntent $intent): array
    {
        return match ($intent) {
            SchemaIndexIntent::EXACT => [new IndexStrategy('RANGE', '5.0')],
            SchemaIndexIntent::FULLTEXT => [new IndexStrategy('FULLTEXT', '5.0')],
            SchemaIndexIntent::GEO => [new IndexStrategy('POINT', '5.0')],
            default => [],
        };
    }

    /**
     * @param string|null $serverVersion null if it is not known
     */
    public function selectStrategy(SchemaIndexIntent $intent, ?string $serverVersion): ?IndexStrategy
    {
        foreach ($this->getStrategies($intent) as $strategy) {
            if ($strategy->isSupportedBy($serverVersion)) {
                return $strategy;
            }
        }

        return null;
    }
}
