<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\EmbeddedExpressionService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[Small]
#[CoversClass(EmbeddedExpressionService::class)]
class EmbeddedExpressionServiceTest extends TestCase
{
    /**
     * @return array{EmbeddedExpressionService, stdClass} the service, and an object whose `request` property holds the last request
     */
    private function createService(string $response, bool $enabled = true, bool $available = true, int $maxLength = 1000, ?int $timeout = 100): array
    {
        $configuration = new EmberNexusConfiguration();
        $configuration->setExpressionEnabled($enabled);
        $configuration->setExpressionMaxLength($maxLength);
        $configuration->setExpressionTimeoutInMilliseconds($timeout);
        $spy = new stdClass();
        $spy->request = null;
        $service = new class($configuration, $response, $available, $spy) extends EmbeddedExpressionService {
            public function __construct(EmberNexusConfiguration $configuration, private string $response, private bool $available, private stdClass $spy)
            {
                parent::__construct($configuration);
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            protected function callExtension(string $request): string
            {
                $this->spy->request = $request;

                return $this->response;
            }
        };

        return [$service, $spy];
    }

    public function testRequestContainsExpressionsParametersTimeoutAndStopFlag(): void
    {
        [$service, $spy] = $this->createService('{"results":[{"value":true}]}');

        $service->evaluate(['document.a == 1'], ['document' => ['a' => 1]], true);

        $this->assertIsString($spy->request);
        $this->assertSame(
            ['expressions' => ['document.a == 1'], 'parameters' => ['document' => ['a' => 1]], 'timeoutMs' => 100, 'stopOnNotTrue' => true],
            json_decode($spy->request, true)
        );
    }

    public function testEmptyParametersAreAnObject(): void
    {
        [$service, $spy] = $this->createService('{"results":[]}', timeout: null);

        $service->evaluate([], []);

        $this->assertStringContainsString('"parameters":{}', (string) $spy->request);
        $this->assertStringContainsString('"timeoutMs":0', (string) $spy->request);
    }

    public function testResultsAreValuesAndFailures(): void
    {
        [$service] = $this->createService('{"results":[{"value":true},{"value":null},{"value":{"a":1}},{"error":"boom","kind":"runtime"}]}');

        $results = $service->evaluate(['a', 'b', 'c', 'd'], []);

        $this->assertCount(4, $results);
        $this->assertTrue($results[0]->getValue());
        $this->assertFalse($results[0]->isFailure());
        $this->assertNull($results[1]->getValue());
        $this->assertFalse($results[1]->isFailure());
        $this->assertSame(['a' => 1], $results[2]->getValue());
        $this->assertTrue($results[3]->isFailure());
        $this->assertSame('boom', $results[3]->getError());
        $this->assertSame('runtime', $results[3]->getKind());
    }

    public function testDisabledExpressionsThrow(): void
    {
        [$service] = $this->createService('{"results":[]}', enabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expressions are disabled.');
        $service->evaluate(['true'], []);
    }

    public function testUnavailableExtensionThrows(): void
    {
        [$service] = $this->createService('{"results":[]}', available: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not available');
        $service->evaluate(['true'], []);
    }

    public function testTooLongExpressionsThrow(): void
    {
        [$service] = $this->createService('{"results":[]}', maxLength: 5);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeded max length of 5');
        $service->evaluate(['true == true'], []);
    }

    public function testRequestLevelErrorsThrow(): void
    {
        [$service] = $this->createService('{"results":[],"error":"invalid request: nope"}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid request: nope');
        $service->evaluate(['true'], []);
    }

    public function testInvalidResponseThrows(): void
    {
        [$service] = $this->createService('{"foo":1}');

        $this->expectException(RuntimeException::class);
        $service->evaluate(['true'], []);
    }

    public function testCompileErrorsAreFoundIfTheyHappenForAllUserShapes(): void
    {
        $response = '{"results":[{"value":true},{"error":"unexpected token","kind":"compile"},{"error":"boom","kind":"runtime"}]}';
        [$service, $spy] = $this->createService($response);

        $this->assertSame([1 => 'unexpected token'], $service->findCompileErrors(['true', 'true +', 'document.a.b']));
        $this->assertIsString($spy->request);
        $this->assertStringContainsString('"stopOnNotTrue":false', $spy->request);
    }

    public function testCompileErrorsOfOnlyOneUserShapeAreIgnored(): void
    {
        $responses = ['{"results":[{"error":"mismatched types","kind":"compile"}]}', '{"results":[{"value":true}]}'];
        $configuration = new EmberNexusConfiguration();
        $configuration->setExpressionEnabled(true);
        $configuration->setExpressionMaxLength(1000);
        $service = new class($configuration, $responses) extends EmbeddedExpressionService {
            /** @param list<string> $responses */
            public function __construct(EmberNexusConfiguration $configuration, private array $responses)
            {
                parent::__construct($configuration);
            }

            public function isAvailable(): bool
            {
                return true;
            }

            protected function callExtension(string $request): string
            {
                return (string) array_shift($this->responses);
            }
        };

        $this->assertSame([], $service->findCompileErrors(['user.id != nil']));
    }

    public function testCompileErrorsAreNotSearchedWithoutExpressionsOrExtension(): void
    {
        [$service] = $this->createService('{"results":[{"error":"x","kind":"compile"}]}', enabled: false);
        $this->assertSame([], $service->findCompileErrors(['true +']));
        [$service] = $this->createService('{"results":[{"error":"x","kind":"compile"}]}', available: false);
        $this->assertSame([], $service->findCompileErrors(['true +']));
        [$service] = $this->createService('{"results":[{"error":"x","kind":"compile"}]}');
        $this->assertSame([], $service->findCompileErrors([]));
    }
}
