<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Type\Schema\SchemaDefinition;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use stdClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The documentation shows the built-in schemas from the recordings in tests/Recordings/built-in-schemas, one file and
 * one page per type. The test fails if they are stale, `FIX_BUILT_IN_SCHEMAS=1` writes them anew.
 */
#[Small]
#[CoversClass(BuiltInSchemaProvider::class)]
class BuiltInSchemaRecordingsTest extends TestCase
{
    use ProphecyTrait;

    private const string RECORDINGS = __DIR__.'/../../../Recordings/built-in-schemas/';
    private const string PAGES = __DIR__.'/../../../../docs/src/data/pages/03-reference/05-schemas/07-built-in-schemas/';

    /**
     * @return array<string, SchemaDefinition>
     */
    private function getBuiltInSchemas(): array
    {
        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getRegisterUniqueIdentifier()->willReturn('email');
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return (new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal())))->getAll();
    }

    private function render(SchemaDefinition $schema): string
    {
        $definition = $schema->getDefinitionAsArray();
        // like the API, which returns an empty object for schemas without properties
        $definition['properties'] = [] === $definition['properties'] ? new stdClass() : $definition['properties'];

        return \Safe\json_encode(['name' => $schema->getName(), 'kind' => $schema->getKind()->value, ...$definition], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    public function testRecordingsOfTheBuiltInSchemasAreUpToDate(): void
    {
        $fix = false !== getenv('FIX_BUILT_IN_SCHEMAS') && '' !== getenv('FIX_BUILT_IN_SCHEMAS');
        $expectedFiles = [];
        foreach ($this->getBuiltInSchemas() as $name => $schema) {
            $file = self::RECORDINGS.$name.'.json';
            $expectedFiles[] = $name.'.json';
            if ($fix) {
                \Safe\file_put_contents($file, $this->render($schema));
            }
            $this->assertFileExists($file, sprintf('Run the unit tests with FIX_BUILT_IN_SCHEMAS=1 to create the recording of %s.', $name));
            $this->assertSame($this->render($schema), \Safe\file_get_contents($file), sprintf('The recording of %s is stale, run the unit tests with FIX_BUILT_IN_SCHEMAS=1.', $name));
        }
        $files = array_values(array_filter(\Safe\scandir(self::RECORDINGS), static fn (string $file): bool => str_ends_with($file, '.json')));
        sort($expectedFiles);
        sort($files);
        $this->assertSame($expectedFiles, $files, 'Recordings of types which are not built-in anymore have to be removed.');
    }

    public function testEveryBuiltInSchemaHasADocumentationPage(): void
    {
        if (!is_dir(self::PAGES)) {
            $this->markTestSkipped('The documentation is not part of this checkout.');
        }
        $pages = implode("\n", array_map(static fn (string $file): string => \Safe\file_get_contents(self::PAGES.$file), array_values(array_filter(\Safe\scandir(self::PAGES), static fn (string $file): bool => str_ends_with($file, '.mdx')))));
        foreach (array_keys($this->getBuiltInSchemas()) as $name) {
            $this->assertStringContainsString(sprintf("tests/Recordings/built-in-schemas/%s.json'", $name), $pages, sprintf('The built-in schema %s needs a page in the documentation.', $name));
        }
    }
}
