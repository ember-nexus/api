<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Security\AuthProvider;
use App\Service\Schema\EmbeddedExpressionService;
use App\Service\Schema\SchemaRuleService;
use App\Type\ElementKind;
use App\Type\Schema\EmbeddedExpressionResult;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

#[Small]
#[CoversClass(SchemaRuleService::class)]
class SchemaRuleServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string USER_ID = '02IiNr0GPDtGWj0ND8tzBin5iLwibNVGtjWWU';

    /** @var list<array<string, mixed>> */
    private array $evaluated = [];

    /**
     * @param callable(string, array<string, mixed>): mixed $runner evaluates one expression, an exception is a failed rule
     */
    private function createService(callable $runner, bool $withUser = true, ?EmbeddedExpressionService $embeddedExpressionService = null): SchemaRuleService
    {
        $test = $this;
        if (null === $embeddedExpressionService) {
            $prophecy = $this->prophesize(EmbeddedExpressionService::class);
            $prophecy->evaluate(Argument::type('array'), Argument::type('array'), true)->will(function (array $args) use ($runner, $test) {
                $results = [];
                /** @var string $expression */
                foreach ($args[0] as $expression) {
                    $test->evaluated[] = $args[1];
                    try {
                        $value = $runner($expression, $args[1]);
                        $results[] = new EmbeddedExpressionResult($value);
                    } catch (Throwable $throwable) {
                        $results[] = new EmbeddedExpressionResult(null, $throwable->getMessage(), 'runtime');
                        break;
                    }
                    if (true !== $value) {
                        break;
                    }
                }

                return $results;
            });
            $embeddedExpressionService = $prophecy->reveal();
        }
        $authProvider = $this->prophesize(AuthProvider::class);
        if ($withUser) {
            $authProvider->getUserId()->willReturn(Uuid::fromString(self::USER_ID));
        } else {
            $authProvider->getUserId()->willThrow(new RuntimeException('anonymous'));
        }
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new SchemaRuleService(
            $embeddedExpressionService,
            $authProvider->reveal(),
            new NullLogger(),
            new Client400BadContentExceptionFactory($urlGenerator->reveal())
        );
    }

    /**
     * @param list<EmbeddedExpressionResult>|Throwable $results
     */
    private function createEmbeddedService(array|Throwable $results): EmbeddedExpressionService
    {
        $embeddedExpressionService = $this->prophesize(EmbeddedExpressionService::class);
        $call = $embeddedExpressionService->evaluate(Argument::type('array'), Argument::type('array'), true);
        if ($results instanceof Throwable) {
            $call->willThrow($results);
        } else {
            $call->willReturn($results);
        }

        return $embeddedExpressionService->reveal();
    }

    /**
     * @param list<array<string, string>> $rules
     */
    private function schema(array $rules): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::AUTO, rules: $rules);
    }

    public function testSchemasWithoutRulesDoNotRunAnything(): void
    {
        $service = $this->createService(static fn () => throw new RuntimeException('must not run'));

        $service->evaluate($this->schema([]), ['a' => 1], null);

        $this->assertSame([], $this->evaluated);
    }

    public function testAllRulesAreRunAndHaveToReturnTrue(): void
    {
        $service = $this->createService(static fn (): bool => true);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => '1'], ['name' => 'b', 'expression' => '2']]), ['a' => 1], null);

        $this->assertCount(2, $this->evaluated);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function failingResultProvider(): array
    {
        return [
            'false' => [false, 'The rule is not satisfied.'],
            'string' => ['The year must be positive.', 'The year must be positive.'],
            'null' => [null, 'The rule is not satisfied.'],
            'zero' => [0, 'The rule is not satisfied.'],
            'one' => [1, 'The rule is not satisfied.'],
            'true as string' => ['true', 'true'],
            'list' => [[true], 'The rule is not satisfied.'],
            'empty string' => ['', 'The rule is not satisfied.'],
        ];
    }

    #[DataProvider('failingResultProvider')]
    public function testEverythingExceptTrueRejectsTheWrite(mixed $result, string $expectedMessage): void
    {
        $service = $this->createService(static fn () => $result);

        try {
            $service->evaluate($this->schema([['name' => 'r', 'expression' => 'x']]), [], null);
            $this->fail('The rule must reject the write.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("rule 'r'", $exception->getDetail());
            $this->assertStringContainsString($expectedMessage, $exception->getDetail());
        }
    }

    public function testTheDescriptionIsTheFallbackMessage(): void
    {
        $service = $this->createService(static fn (): bool => false);

        try {
            $service->evaluate($this->schema([['name' => 'r', 'expression' => 'x', 'description' => 'Years are positive.']]), [], null);
            $this->fail('The rule must reject the write.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('Years are positive.', $exception->getDetail());
        }
    }

    public function testCrashesAndTimeoutsRejectTheWriteWithoutLeakingDetails(): void
    {
        $service = $this->createService(static fn () => throw new RuntimeException('secret internal error'));

        try {
            $service->evaluate($this->schema([['name' => 'r', 'expression' => 'x']]), [], null);
            $this->fail('The rule must reject the write.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('could not be evaluated', $exception->getDetail());
            $this->assertStringNotContainsString('secret', $exception->getDetail());
        }
    }

    public function testRulesStopAtTheFirstFailure(): void
    {
        $service = $this->createService(static fn (string $expression): bool => 'ok' === $expression);

        try {
            $service->evaluate($this->schema([['name' => 'a', 'expression' => 'ok'], ['name' => 'b', 'expression' => 'bad'], ['name' => 'c', 'expression' => 'ok']]), [], null);
            $this->fail('The rule must reject the write.');
        } catch (Client400BadContentException) {
            $this->assertCount(2, $this->evaluated);
        }
    }

    public function testCreateContext(): void
    {
        $service = $this->createService(static fn (): bool => true);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['title' => 'T', 'gone' => null], null);

        $parameters = $this->evaluated[0];
        $this->assertSame('create', $parameters['operation']);
        $this->assertSame('Book', $parameters['elementType']);
        $this->assertSame(['title' => 'T'], $parameters['document']);
        $this->assertSame('{}', json_encode($parameters['previous']));
        $this->assertSame(['title' => 'T', 'gone' => null], $parameters['changes']);
        $this->assertSame(['id' => self::USER_ID], $parameters['user']);
    }

    public function testNumbersOfNumberPropertiesAreFloats(): void
    {
        $service = $this->createService(static fn (): bool => true);
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, [
            'price' => ['type' => 'number'],
            'year' => ['type' => 'integer'],
            'sizes' => ['type' => 'list', 'items' => ['type' => 'number']],
            'meta' => ['type' => 'object', 'properties' => ['weight' => ['type' => 'number']], 'additionalProperties' => ['type' => 'number']],
        ], rules: [['name' => 'a', 'expression' => 'true']]);

        $service->evaluate($schema, ['price' => 2, 'year' => 2000, 'sizes' => [1, 2.5], 'meta' => ['weight' => 3, 'other' => 4], 'free' => 5], null);

        $document = $this->evaluated[0]['document'];
        $this->assertSame(2.0, $document['price']);
        $this->assertSame(2000, $document['year']);
        $this->assertSame([1.0, 2.5], $document['sizes']);
        $this->assertSame(['weight' => 3.0, 'other' => 4.0], $document['meta']);
        $this->assertSame(5, $document['free'], 'undefined properties keep the kind in which they were written');
    }

    public function testUpdateContextMergesTheChanges(): void
    {
        $service = $this->createService(static fn (): bool => true);
        $existing = ['title' => 'T', 'year' => 2000, 'removed' => 'x', 'createdAt' => new DateTimeImmutable('2026-01-31T12:00:00+00:00')];

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['year' => 2001, 'removed' => null, 'new' => ['a' => 1]], $existing);

        $parameters = $this->evaluated[0];
        $this->assertSame('update', $parameters['operation']);
        $this->assertSame(['title' => 'T', 'year' => 2001, 'createdAt' => '2026-01-31T12:00:00+00:00', 'new' => ['a' => 1]], $parameters['document']);
        $this->assertSame(2000, $parameters['previous']['year']);
        $this->assertSame('x', $parameters['previous']['removed']);
    }

    public function testReplacingWritesSeeTheStoredStateAsPrevious(): void
    {
        $service = $this->createService(static fn (): bool => true);
        // PUT resets the element before the changes are applied, every stored property is null by then
        $reset = ['title' => null, 'locked' => null];
        $stored = ['title' => 'T', 'locked' => true, '_internal' => 'x'];

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['title' => 'New'], $reset, $stored);

        $parameters = $this->evaluated[0];
        $this->assertSame(['title' => 'New'], $parameters['document']);
        $this->assertSame(['title' => 'T', 'locked' => true], $parameters['previous']);
    }

    public function testInternalPropertiesAreNotVisibleToRules(): void
    {
        $service = $this->createService(static fn (): bool => true);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['title' => 'T'], ['_secret' => 'x', 'year' => 1]);

        $this->assertSame(['year' => 1, 'title' => 'T'], $this->evaluated[0]['document']);
        $this->assertSame(['year' => 1], $this->evaluated[0]['previous']);
    }

    public function testPropertiesWithInternalVisibilityAreNotVisibleToRulesButHiddenOnesAre(): void
    {
        $service = $this->createService(static fn (): bool => true);
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::AUTO, [
            'token' => ['type' => 'string', 'required' => false, 'visibility' => 'internal'],
            'notes' => ['type' => 'string', 'required' => false, 'visibility' => 'hidden'],
        ], rules: [['name' => 'a', 'expression' => 'true']]);

        $service->evaluate($schema, ['token' => 'new', 'notes' => 'n', 'title' => 'T'], ['token' => 'old', 'notes' => 'o']);

        $this->assertSame(['notes' => 'n', 'title' => 'T'], $this->evaluated[0]['changes']);
        $this->assertSame(['notes' => 'n', 'title' => 'T'], $this->evaluated[0]['document']);
        $this->assertSame(['notes' => 'o'], $this->evaluated[0]['previous']);
    }

    public function testEmptyObjectsAreEncodedAsObjects(): void
    {
        $service = $this->createService(static fn (): bool => true);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), [], []);

        $this->assertSame('{}', json_encode($this->evaluated[0]['document']));
        $this->assertSame('{}', json_encode($this->evaluated[0]['changes']));
        $this->assertSame('{}', json_encode($this->evaluated[0]['previous']));
    }

    public function testAnonymousUsersHaveNoId(): void
    {
        $service = $this->createService(static fn (): bool => true, false);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), [], null);

        $this->assertSame(['id' => null], $this->evaluated[0]['user']);
    }

    public function testRulesResultsWhichAreNotTrueRejectTheWrite(): void
    {
        $service = $this->createService(
            static fn () => throw new RuntimeException('the cli must not run'),
            true,
            $this->createEmbeddedService([new EmbeddedExpressionResult(true), new EmbeddedExpressionResult('Title is too short')])
        );

        try {
            $service->evaluate($this->schema([
                ['name' => 'a', 'expression' => 'true'],
                ['name' => 'b', 'expression' => '"Title is too short"'],
                ['name' => 'c', 'expression' => 'true'],
            ]), ['x' => 1], null);
            $this->fail('The write should be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("The rule 'b' of the schema 'Book' rejected the request: Title is too short", $exception->getDetail());
        }
    }

    public function testRulesFailuresRejectTheWrite(): void
    {
        $service = $this->createService(
            static fn () => throw new RuntimeException('the cli must not run'),
            true,
            $this->createEmbeddedService([new EmbeddedExpressionResult(null, 'evaluation took longer than 10 ms', 'timeout')])
        );

        try {
            $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['x' => 1], null);
            $this->fail('The write should be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("The rule 'a' of the schema 'Book' could not be evaluated", $exception->getDetail());
        }
    }

    public function testRulesWhichCutOffTheEvaluationRejectsTheWrite(): void
    {
        $service = $this->createService(
            static fn () => throw new RuntimeException('the cli must not run'),
            true,
            $this->createEmbeddedService([new EmbeddedExpressionResult(true)])
        );

        try {
            $service->evaluate($this->schema([
                ['name' => 'a', 'expression' => 'true'],
                ['name' => 'b', 'expression' => 'true'],
            ]), ['x' => 1], null);
            $this->fail('The write should be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("The rule 'b' of the schema 'Book' could not be evaluated", $exception->getDetail());
        }
    }

    public function testDisabledOrBrokenEngineRejectsTheWrite(): void
    {
        $service = $this->createService(
            static fn () => throw new RuntimeException('the cli must not run'),
            true,
            $this->createEmbeddedService(new RuntimeException('Expressions are disabled.'))
        );

        try {
            $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['x' => 1], null);
            $this->fail('The write should be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("The rules of the schema 'Book' could not be evaluated", $exception->getDetail());
        }
    }

    public function testRulesSeeTheFileOfTheElement(): void
    {
        $service = $this->createService(static fn (): bool => true);
        $file = ['contentLength' => 12, 'extension' => 'txt', 'mimeType' => 'text/plain', 'hash' => ['sha256' => 'abc']];

        $service->evaluate($this->schema([['name' => 'a', 'expression' => '1']]), ['a' => 1], ['file' => $file, 'name' => 'x']);
        $service->evaluate($this->schema([['name' => 'a', 'expression' => '1']]), ['a' => 1], null);

        $this->assertSame(['size' => 12, 'mimeType' => 'text/plain', 'extension' => 'txt', 'sha256' => 'abc'], $this->evaluated[0]['file']);
        $this->assertNull($this->evaluated[1]['file']);
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function testRulesAreEvaluatedForNewFiles(): void
    {
        $service = $this->createService(static fn (string $expression, array $parameters): bool|string => $parameters['file']['size'] <= 10 ? true : 'too big');
        $schema = $this->schema([['name' => 'small', 'expression' => 'file.size <= 10']]);

        $service->evaluateFile($schema, ['name' => 'report', 'file' => ['contentLength' => 1]], ['contentLength' => 5, 'extension' => 'pdf', 'mimeType' => 'application/pdf', 'hash' => ['sha256' => 'def']]);

        $this->assertSame('file', $this->evaluated[0]['operation']);
        $this->assertSame(['name' => 'report'], $this->evaluated[0]['document']);
        $this->assertSame(['size' => 5, 'mimeType' => 'application/pdf', 'extension' => 'pdf', 'sha256' => 'def'], $this->evaluated[0]['file']);
        try {
            $service->evaluateFile($schema, ['name' => 'report'], ['contentLength' => 50, 'extension' => 'pdf', 'mimeType' => 'application/pdf', 'hash' => ['sha256' => 'def']]);
            $this->fail('Expected the file to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('too big', $exception->getDetail());
        }
    }

    public function testNestedEmptyObjectsAreEncodedAsObjects(): void
    {
        $service = $this->createService(static fn (): bool => true);

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['meta' => new stdClass(), 'deep' => ['x' => new stdClass()], 'list' => []], null);

        $this->assertSame('{"meta":{},"deep":{"x":{}},"list":[]}', json_encode($this->evaluated[0]['document']));
    }
}
