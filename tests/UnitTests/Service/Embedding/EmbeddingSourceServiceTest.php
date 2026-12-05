<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Embedding;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Security\AuthProvider;
use App\Service\Embedding\EmbeddingSourceService;
use App\Service\Schema\EmbeddedExpressionService;
use App\Service\Schema\SchemaRuleService;
use App\Type\ElementKind;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\Schema\EmbeddedExpressionResult;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(EmbeddingSourceService::class)]
#[CoversClass(EmbeddingSourceText::class)]
class EmbeddingSourceServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var list<array{0: list<string>, 1: array<string, mixed>}> */
    private array $calls = [];

    public static function schema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Article', SchemaMode::PARTIAL, [
            'title' => ['type' => 'string', 'required' => false],
            'count' => ['type' => 'number', 'required' => false],
            'titleEmbedding' => ['type' => 'vector', 'required' => false, 'dimensions' => 2, 'elementType' => 'float', 'similarity' => 'cosine', 'embedding' => ['provider' => 'test', 'source' => 'document.title']],
            'otherEmbedding' => ['type' => 'vector', 'required' => false, 'dimensions' => 2, 'elementType' => 'float', 'similarity' => 'cosine', 'embedding' => ['provider' => 'other', 'source' => 'elementType']],
            'rawVector' => ['type' => 'vector', 'required' => false, 'dimensions' => 2, 'elementType' => 'float', 'similarity' => 'cosine'],
        ]);
    }

    /**
     * @param list<EmbeddedExpressionResult>|RuntimeException $results
     */
    private function createService(array|RuntimeException $results): EmbeddingSourceService
    {
        $test = $this;
        $embeddedExpressionService = $this->prophesize(EmbeddedExpressionService::class);
        $embeddedExpressionService->evaluate(Argument::type('array'), Argument::type('array'))->will(function (array $args) use ($test, $results) {
            $test->calls[] = [$args[0], $args[1]];
            if ($results instanceof RuntimeException) {
                throw $results;
            }

            return $results;
        });
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $schemaRuleService = new SchemaRuleService($this->prophesize(EmbeddedExpressionService::class)->reveal(), $this->prophesize(AuthProvider::class)->reveal(), new NullLogger(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));

        return new EmbeddingSourceService($embeddedExpressionService->reveal(), $schemaRuleService);
    }

    public function testEmbeddingsAreOnlyVectorsWithAnEmbedding(): void
    {
        $this->assertSame([
            'titleEmbedding' => ['provider' => 'test', 'source' => 'document.title'],
            'otherEmbedding' => ['provider' => 'other', 'source' => 'elementType'],
        ], $this->createService([])->getEmbeddings(self::schema()));
    }

    public function testSchemasWithoutEmbeddingsAreNotEvaluated(): void
    {
        $service = $this->createService([]);
        $this->assertSame([], $service->evaluate(new SchemaDefinition(ElementKind::NODE, 'Plain'), ['a' => 1]));
        $this->assertSame([], $this->calls);
    }

    public function testSourcesSeeTheElementWithoutItsVectorsAndInternalProperties(): void
    {
        $service = $this->createService([new EmbeddedExpressionResult('Hello'), new EmbeddedExpressionResult('Article')]);

        $texts = $service->evaluate(self::schema(), ['title' => 'Hello', 'count' => 2, 'titleEmbedding' => [0.1, 0.2], 'otherEmbedding' => [0.3, 0.4], 'rawVector' => [1, 2], '_internal' => 'x', 'empty' => null]);

        $this->assertTrue($texts['titleEmbedding']->equals(EmbeddingSourceText::text('Hello')));
        $this->assertTrue($texts['otherEmbedding']->equals(EmbeddingSourceText::text('Article')));
        $this->assertCount(1, $this->calls);
        [$expressions, $parameters] = $this->calls[0];
        $this->assertSame(['document.title', 'elementType'], $expressions);
        $this->assertSame('Article', $parameters['elementType']);
        // numbers are floats like in rules, the raw vector is a normal property
        $this->assertSame(['title' => 'Hello', 'count' => 2.0, 'rawVector' => [1, 2]], $parameters['document']);
    }

    public function testResultsAreMappedToTextsNoTextsAndErrors(): void
    {
        $results = [
            [new EmbeddedExpressionResult(null), EmbeddingSourceText::none()],
            [new EmbeddedExpressionResult(''), EmbeddingSourceText::none()],
            [new EmbeddedExpressionResult('  '), EmbeddingSourceText::none()],
            [new EmbeddedExpressionResult(' text '), EmbeddingSourceText::text(' text ')],
        ];
        foreach ($results as [$result, $expected]) {
            $texts = $this->createService([$result, new EmbeddedExpressionResult('x')])->evaluate(self::schema(), []);
            $this->assertTrue($texts['titleEmbedding']->equals($expected));
        }

        foreach ([new EmbeddedExpressionResult(5), new EmbeddedExpressionResult(true), new EmbeddedExpressionResult(['a']), new EmbeddedExpressionResult(null, 'boom', 'runtime')] as $result) {
            $text = $this->createService([$result, new EmbeddedExpressionResult('x')])->evaluate(self::schema(), [])['titleEmbedding'];
            $this->assertTrue($text->isError());
            $this->assertFalse($text->hasText());
        }

        $texts = $this->createService([new EmbeddedExpressionResult('only one')])->evaluate(self::schema(), []);
        $this->assertTrue($texts['otherEmbedding']->isError());
    }

    public function testAFailingEvaluationIsAnErrorOfEverySource(): void
    {
        $texts = $this->createService(new RuntimeException('extension missing'))->evaluate(self::schema(), []);

        $this->assertSame(['titleEmbedding', 'otherEmbedding'], array_keys($texts));
        $this->assertSame('extension missing', $texts['titleEmbedding']->error);
        $this->assertSame('extension missing', $texts['otherEmbedding']->error);
    }
}
