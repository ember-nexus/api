<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\ElasticsearchClientHelper;
use App\Helper\MixedHelper;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Throwable;

/**
 * The versions of the databases, which decide which indices a backend can plan. A version which can not be read is
 * `null`, which assumes a capable database: a wrong assumption makes the step fail when it runs, with the message of
 * the database.
 */
class ServerVersionService
{
    /** @var array<string, string|null> */
    private array $versions = [];

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElasticEntityManager $elasticEntityManager,
    ) {
    }

    public function getNeo4jVersion(): ?string
    {
        return $this->remember('neo4j', function (): ?string {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                "CALL dbms.components() YIELD name, versions WHERE name = 'Neo4j Kernel' UNWIND versions AS version RETURN version LIMIT 1"
            ));
            foreach ($result as $row) {
                return MixedHelper::toString($row->get('version'));
            }

            return null;
        });
    }

    /**
     * @psalm-suppress MixedAssignment
     */
    public function getElasticsearchVersion(): ?string
    {
        return $this->remember('elasticsearch', function (): ?string {
            $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->info();
            if (!($response instanceof Elasticsearch)) {
                return null;
            }
            $info = $response->asArray();
            $version = is_array($info['version'] ?? null) ? ($info['version']['number'] ?? null) : null;

            return is_string($version) ? $version : null;
        });
    }

    /**
     * @param callable(): ?string $read
     *
     * @psalm-suppress MixedAssignment
     */
    private function remember(string $key, callable $read): ?string
    {
        if (!array_key_exists($key, $this->versions)) {
            try {
                $this->versions[$key] = $read();
            } catch (Throwable) {
                return null;
            }
        }

        return $this->versions[$key];
    }
}
