<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(BuiltInSchemaProvider::class)]
class BuiltInSchemaProviderTest extends TestCase
{
    use ProphecyTrait;

    private function createProvider(string $uniqueIdentifier = 'email'): BuiltInSchemaProvider
    {
        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getRegisterUniqueIdentifier()->willReturn($uniqueIdentifier);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    public function testBuiltInTypes(): void
    {
        $all = $this->createProvider()->getAll();

        foreach (['User', 'Token', 'Upload', 'Group', 'SavedSearch', 'Schema', 'SchemaRevision', 'Migration'] as $label) {
            $this->assertArrayHasKey($label, $all);
            $this->assertSame(ElementKind::NODE, $all[$label]->getKind());
            $this->assertTrue($all[$label]->isBuiltIn());
        }
        $this->assertSame(ElementKind::RELATION, $all['HAS_REVISION']->getKind());
        $this->assertNull($this->createProvider()->get('Book'));
    }

    public function testDefinitionsAreBuiltOnce(): void
    {
        $provider = $this->createProvider();

        $this->assertSame($provider->getAll(), $provider->getAll());
    }

    public function testUserSchemaFollowsTheConfiguredUniqueIdentifier(): void
    {
        $user = $this->createProvider('username')->get('User');

        $this->assertSame(SchemaMode::PARTIAL, $user?->getMode());
        $this->assertSame(['username' => ['type' => 'string', 'required' => false, 'index' => 'exact']], $user->getProperties());
    }

    public function testTypesWithoutPropertiesAreAuto(): void
    {
        $this->assertSame(SchemaMode::AUTO, $this->createProvider()->get('Group')?->getMode());
        $this->assertSame(SchemaMode::PARTIAL, $this->createProvider()->get('Upload')?->getMode());
    }

    public function testTheTokenDeclaresWhatTheApiWrites(): void
    {
        $properties = $this->createProvider()->get('Token')?->getProperties() ?? [];

        $this->assertSame(['name', 'hash', 'expirationDate', 'state', 'capabilities'], array_keys($properties));
        $this->assertSame('datetime', $properties['expirationDate']['type']);
        $this->assertSame('internal', $properties['hash']['visibility']);
        $this->assertSame(['ACTIVE', 'REVOKED', 'EXPIRED'], $properties['state']['enum']);
        // tokens of older versions don't have all of them, so nothing is required
        $this->assertSame([false], array_values(array_unique(array_column($properties, 'required'))));
    }

    public function testTheUploadHidesItsMachineState(): void
    {
        $properties = $this->createProvider()->get('Upload')?->getProperties() ?? [];

        foreach (['chunkIds', 'lastChunkId', 'hashState'] as $name) {
            $this->assertSame('internal', $properties[$name]['visibility'], $name);
        }
        $this->assertSame('datetime', $properties['expires']['type']);
        $this->assertTrue($properties['uploadOffset']['required']);
        $this->assertFalse($properties['finalizationError']['required']);
        $this->assertArrayNotHasKey('visibility', $properties['uploadOffset']);
    }

    public function testNoBuiltInPropertyStartsWithAnUnderscore(): void
    {
        foreach ($this->createProvider()->getAll() as $schema) {
            foreach (array_keys($schema->getProperties()) as $name) {
                $this->assertStringStartsNotWith('_', (string) $name);
            }
        }
    }

    public function testTheMigrationDeclaresItsLifecycle(): void
    {
        $properties = $this->createProvider()->get('Migration')?->getProperties() ?? [];

        $this->assertSame(['schemaName', 'kind', 'schemaVersion', 'status', 'stepCount', 'queuedAt', 'startedAt', 'finishedAt', 'error'], array_keys($properties));
        $this->assertSame('string', $properties['startedAt']['type']);
        $this->assertFalse($properties['error']['required']);
    }

    public function testManagedLabels(): void
    {
        $provider = $this->createProvider();

        $this->assertTrue($provider->isManagedLabel('Schema'));
        $this->assertTrue($provider->isManagedLabel('SchemaRevision'));
        $this->assertTrue($provider->isManagedLabel('Migration'));
        $this->assertFalse($provider->isManagedLabel('User'));
        $this->assertFalse($provider->isManagedLabel(null));
    }

    public function testEffectiveDefinitionOfAnUnknownTypeIsTheStoredOne(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['a' => ['type' => 'string']]);

        $effective = $this->createProvider()->getEffectiveDefinition($stored);

        $this->assertSame(['a', ...array_keys(BuiltInSchemaProvider::DEFAULT_PROPERTIES)], array_keys($effective->getProperties()));
        $this->assertSame(['type' => 'string'], $effective->getProperties()['a']);
    }

    public function testEffectiveDefinitionOfABuiltInTypeIsStrictedByTheCode(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::AUTO, [
            'email' => ['type' => 'string', 'required' => false],
            'age' => ['type' => 'integer', 'required' => false],
        ]);

        $effective = $this->createProvider()->getEffectiveDefinition($stored);

        $this->assertSame(SchemaMode::PARTIAL, $effective->getMode());
        $this->assertSame('string', $effective->getProperties()['email']['type'], 'the built-in property wins');
        $this->assertFalse($effective->getProperties()['email']['required']);
        $this->assertSame('integer', $effective->getProperties()['age']['type'], 'extensions are kept');
    }

    public function testEffectiveDefinitionKeepsAStricterStoredMode(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::STRICT);

        $this->assertSame(SchemaMode::STRICT, $this->createProvider()->getEffectiveDefinition($stored)->getMode());
    }

    public function testPlacementAndIndicesOfTheStoredDefinitionAreKept(): void
    {
        $placement = ['roles' => ['scalar' => 'mongodb']];
        $indices = ['neo4j' => [['name' => 'byAge', 'type' => 'range', 'properties' => ['age']]]];
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::PARTIAL, ['age' => ['type' => 'integer', 'required' => false]], placement: $placement, indices: $indices);
        $provider = $this->createProvider();

        foreach ([$provider->getEffectiveDefinition($stored), $provider->applyToStored($provider->get('User') ?? $this->fail(), $stored)] as $definition) {
            $this->assertSame($placement, $definition->getPlacement());
            $this->assertSame($indices, $definition->getIndices());
        }
    }

    public function testBuiltInOfAnotherKindIsIgnored(): void
    {
        $stored = new SchemaDefinition(ElementKind::RELATION, 'User');

        $effective = $this->createProvider()->getEffectiveDefinition($stored);

        $this->assertSame(array_keys(BuiltInSchemaProvider::DEFAULT_PROPERTIES), array_keys($effective->getProperties()), 'no properties of the built-in type of the other kind');
    }

    public function testSettingsWhichTheClientLeavesOutAreReconciled(): void
    {
        $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
            'mode' => SchemaMode::PARTIAL,
            'properties' => ['email' => ['type' => 'string', 'required' => false]],
            'files' => null,
        ]);
        $this->addToAssertionCount(1);
    }

    public function testContradictionsNameTheBuiltInDefinition(): void
    {
        try {
            $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
                'mode' => SchemaMode::PARTIAL,
                'properties' => ['email' => ['type' => 'integer', 'required' => false]],
                'files' => null,
            ]);
            $this->fail('Expected a conflict.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("'email'", $exception->getDetail());
            $this->assertStringContainsString('"index":"exact"', $exception->getDetail());
        }
    }

    public function testSettingsWhichTheBuiltInDefinitionDoesNotHaveConflict(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
            'mode' => SchemaMode::PARTIAL,
            'properties' => ['email' => ['type' => 'string', 'required' => true]],
            'files' => null,
        ]);
    }

    public function testExtensionsAreAccepted(): void
    {
        $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
            'mode' => SchemaMode::PARTIAL,
            'properties' => [
                'email' => ['required' => false, 'type' => 'string', 'index' => 'exact'],
                'age' => ['type' => 'integer', 'required' => false],
            ],
            'files' => null,
        ]);
        $this->addToAssertionCount(1);
    }

    public function testChangingABuiltInPropertyIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        try {
            $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
                'mode' => SchemaMode::PARTIAL,
                'properties' => ['email' => ['type' => 'string', 'required' => true]],
                'files' => null,
            ]);
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("The property 'email' of the built-in schema 'User'", $exception->getDetail());

            throw $exception;
        }
    }

    public function testWeakeningTheModeIsRejected(): void
    {
        try {
            $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null]);
            $this->fail('Expected the mode to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("at least the mode 'partial'", $exception->getDetail());
        }
    }

    public function testInternalVisibilityIsReservedForBuiltInSchemas(): void
    {
        foreach (['User', 'Book'] as $type) {
            try {
                $this->createProvider()->assertNoConflicts($type, ElementKind::NODE, [
                    'mode' => SchemaMode::PARTIAL,
                    'properties' => ['secret' => ['type' => 'string', 'required' => false, 'visibility' => 'internal']],
                    'files' => null,
                ]);
                $this->fail('Expected internal to be rejected.');
            } catch (Client400BadContentException $exception) {
                $this->assertStringContainsString("The visibility of the property 'secret' can not be internal", $exception->getDetail());
            }
        }
        $this->createProvider()->assertNoConflicts('Book', ElementKind::NODE, [
            'mode' => SchemaMode::PARTIAL,
            'properties' => ['secret' => ['type' => 'string', 'required' => false, 'visibility' => 'hidden']],
            'files' => null,
        ]);
        $this->addToAssertionCount(1);
    }

    public function testSchemasOfOtherTypesHaveNoConflicts(): void
    {
        $this->createProvider()->assertNoConflicts('Book', ElementKind::NODE, ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null]);
        $this->createProvider()->assertNoConflicts('User', ElementKind::RELATION, ['mode' => SchemaMode::AUTO, 'properties' => [], 'files' => null]);
        $this->addToAssertionCount(1);
    }

    public function testApplyToStoredWithoutStoredSchemaIsTheBuiltIn(): void
    {
        $provider = $this->createProvider();
        $builtIn = $provider->get('User');
        $this->assertNotNull($builtIn);

        $this->assertSame($builtIn, $provider->applyToStored($builtIn, null));
    }

    public function testApplyToStoredRepairsBuiltInPropertiesAndKeepsExtensions(): void
    {
        $provider = $this->createProvider();
        $builtIn = $provider->get('User');
        $this->assertNotNull($builtIn);
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::AUTO, [
            'email' => ['type' => 'string', 'required' => false],
            'age' => ['type' => 'integer', 'required' => false],
        ], ['maxSize' => 5], 4, true);

        $repaired = $provider->applyToStored($builtIn, $stored);

        $this->assertSame(SchemaMode::PARTIAL, $repaired->getMode());
        $this->assertSame('string', $repaired->getProperties()['email']['type']);
        $this->assertArrayHasKey('age', $repaired->getProperties());
        $this->assertSame(['maxSize' => 5], $repaired->getFiles());
        $this->assertSame(4, $repaired->getVersion());
    }

    public function testDefaultPropertiesArePartOfEveryEffectiveDefinition(): void
    {
        $provider = $this->createProvider();

        foreach ([new SchemaDefinition(ElementKind::NODE, 'Book'), new SchemaDefinition(ElementKind::RELATION, 'WROTE'), new SchemaDefinition(ElementKind::NODE, 'User')] as $stored) {
            $effective = $provider->getEffectiveDefinition($stored);
            foreach (BuiltInSchemaProvider::DEFAULT_PROPERTIES as $name => $definition) {
                $this->assertSame($definition, $effective->getProperties()[$name], $stored->getName().'.'.$name);
            }
        }
        $this->assertSame('datetime', BuiltInSchemaProvider::DEFAULT_PROPERTIES['createdAt']['type']);
        $this->assertSame('elementId', BuiltInSchemaProvider::DEFAULT_PROPERTIES['createdBy']['type']);
        $this->assertSame(SchemaMode::AUTO, $provider->getEffectiveDefinition(new SchemaDefinition(ElementKind::NODE, 'Book'))->getMode());
    }

    public function testTheIndexOfADefaultPropertyIsKeptInTheEffectiveDefinition(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['createdAt' => ['type' => 'datetime', 'required' => false, 'index' => 'exact']]);

        $effective = $this->createProvider()->getEffectiveDefinition($stored);

        $this->assertSame(['type' => 'datetime', 'required' => false, 'index' => 'exact'], $effective->getProperties()['createdAt']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function redefinedDefaultProperties(): iterable
    {
        yield 'created type' => ['createdAt', ['type' => 'string', 'required' => false]];
        yield 'updated required' => ['updatedAt', ['type' => 'datetime', 'required' => true]];
        yield 'createdBy type' => ['createdBy', ['type' => 'string', 'required' => false]];
        yield 'updatedBy maxLength' => ['updatedBy', ['type' => 'elementId', 'required' => false, 'maxLength' => 10]];
        yield 'created placement' => ['createdAt', ['type' => 'datetime', 'required' => false, 'storage' => 'document']];
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('redefinedDefaultProperties')]
    public function testRedefiningADefaultPropertyIsRejected(string $name, array $property): void
    {
        foreach (['Book', 'User'] as $type) {
            try {
                $this->createProvider()->assertNoConflicts($type, ElementKind::NODE, ['mode' => SchemaMode::PARTIAL, 'properties' => [$name => $property], 'files' => null]);
                $this->fail('Expected a conflict.');
            } catch (Client400BadContentException $exception) {
                $this->assertStringContainsString(sprintf("The property '%s' is set by the API", $name), $exception->getDetail());
            }
        }
    }

    public function testAnIndexCanBeAddedToDefaultPropertiesAndBuiltInProperties(): void
    {
        $provider = $this->createProvider();
        $provider->assertNoConflicts('Book', ElementKind::NODE, ['mode' => SchemaMode::PARTIAL, 'properties' => [
            'createdAt' => ['type' => 'datetime', 'required' => false, 'index' => 'exact'],
            'createdBy' => ['type' => 'elementId', 'required' => false, 'index' => 'exact'],
        ], 'files' => null]);
        $provider->assertNoConflicts('SavedSearch', ElementKind::NODE, ['mode' => SchemaMode::PARTIAL, 'properties' => [
            'query' => ['type' => 'object', 'required' => false, 'index' => 'exact'],
        ], 'files' => null]);
        $this->addToAssertionCount(1);
    }

    public function testTheIndexOfABuiltInDefinitionCanNotBeChanged(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, ['mode' => SchemaMode::PARTIAL, 'properties' => ['email' => ['type' => 'string', 'required' => false, 'index' => 'fulltext']], 'files' => null]);
    }

    public function testTheIndexOfAClientIsKeptOnBuiltInProperties(): void
    {
        $provider = $this->createProvider();
        $stored = new SchemaDefinition(ElementKind::NODE, 'SavedSearch', SchemaMode::PARTIAL, ['query' => ['type' => 'object', 'required' => false, 'index' => 'exact']]);

        $this->assertSame('exact', $provider->getEffectiveDefinition($stored)->getProperties()['query']['index']);
        $this->assertSame('exact', $provider->applyToStored($provider->get('SavedSearch') ?? $this->fail(), $stored)->getProperties()['query']['index']);
    }
}
