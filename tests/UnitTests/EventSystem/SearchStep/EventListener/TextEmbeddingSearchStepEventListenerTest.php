<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\SearchStep\EventListener;

use App\EventSystem\SearchStep\Event\SearchStepEvent;
use App\EventSystem\SearchStep\EventListener\TextEmbeddingSearchStepEventListener;
use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\EmbeddingProviderException;
use App\Exception\Server503ServiceUnavailableException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Server503ServiceUnavailableExceptionFactory;
use App\Service\CapabilityService;
use App\Service\Embedding\EmbeddingProviderClient;
use App\Service\ExpressionService;
use App\Type\SearchStepType;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
#[Small]
#[CoversClass(TextEmbeddingSearchStepEventListener::class)]
class TextEmbeddingSearchStepEventListenerTest extends TestCase
{
    use ProphecyTrait;

    /** @var list<list<string>> */
    private array $embedded = [];

    private function createListener(bool $hasCapability = true, ?EmbeddingProviderException $failure = null, mixed $expressionResult = null): TextEmbeddingSearchStepEventListener
    {
        $capabilityService = $this->prophesize(CapabilityService::class);
        $capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_EMBEDDING_CREATE)->willReturn($hasCapability);
        $configuration = new EmberNexusConfiguration();
        $configuration->setEmbeddingProviders(['test' => new EmbeddingProviderConfiguration('test', 'http://tei', 'm', 2)]);
        $client = $this->createStub(EmbeddingProviderClient::class);
        $client->method('embed')->willReturnCallback(function (EmbeddingProviderConfiguration $provider, array $texts) use ($failure): array {
            $this->embedded[] = $texts;
            if (null !== $failure) {
                throw $failure;
            }

            return [[0.5, -0.5]];
        });
        $expressionService = $this->prophesize(ExpressionService::class);
        $expressionService->runExpression(Argument::cetera())->willReturn($expressionResult);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $bag = $this->prophesize(ParameterBagInterface::class);
        $bag->get('kernel.environment')->willReturn('dev');

        return new TextEmbeddingSearchStepEventListener(
            $capabilityService->reveal(),
            $configuration,
            $client,
            $expressionService->reveal(),
            new NullLogger(),
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
            new Server503ServiceUnavailableExceptionFactory($urlGenerator->reveal(), $bag->reveal()),
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function event(mixed $query, array $parameters = ['provider' => 'test'], SearchStepType $type = SearchStepType::TEXT_EMBEDDING): SearchStepEvent
    {
        /** @var string|array<string, mixed>|null $query */
        return new SearchStepEvent($type, $query, $parameters);
    }

    public function testTheTextIsTurnedIntoAVector(): void
    {
        $event = $this->event('a hot drink');
        $this->createListener()->onSearchStepEvent($event);

        $this->assertSame(['vector' => [0.5, -0.5], 'provider' => 'test', 'dimensions' => 2], $event->getResults());
        $this->assertSame([['a hot drink']], $this->embedded);
    }

    public function testTheTextCanBeAnExpression(): void
    {
        $event = $this->event('{{ text }}', ['provider' => 'test', 'text' => 'from parameters']);
        $this->createListener(expressionResult: 'from parameters')->onSearchStepEvent($event);

        $this->assertSame([['from parameters']], $this->embedded);
    }

    public function testOtherStepsAreIgnored(): void
    {
        $event = $this->event('x', type: SearchStepType::CYPHER_PATH_SUBSET);
        $this->createListener(false)->onSearchStepEvent($event);
        $this->assertSame([], $event->getResults());
    }

    public function testTheCapabilityIsRequired(): void
    {
        $this->expectException(Client403ForbiddenException::class);
        $this->createListener(false)->onSearchStepEvent($this->event('text'));
    }

    public static function invalidStepProvider(): array
    {
        return [
            'no provider' => ['text', []],
            'unknown provider' => ['text', ['provider' => 'other']],
            'provider no string' => ['text', ['provider' => 1]],
            'no query' => [null, ['provider' => 'test']],
            'empty query' => ['  ', ['provider' => 'test']],
            'object query' => [['text' => 'a'], ['provider' => 'test']],
            'too long query' => [str_repeat('a', TextEmbeddingSearchStepEventListener::MAX_TEXT_LENGTH + 1), ['provider' => 'test']],
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('invalidStepProvider')]
    public function testInvalidStepsAreRejected(mixed $query, array $parameters): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createListener()->onSearchStepEvent($this->event($query, $parameters));
    }

    public function testExpressionsMustReturnAString(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createListener(expressionResult: 5)->onSearchStepEvent($this->event('{{ 5 }}'));
    }

    public function testFailingProvidersAreUnavailable(): void
    {
        $this->expectException(Server503ServiceUnavailableException::class);
        $this->createListener(failure: new EmbeddingProviderException('down'))->onSearchStepEvent($this->event('text'));
    }
}
