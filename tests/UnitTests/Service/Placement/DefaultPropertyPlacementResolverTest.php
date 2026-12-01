<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Placement;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Placement\DefaultPropertyPlacementResolver;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(DefaultPropertyPlacementResolver::class)]
class DefaultPropertyPlacementResolverTest extends TestCase
{
    use ProphecyTrait;

    private function createBuiltInSchemaProvider(): BuiltInSchemaProvider
    {
        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getRegisterUniqueIdentifier()->willReturn('email');
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    private function createLayoutService(): StorageLayoutService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn(null);
        $schemaService->getStored(Argument::any())->willReturn(null);

        return new StorageLayoutService($schemaService->reveal());
    }

    #[DataProvider('searchProvider')]
    public function testIsIncludedInSearch(?string $type, string $property, bool $expected): void
    {
        $this->assertSame($expected, (new DefaultPropertyPlacementResolver($this->createLayoutService(), $this->createBuiltInSchemaProvider()))->isIncludedInSearch($type, $property));
    }

    /**
     * @return iterable<string, array{string|null, string, bool}>
     */
    public static function searchProvider(): iterable
    {
        yield 'ordinary property' => ['Book', 'title', true];
        yield 'name' => ['Book', 'name', true];
        yield 'property of an unknown type' => [null, 'title', true];
        yield 'internal property' => ['Book', '_secret', false];
        yield 'internal property of a user' => ['User', '_passwordHash', false];
        yield 'roles of a user' => ['User', '_roles', false];
        yield 'internal token hash' => ['Token', '_tokenHash', false];
        yield 'steps of a migration' => ['Migration', '_steps', false];
        yield 'definition of a revision' => ['SchemaRevision', '_before', false];
        yield 'search access of groups' => ['Book', '_groupsWithSearchAccess', true];
        yield 'search access of users' => ['Book', '_usersWithSearchAccess', true];
        yield 'search access on a relation' => ['OWNS', '_usersWithSearchAccess', true];
        yield 'hash of a token' => ['Token', 'hash', false];
        yield 'internal property of a built-in schema' => ['Upload', 'hashState', false];
        yield 'public property of a built-in schema' => ['Upload', 'uploadOffset', true];
        yield 'hash of anything else, e.g. of a file' => ['Data', 'hash', true];
        yield 'query of a saved search' => ['SavedSearch', 'query', false];
        yield 'query of anything else' => ['Book', 'query', true];
        yield 'definition of a schema' => ['Schema', 'properties', false];
        yield 'files of a schema' => ['Schema', 'files', false];
        yield 'rules of a schema' => ['Schema', 'rules', false];
        yield 'name of a schema' => ['Schema', 'name', true];
        yield 'schema property of another type' => ['Book', 'properties', true];
    }
}
