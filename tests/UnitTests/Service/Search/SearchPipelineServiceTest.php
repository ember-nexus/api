<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Search;

use App\Exception\Client400BadContentException;
use App\Exception\Client400MissingPropertyException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Service\Search\SearchPipelineService;
use App\Service\SearchStepFailureService;
use App\Type\SearchStepType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SearchPipelineService::class)]
class SearchPipelineServiceTest extends TestCase
{
    private function buildService(): SearchPipelineService
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://mock.dev/error');

        return new SearchPipelineService(
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(SearchStepFailureService::class),
            new Client400BadContentExceptionFactory($urlGenerator),
            new Client400MissingPropertyExceptionFactory($urlGenerator),
        );
    }

    public function testDebugDefaultsToFalse(): void
    {
        $this->assertFalse($this->buildService()->parseDebug([]));
        $this->assertTrue($this->buildService()->parseDebug(['debug' => true]));
    }

    public function testDebugMustBeBool(): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->buildService()->parseDebug(['debug' => 'yes']);
    }

    public function testGlobalParameters(): void
    {
        $this->assertSame([], $this->buildService()->parseGlobalParameters([]));
        $this->assertSame(['a' => 1], $this->buildService()->parseGlobalParameters(['parameters' => ['a' => 1]]));
    }

    public function testGlobalParametersMustBeArray(): void
    {
        try {
            $this->buildService()->parseGlobalParameters(['parameters' => 'a'], 'query.');
            $this->fail('Expected an exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("'query.parameters'", $exception->getDetail());
        }
    }

    public function testStepsAreNormalized(): void
    {
        $steps = $this->buildService()->parseSteps(['steps' => [
            ['type' => 'cypher-path-subset', 'query' => 'MATCH path=() RETURN path', 'parameters' => ['a' => 1]],
            ['type' => 'element-hydration'],
        ]]);

        $this->assertSame([
            ['type' => SearchStepType::CYPHER_PATH_SUBSET, 'query' => 'MATCH path=() RETURN path', 'parameters' => ['a' => 1]],
            ['type' => SearchStepType::ELEMENT_HYDRATION, 'query' => null, 'parameters' => []],
        ], $steps);
    }

    public function testMissingStepsAreReported(): void
    {
        $this->expectException(Client400MissingPropertyException::class);

        $this->buildService()->parseSteps([]);
    }

    public function testMissingStepTypeIsReported(): void
    {
        $this->expectException(Client400MissingPropertyException::class);

        $this->buildService()->parseSteps(['steps' => [['query' => 'x']]]);
    }

    #[DataProvider('invalidStepsProvider')]
    public function testInvalidStepsAreRejectedWithPath(mixed $steps, string $expectedPath): void
    {
        try {
            $this->buildService()->parseSteps(['steps' => $steps], 'query.');
            $this->fail('Expected an exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("'".$expectedPath."'", $exception->getDetail());
        }
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidStepsProvider(): iterable
    {
        yield 'steps not a list' => ['x', 'query.steps'];
        yield 'step not an object' => [['x'], 'query.steps[0]'];
        yield 'type not a string' => [[['type' => 1]], 'query.steps[0].type'];
        yield 'unknown type' => [[['type' => 'nope']], 'query.steps[0].type'];
        yield 'query of wrong type' => [[['type' => 'element-hydration'], ['type' => 'element-hydration', 'query' => 5]], 'query.steps[1].query'];
        yield 'parameters of wrong type' => [[['type' => 'element-hydration', 'parameters' => 'a']], 'query.steps[0].parameters'];
    }
}
