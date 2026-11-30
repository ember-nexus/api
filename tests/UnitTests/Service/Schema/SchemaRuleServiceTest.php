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
        $this->assertSame('Book', $parameters['type']);
        $this->assertSame(['title' => 'T'], $parameters['document']);
        $this->assertSame('{}', json_encode($parameters['previous']));
        $this->assertSame(['title' => 'T', 'gone' => null], $parameters['changes']);
        $this->assertSame(['id' => self::USER_ID], $parameters['user']);
    }

    public function testUpdateContextMergesTheChanges(): void
    {
        $service = $this->createService(static fn (): bool => true);
        $existing = ['title' => 'T', 'year' => 2000, 'removed' => 'x', 'created' => new DateTimeImmutable('2026-01-31T12:00:00+00:00')];

        $service->evaluate($this->schema([['name' => 'a', 'expression' => 'true']]), ['year' => 2001, 'removed' => null, 'new' => ['a' => 1]], $existing);

        $parameters = $this->evaluated[0];
        $this->assertSame('update', $parameters['operation']);
        $this->assertSame(['title' => 'T', 'year' => 2001, 'created' => '2026-01-31T12:00:00+00:00', 'new' => ['a' => 1]], $parameters['document']);
        $this->assertSame(2000, $parameters['previous']['year']);
        $this->assertSame('x', $parameters['previous']['removed']);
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
}
