<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\ElasticsearchMigrationService;
use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

#[Small]
#[CoversClass(ElasticsearchMigrationService::class)]
class ElasticsearchMigrationServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var list<array{method: string, path: string, body: mixed}> */
    private array $requests = [];

    /** @var array<string, mixed> mapping of the existing indices by name */
    private array $mappings = [];

    private function createService(): ElasticsearchMigrationService
    {
        $test = $this;
        $httpClient = new class($test) implements ClientInterface {
            public function __construct(private ElasticsearchMigrationServiceTest $test)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->test->answer($request);
            }
        };
        $client = ClientBuilder::create()->setHttpClient($httpClient)->setHosts(['http://localhost:9200'])->build();
        $entityManager = $this->prophesize(ElasticEntityManager::class);
        $entityManager->getClient()->willReturn($client);

        return new ElasticsearchMigrationService($entityManager->reveal());
    }

    /**
     * @internal called by the fake http client
     */
    public function answer(RequestInterface $request): ResponseInterface
    {
        $path = trim($request->getUri()->getPath(), '/');
        $this->requests[] = ['method' => $request->getMethod(), 'path' => $path, 'body' => json_decode((string) $request->getBody(), true)];
        $headers = ['X-Elastic-Product' => 'Elasticsearch', 'Content-Type' => 'application/json'];
        $segments = explode('/', $path);
        $exists = array_key_exists($segments[0], $this->mappings);
        if ('HEAD' === $request->getMethod()) {
            return new Response($exists ? 200 : 404, $headers);
        }
        if ('GET' === $request->getMethod() && '_mapping' === ($segments[1] ?? null)) {
            return new Response(200, $headers, json_encode([$segments[0] => ['mappings' => $this->mappings[$segments[0]]]]));
        }

        return new Response(200, $headers, json_encode(['acknowledged' => true]));
    }

    public function testMappingOfMissingIndicesIsNull(): void
    {
        $service = $this->createService();

        $this->assertNull($service->getElasticsearchProperties('node_book'));
        $this->assertSame([], $service->getElasticsearchDynamicTemplates('node_book'));
    }

    public function testPropertiesAndDynamicTemplatesOfExistingIndices(): void
    {
        $this->mappings['node_book'] = ['properties' => ['title' => ['type' => 'text']], 'dynamic_templates' => [['ember_x' => ['path_match' => 'x.*']]]];
        $service = $this->createService();

        $this->assertSame(['title' => ['type' => 'text']], $service->getElasticsearchProperties('node_book'));
        $this->assertSame([['ember_x' => ['path_match' => 'x.*']]], $service->getElasticsearchDynamicTemplates('node_book'));
    }

    public function testIndexWithoutPropertiesHasEmptyProperties(): void
    {
        $this->mappings['node_book'] = [];

        $this->assertSame([], $this->createService()->getElasticsearchProperties('node_book'));
    }

    public function testMissingIndicesAreCreatedWithTheMapping(): void
    {
        $this->createService()->execute(['statement' => ['method' => 'PUT', 'index' => 'node_book', 'properties' => ['a' => ['type' => 'long']], 'dynamic_templates' => [['t' => ['path_match' => 'x.*']]]]]);

        $last = end($this->requests);
        $this->assertSame('PUT', $last['method']);
        $this->assertSame('node_book', $last['path']);
        $this->assertSame(['settings' => ['index.mapping.ignore_malformed' => true], 'mappings' => ['properties' => ['a' => ['type' => 'long']], 'dynamic_templates' => [['t' => ['path_match' => 'x.*']]]]], $last['body']);
    }

    public function testExistingIndicesGetTheMappingAdded(): void
    {
        $this->mappings['node_book'] = [];

        $this->createService()->execute(['statement' => ['method' => 'PUT', 'index' => 'node_book', 'properties' => ['a' => ['type' => 'long']]]]);

        $last = end($this->requests);
        $this->assertSame('node_book/_mapping', $last['path']);
        $this->assertSame(['properties' => ['a' => ['type' => 'long']]], $last['body']);
    }

    public function testIncompatibleStepsFailWithTheirReason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the field has the type');

        $this->createService()->execute(['statement' => ['method' => 'NONE', 'index' => 'node_book', 'reason' => 'the field has the type long']]);
    }

    public function testStepsWithoutMappingFail(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not contain a mapping');

        $this->createService()->execute(['statement' => ['method' => 'PUT', 'index' => 'node_book', 'properties' => []]]);
    }

    public function testInvalidStatementsFail(): void
    {
        $this->expectException(RuntimeException::class);

        $this->createService()->execute(['statement' => '"text"']);
    }

    public function testStatementsWithoutContentFail(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no statement');

        $this->createService()->execute(['target' => 'elasticsearch']);
    }

    public function testStatementsWhichWereStoredAsEncodedStringsStillRun(): void
    {
        $this->createService()->execute(['statement' => json_encode(['method' => 'PUT', 'index' => 'node_book', 'properties' => ['a' => ['type' => 'long']]])]);

        $this->assertSame('PUT', end($this->requests)['method']);
    }
}
