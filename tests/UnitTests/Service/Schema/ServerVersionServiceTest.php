<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\ServerVersionService;
use Elastic\Elasticsearch\ClientBuilder;
use Exception;
use GuzzleHttp\Psr7\Response;
use Laudis\Neo4j\Contracts\ClientInterface as CypherClientInterface;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

#[Small]
#[CoversClass(ServerVersionService::class)]
class ServerVersionServiceTest extends TestCase
{
    use ProphecyTrait;

    private int $neo4jCalls = 0;
    private int $elasticsearchCalls = 0;

    /**
     * @param list<CypherMap<mixed>>|Exception $neo4j
     * @param array<string, mixed>|Exception   $elasticsearch
     */
    private function createService(array|Exception $neo4j, array|Exception $elasticsearch): ServerVersionService
    {
        $test = $this;
        $summary = null;
        $client = $this->prophesize(CypherClientInterface::class);
        $client->runStatement(Argument::type(Statement::class))->will(function () use ($test, $neo4j, &$summary) {
            ++$test->neo4jCalls;
            if ($neo4j instanceof Exception) {
                throw $neo4j;
            }

            return new SummarizedResult($summary, $neo4j);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());

        $http = new class($test, $elasticsearch) implements ClientInterface {
            public function __construct(private ServerVersionServiceTest $test, private array|Exception $answer)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->test->countElasticsearchCall();
                if ($this->answer instanceof Exception) {
                    throw $this->answer;
                }

                return new Response(200, ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'], json_encode($this->answer));
            }
        };
        $elastic = $this->prophesize(ElasticEntityManager::class);
        $elastic->getClient()->willReturn(ClientBuilder::create()->setHttpClient($http)->setHosts(['http://localhost:9200'])->build());

        return new ServerVersionService($cypher->reveal(), $elastic->reveal());
    }

    /**
     * @internal called by the fake http client
     */
    public function countElasticsearchCall(): void
    {
        ++$this->elasticsearchCalls;
    }

    public function testVersionsAreRead(): void
    {
        $service = $this->createService([new CypherMap(['version' => '5.26.1'])], ['version' => ['number' => '8.15.0']]);

        $this->assertSame('5.26.1', $service->getNeo4jVersion());
        $this->assertSame('8.15.0', $service->getElasticsearchVersion());
    }

    public function testVersionsAreReadOnlyOnce(): void
    {
        $service = $this->createService([new CypherMap(['version' => '5.26.1'])], ['version' => ['number' => '8.15.0']]);

        $service->getNeo4jVersion();
        $service->getNeo4jVersion();
        $service->getElasticsearchVersion();
        $service->getElasticsearchVersion();

        $this->assertSame(1, $this->neo4jCalls);
        $this->assertSame(1, $this->elasticsearchCalls);
    }

    public function testVersionsWhichCanNotBeReadAreNull(): void
    {
        $service = $this->createService(new Exception('down'), new Exception('down'));

        $this->assertNull($service->getNeo4jVersion());
        $this->assertNull($service->getElasticsearchVersion());
    }

    public function testFailuresAreNotRememberedSoTheNextCallTriesAgain(): void
    {
        $service = $this->createService(new Exception('down'), new Exception('down'));

        $service->getNeo4jVersion();
        $service->getNeo4jVersion();

        $this->assertSame(2, $this->neo4jCalls);
    }

    public function testUnknownAnswersAreNull(): void
    {
        $service = $this->createService([], ['name' => 'x']);

        $this->assertNull($service->getNeo4jVersion());
        $this->assertNull($service->getElasticsearchVersion());
    }
}
