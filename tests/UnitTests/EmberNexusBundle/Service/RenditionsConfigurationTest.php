<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EmberNexusBundle\Service;

use EmberNexusBundle\Service\RenditionsConfiguration;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(RenditionsConfiguration::class)]
class RenditionsConfigurationTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function validNameProvider(): array
    {
        return [
            'simple' => ['thumbnail'],
            'with dash' => ['thumbnail-small'],
            'with dot and underscore' => ['preview.v2_final'],
            'starts with digit' => ['1x'],
            'longest' => [str_repeat('a', 64)],
            'near uuid length' => [str_repeat('a', 36)],
        ];
    }

    #[DataProvider('validNameProvider')]
    public function testValidNames(string $name): void
    {
        $this->assertTrue(RenditionsConfiguration::isValidName($name));
        RenditionsConfiguration::assertValidName($name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNameProvider(): array
    {
        return [
            'empty' => [''],
            'upper case' => ['Thumbnail'],
            'leading dash' => ['-thumbnail'],
            'leading dot' => ['.thumbnail'],
            'slash' => ['a/b'],
            'space' => ['a b'],
            'too long' => [str_repeat('a', 65)],
            'base62 id shape' => [str_repeat('a', 37)],
            'hex id without dashes' => [str_repeat('0', 54)],
            'hex id with dashes' => ['0123abcd-0123abcd-0123-0123-0123-0123456789ab-0123456789abcd'],
        ];
    }

    #[DataProvider('invalidNameProvider')]
    public function testInvalidNames(string $name): void
    {
        $this->assertFalse(RenditionsConfiguration::isValidName($name));
        $this->expectException(InvalidArgumentException::class);
        RenditionsConfiguration::assertValidName($name);
    }

    public function testDefaultDefinitionsAreValidAndWithinTheSizeLimit(): void
    {
        foreach (RenditionsConfiguration::DEFAULT_DEFINITIONS as $name => $definition) {
            RenditionsConfiguration::assertValidName($name);
            $this->assertLessThanOrEqual(RenditionsConfiguration::MAX_SIZE_LIMIT, $definition['maxSize']);
        }
    }
}
