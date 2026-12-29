<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Bulk;

use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Service\Bulk\BulkProblemService;
use App\Service\RequestIdService;
use App\Type\Uuid;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

trait BulkTestTrait
{
    /**
     * Builds a service with a stub for every dependency which is not given.
     *
     * @template T of object
     *
     * @param class-string<T>             $class
     * @param array<class-string, object> $dependencies
     *
     * @return T
     */
    private function build(string $class, array $dependencies = []): object
    {
        $arguments = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            /** @var class-string $name */
            $name = $type->getName();
            $arguments[] = $dependencies[$name] ?? (str_contains($name, 'ExceptionFactory')
                ? $this->build($name)
                : $this->createStub($name));
        }

        return new $class(...$arguments);
    }

    private function buildProblemService(): BulkProblemService
    {
        $requestIdService = $this->createStub(RequestIdService::class);
        $requestIdService->method('getRequestId')->willReturn(Uuid::generate());

        return new BulkProblemService(
            $this->createStub(UrlGeneratorInterface::class),
            $requestIdService,
            $this->createStub(LoggerInterface::class),
            $this->build(Server500InternalServerErrorExceptionFactory::class)
        );
    }
}
