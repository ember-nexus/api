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
        $this->assertSame(['username' => ['type' => 'keyword', 'required' => false, 'nullable' => false]], $user->getProperties());
    }

    public function testTypesWithoutPropertiesAreAuto(): void
    {
        $this->assertSame(SchemaMode::AUTO, $this->createProvider()->get('Upload')?->getMode());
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

        $this->assertSame($stored, $this->createProvider()->getEffectiveDefinition($stored));
    }

    public function testEffectiveDefinitionOfABuiltInTypeIsStrictedByTheCode(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::AUTO, [
            'email' => ['type' => 'string', 'required' => false, 'nullable' => true],
            'age' => ['type' => 'integer', 'required' => false, 'nullable' => false],
        ]);

        $effective = $this->createProvider()->getEffectiveDefinition($stored);

        $this->assertSame(SchemaMode::PARTIAL, $effective->getMode());
        $this->assertSame('keyword', $effective->getProperties()['email']['type'], 'the built-in property wins');
        $this->assertFalse($effective->getProperties()['email']['required']);
        $this->assertSame('integer', $effective->getProperties()['age']['type'], 'extensions are kept');
    }

    public function testEffectiveDefinitionKeepsAStricterStoredMode(): void
    {
        $stored = new SchemaDefinition(ElementKind::NODE, 'User', SchemaMode::STRICT);

        $this->assertSame(SchemaMode::STRICT, $this->createProvider()->getEffectiveDefinition($stored)->getMode());
    }

    public function testBuiltInOfAnotherKindIsIgnored(): void
    {
        $stored = new SchemaDefinition(ElementKind::RELATION, 'User');

        $this->assertSame($stored, $this->createProvider()->getEffectiveDefinition($stored));
    }

    public function testExtensionsAreAccepted(): void
    {
        $this->createProvider()->assertNoConflicts('User', ElementKind::NODE, [
            'mode' => SchemaMode::PARTIAL,
            'properties' => [
                'email' => ['required' => false, 'nullable' => false, 'type' => 'keyword'],
                'age' => ['type' => 'integer', 'required' => false, 'nullable' => false],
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
                'properties' => ['email' => ['type' => 'string', 'required' => true, 'nullable' => false]],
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
            'email' => ['type' => 'string', 'required' => false, 'nullable' => false],
            'age' => ['type' => 'integer', 'required' => false, 'nullable' => false],
        ], ['maxSize' => 5], 4, true);

        $repaired = $provider->applyToStored($builtIn, $stored);

        $this->assertSame(SchemaMode::PARTIAL, $repaired->getMode());
        $this->assertSame('keyword', $repaired->getProperties()['email']['type']);
        $this->assertArrayHasKey('age', $repaired->getProperties());
        $this->assertSame(['maxSize' => 5], $repaired->getFiles());
        $this->assertSame(4, $repaired->getVersion());
    }
}
