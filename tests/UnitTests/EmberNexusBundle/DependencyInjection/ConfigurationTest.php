<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EmberNexusBundle\DependencyInjection;

use EmberNexusBundle\DependencyInjection\Configuration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

#[Small]
#[CoversClass(Configuration::class)]
class ConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    public function testElementAccessDefaults(): void
    {
        $this->assertSame(
            [EmberNexusConfiguration::ELEMENT_ACCESS_MAX_PRINCIPALS => 50],
            $this->process([])[EmberNexusConfiguration::ELEMENT_ACCESS]
        );
    }

    public function testElementAccessNeedsAtLeastOnePrincipal(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::ELEMENT_ACCESS => ['maxPrincipals' => 0]]);
    }

    public function testRenditionDefaultsShipTheThumbnails(): void
    {
        $renditions = $this->process([])[EmberNexusConfiguration::RENDITIONS];

        $this->assertSame(360, $renditions[EmberNexusConfiguration::RENDITIONS_RETRY_AFTER]);
        $this->assertSame(['thumbnail', 'thumbnail-small'], array_keys($renditions[EmberNexusConfiguration::RENDITIONS_DEFINITIONS]));
        $this->assertSame(384, $renditions[EmberNexusConfiguration::RENDITIONS_DEFINITIONS]['thumbnail']['config']['width']);
    }

    public function testRenditionDefinitionsReplaceTheDefaults(): void
    {
        $renditions = $this->process([EmberNexusConfiguration::RENDITIONS => [EmberNexusConfiguration::RENDITIONS_DEFINITIONS => [
            'preview' => ['description' => 'Preview', 'maxSize' => 100, 'config' => ['pages' => 1]],
        ]]])[EmberNexusConfiguration::RENDITIONS];

        $this->assertSame(['preview'], array_keys($renditions[EmberNexusConfiguration::RENDITIONS_DEFINITIONS]));
        $this->assertSame(['pages' => 1], $renditions[EmberNexusConfiguration::RENDITIONS_DEFINITIONS]['preview']['config']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRenditionDefinitions(): iterable
    {
        yield 'invalid name' => [['Thumbnail' => ['maxSize' => 100]]];
        yield 'name which is an element id' => [[str_repeat('a', 37) => ['maxSize' => 100]]];
        yield 'size above 100 MB' => [['preview' => ['maxSize' => 104857601]]];
        yield 'zero size' => [['preview' => ['maxSize' => 0]]];
        yield 'config is no map' => [['preview' => ['config' => 'abc']]];
    }

    /**
     * @param array<string, mixed> $definitions
     */
    #[DataProvider('invalidRenditionDefinitions')]
    public function testInvalidRenditionDefinitionsAreRejected(array $definitions): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::RENDITIONS => [EmberNexusConfiguration::RENDITIONS_DEFINITIONS => $definitions]]);
    }

    public function testRenditionBucketMustDifferFromTheOtherBuckets(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::FILE => [EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET => 'api-storage']]);
    }

    public function testMphfDefaults(): void
    {
        $this->assertSame([
            EmberNexusConfiguration::MPHF_INTERVAL_IN_SECONDS => 86400,
            EmberNexusConfiguration::MPHF_VARIANCE_INTERVAL_IN_SECONDS => 3 * 3600,
            EmberNexusConfiguration::MPHF_OVERLAY_THRESHOLD_IN_ELEMENTS => 100000,
        ], $this->process([])[EmberNexusConfiguration::MPHF]);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function invalidMphfSchedules(): iterable
    {
        yield 'variance bigger than interval' => [['intervalInSeconds' => 100, 'varianceIntervalInSeconds' => 101]];
        yield 'interval longer than 7 days' => [['intervalInSeconds' => 604801, 'varianceIntervalInSeconds' => 10]];
        yield 'zero interval' => [['intervalInSeconds' => 0, 'varianceIntervalInSeconds' => 0]];
        yield 'negative variance' => [['intervalInSeconds' => 100, 'varianceIntervalInSeconds' => -1]];
        yield 'negative threshold' => [['overlayThresholdInElements' => -1]];
    }

    /**
     * @param array<string, int> $mphf
     */
    #[DataProvider('invalidMphfSchedules')]
    public function testInvalidMphfScheduleIsRejected(array $mphf): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::MPHF => $mphf]);
    }

    public function testMphfIntervalOfSevenDaysWithEqualVarianceIsAccepted(): void
    {
        $config = $this->process([EmberNexusConfiguration::MPHF => ['intervalInSeconds' => 604800, 'varianceIntervalInSeconds' => 604800]]);

        $this->assertSame(604800, $config[EmberNexusConfiguration::MPHF][EmberNexusConfiguration::MPHF_VARIANCE_INTERVAL_IN_SECONDS]);
    }

    public function testFileDefaults(): void
    {
        $config = $this->process([]);

        $this->assertSame([
            EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES => 10 * 1024 * 1024 * 1024,
            EmberNexusConfiguration::FILE_UPLOAD_EXPIRES_AFTER_FIRST_REQUEST_IN_SECONDS => 3 * 3600,
            EmberNexusConfiguration::FILE_UPLOAD_CHUNK_DIGITS_LENGTH => 4,
            EmberNexusConfiguration::FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES => 5 * 1024 * 1024,
            EmberNexusConfiguration::FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES => 101 * 1024 * 1024,
            EmberNexusConfiguration::FILE_EXPIRED_UPLOAD_CAN_BE_DELETED_AFTER_EXPIRATION_IN_SECONDS => 3600,
            EmberNexusConfiguration::FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS => 10800,
            EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET => 'api-storage',
            EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET => 'api-upload',
            EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET => 'api-renditions',
            EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVELS => 3,
            EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVEL_LENGTH => 2,
            EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVELS => 2,
            EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVEL_LENGTH => 2,
            EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS => 16,
        ], $config[EmberNexusConfiguration::FILE]);
    }

    public function testFileValuesCanBeOverwritten(): void
    {
        $config = $this->process([
            EmberNexusConfiguration::FILE => [
                EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES => 1024,
                EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET => 'my-storage',
                EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET => 'my-upload',
                EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS => 32,
            ],
        ]);

        $this->assertSame(1024, $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES]);
        $this->assertSame('my-storage', $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET]);
        $this->assertSame('my-upload', $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET]);
        $this->assertSame(32, $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS]);
        // untouched options keep their default
        $this->assertSame(4, $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_UPLOAD_CHUNK_DIGITS_LENGTH]);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function invalidFileValuesProvider(): array
    {
        return [
            'max file size of 0' => [EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES, 0],
            'negative upload expiration' => [EmberNexusConfiguration::FILE_UPLOAD_EXPIRES_AFTER_FIRST_REQUEST_IN_SECONDS, -1],
            'chunk digits length of 0' => [EmberNexusConfiguration::FILE_UPLOAD_CHUNK_DIGITS_LENGTH, 0],
            'negative minimum chunk size' => [EmberNexusConfiguration::FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES, -1],
            'maximum chunk size of 0' => [EmberNexusConfiguration::FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES, 0],
            'negative grace period of expired uploads' => [EmberNexusConfiguration::FILE_EXPIRED_UPLOAD_CAN_BE_DELETED_AFTER_EXPIRATION_IN_SECONDS, -1],
            'negative retention of finished uploads' => [EmberNexusConfiguration::FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS, -1],
            'storage bucket without levels' => [EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVELS, 0],
            'storage bucket level length of 0' => [EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVEL_LENGTH, 0],
            'upload bucket without levels' => [EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVELS, 0],
            'upload bucket level length of 0' => [EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVEL_LENGTH, 0],
            'max host connections of 0' => [EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS, 0],
            'max host connections of 1' => [EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS, 1],
        ];
    }

    #[DataProvider('invalidFileValuesProvider')]
    public function testInvalidFileValuesAreRejected(string $option, int $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(sprintf('ember_nexus.file.%s', $option));

        $this->process([EmberNexusConfiguration::FILE => [$option => $value]]);
    }

    public function testNonIntegerFileValueIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([EmberNexusConfiguration::FILE => [EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES => 'big']]);
    }

    public function testUnknownFileOptionIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([EmberNexusConfiguration::FILE => ['unknownOption' => 1]]);
    }

    public function testSearchDefaults(): void
    {
        $config = $this->process([]);

        $this->assertSame([EmberNexusConfiguration::SEARCH_EXPLAIN_FAILURES => true], $config[EmberNexusConfiguration::SEARCH]);
    }

    public function testSearchExplainFailuresCanBeDisabled(): void
    {
        $config = $this->process([EmberNexusConfiguration::SEARCH => [EmberNexusConfiguration::SEARCH_EXPLAIN_FAILURES => false]]);

        $this->assertFalse($config[EmberNexusConfiguration::SEARCH][EmberNexusConfiguration::SEARCH_EXPLAIN_FAILURES]);
    }

    public function testExpressionDefaults(): void
    {
        $config = $this->process([]);

        $this->assertSame([
            EmberNexusConfiguration::EXPRESSION_WARNING_LENGTH => 512,
            EmberNexusConfiguration::EXPRESSION_MAX_LENGTH => 10 * 1024,
            EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => 5000,
            EmberNexusConfiguration::EXPRESSION_MAX_GEO_POSITIONS => 1000,
        ], $config[EmberNexusConfiguration::EXPRESSION]);
    }

    public function testExpressionsCanNotBeDisabled(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([EmberNexusConfiguration::EXPRESSION => ['enabled' => false]]);
    }

    public function testEmbeddingDefaults(): void
    {
        $config = $this->process([]);

        $this->assertSame([EmberNexusConfiguration::EMBEDDING_PROVIDERS => []], $config[EmberNexusConfiguration::EMBEDDING]);
    }

    public function testEmbeddingProviderDefaultsAreAdded(): void
    {
        $config = $this->process([EmberNexusConfiguration::EMBEDDING => [EmberNexusConfiguration::EMBEDDING_PROVIDERS => [
            'local-model_1' => ['url' => 'http://tei/v1/embeddings', 'model' => 'm', 'dimensions' => 384],
        ]]]);

        $this->assertSame([
            'local-model_1' => [
                'url' => 'http://tei/v1/embeddings',
                'model' => 'm',
                'dimensions' => 384,
                'apiKey' => null,
                'sendDimensions' => false,
                'batch' => true,
                'batchSize' => 32,
                'concurrency' => 4,
                'timeoutInSeconds' => 30,
                'caFile' => null,
            ],
        ], $config[EmberNexusConfiguration::EMBEDDING][EmberNexusConfiguration::EMBEDDING_PROVIDERS]);
    }

    public static function invalidEmbeddingProviderProvider(): array
    {
        return [
            'missing url' => [['x' => ['model' => 'm', 'dimensions' => 3]]],
            'missing model' => [['x' => ['url' => 'http://a', 'dimensions' => 3]]],
            'missing dimensions' => [['x' => ['url' => 'http://a', 'model' => 'm']]],
            'zero dimensions' => [['x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 0]]],
            'zero batch size' => [['x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 3, 'batchSize' => 0]]],
            'zero concurrency' => [['x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 3, 'concurrency' => 0]]],
            'zero timeout' => [['x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 3, 'timeoutInSeconds' => 0]]],
            'invalid name' => [['-x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 3]]],
            'unknown key' => [['x' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 3, 'unknown' => 1]]],
        ];
    }

    #[DataProvider('invalidEmbeddingProviderProvider')]
    public function testInvalidEmbeddingProvidersAreRejected(array $providers): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([EmberNexusConfiguration::EMBEDDING => [EmberNexusConfiguration::EMBEDDING_PROVIDERS => $providers]]);
    }

    public function testExpressionTimeoutCanBeOverwritten(): void
    {
        $config = $this->process([
            EmberNexusConfiguration::EXPRESSION => [
                EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => 1000,
            ],
        ]);

        $this->assertSame(1000, $config[EmberNexusConfiguration::EXPRESSION][EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS]);
    }

    public function testExpressionTimeoutCanBeSetToNull(): void
    {
        $config = $this->process([
            EmberNexusConfiguration::EXPRESSION => [
                EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => null,
            ],
        ]);

        $this->assertNull($config[EmberNexusConfiguration::EXPRESSION][EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS]);
    }

    public function testPageSizeMinimumIsEnforced(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([EmberNexusConfiguration::PAGE_SIZE => [EmberNexusConfiguration::PAGE_SIZE_MIN => 0]]);
    }

    public function testStorageAndUploadBucketCanDifferWithSameName(): void
    {
        $config = $this->process([
            EmberNexusConfiguration::FILE => [
                EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET => 'bucket-a',
                EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET => 'bucket-b',
            ],
        ]);

        $this->assertSame('bucket-a', $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET]);
        $this->assertSame('bucket-b', $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET]);
    }

    public function testSameStorageAndUploadBucketNameIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(sprintf(
            '"%s" and "%s" must not be the same bucket name.',
            EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET,
            EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET
        ));

        $this->process([
            EmberNexusConfiguration::FILE => [
                EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET => 'same-bucket',
                EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET => 'same-bucket',
            ],
        ]);
    }

    public function testDefaultBucketNamesAreNotRejectedAsEqual(): void
    {
        $config = $this->process([]);

        $this->assertNotSame(
            $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET],
            $config[EmberNexusConfiguration::FILE][EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET]
        );
    }

    public function testRolesDefaultToAnAdminRoleWithTheWildcard(): void
    {
        $this->assertSame(
            ['admin' => [EmberNexusConfiguration::ROLES_CAPABILITIES => ['*']]],
            $this->process([])[EmberNexusConfiguration::ROLES]
        );
    }

    public function testRolesReplaceTheDefaultRolesCompletely(): void
    {
        $roles = $this->process([EmberNexusConfiguration::ROLES => [
            'indexer' => [EmberNexusConfiguration::ROLES_CAPABILITIES => ['index.manage']],
        ]])[EmberNexusConfiguration::ROLES];

        $this->assertSame(['indexer' => [EmberNexusConfiguration::ROLES_CAPABILITIES => ['index.manage']]], $roles);
    }

    public function testRolesCanBeEmpty(): void
    {
        $this->assertSame([], $this->process([EmberNexusConfiguration::ROLES => []])[EmberNexusConfiguration::ROLES]);
    }

    public function testRoleNamesKeepDashes(): void
    {
        $roles = $this->process([EmberNexusConfiguration::ROLES => [
            'role-manager' => [EmberNexusConfiguration::ROLES_CAPABILITIES => ['role.assign']],
        ]])[EmberNexusConfiguration::ROLES];

        $this->assertSame(['role-manager'], array_keys($roles));
    }

    public function testRoleWithoutCapabilitiesIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::ROLES => ['empty' => []]]);
    }

    public function testRoleWithoutAnyCapabilityEntriesIsAllowed(): void
    {
        $roles = $this->process([EmberNexusConfiguration::ROLES => ['empty' => [EmberNexusConfiguration::ROLES_CAPABILITIES => []]]])[EmberNexusConfiguration::ROLES];
        $this->assertSame(['empty' => [EmberNexusConfiguration::ROLES_CAPABILITIES => []]], $roles);
    }

    public function testRolesCanReferenceEveryBuiltInCapability(): void
    {
        $roles = $this->process([EmberNexusConfiguration::ROLES => [
            'everything' => [EmberNexusConfiguration::ROLES_CAPABILITIES => EmberNexusConfiguration::BUILT_IN_CAPABILITIES],
        ]])[EmberNexusConfiguration::ROLES];

        $this->assertSame(EmberNexusConfiguration::BUILT_IN_CAPABILITIES, $roles['everything'][EmberNexusConfiguration::ROLES_CAPABILITIES]);
    }

    /**
     * @param list<mixed> $capabilities
     */
    #[DataProvider('invalidCapabilitiesProvider')]
    public function testUnknownCapabilitiesAreRejected(array $capabilities): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::ROLES => [
            'broken' => [EmberNexusConfiguration::ROLES_CAPABILITIES => $capabilities],
        ]]);
    }

    /**
     * @return array<string, array{list<mixed>}>
     */
    public static function invalidCapabilitiesProvider(): array
    {
        return [
            'unknown capability' => [['does.not.exist']],
            'partial wildcard' => [['index.*']],
            'prefixed wildcard' => [['*.manage']],
            'unknown next to known' => [['index.manage', 'does.not.exist']],
            'not a string' => [[1]],
        ];
    }

    #[DataProvider('invalidRoleNamesProvider')]
    public function testInvalidRoleNamesAreRejected(string $roleName): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([EmberNexusConfiguration::ROLES => [
            $roleName => [EmberNexusConfiguration::ROLES_CAPABILITIES => []],
        ]]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRoleNamesProvider(): array
    {
        return [
            'with space' => ['my role'],
            'with slash' => ['my/role'],
            'with dot' => ['my.role'],
            'leading dash' => ['-role'],
        ];
    }

    public function testRegisterDefaultRolesDefaultToAnEmptyList(): void
    {
        $this->assertSame([], $this->process([])[EmberNexusConfiguration::REGISTER][EmberNexusConfiguration::REGISTER_DEFAULT_ROLES]);
    }

    public function testRegisterDefaultRolesMustBeDefinedRoles(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage("Default role 'member' of the registration is not defined in the roles of the configuration; defined roles are: admin.");
        $this->process([EmberNexusConfiguration::REGISTER => [EmberNexusConfiguration::REGISTER_DEFAULT_ROLES => ['member']]]);
    }

    public function testRegisterDefaultRolesAreRejectedIfNoRolesAreDefined(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('defined roles are: none.');
        $this->process([
            EmberNexusConfiguration::ROLES => [],
            EmberNexusConfiguration::REGISTER => [EmberNexusConfiguration::REGISTER_DEFAULT_ROLES => ['admin']],
        ]);
    }

    public function testRegisterDefaultRolesAcceptDefinedRoles(): void
    {
        $processed = $this->process([
            EmberNexusConfiguration::ROLES => ['member' => [EmberNexusConfiguration::ROLES_CAPABILITIES => []]],
            EmberNexusConfiguration::REGISTER => [EmberNexusConfiguration::REGISTER_DEFAULT_ROLES => ['member']],
        ]);
        $this->assertSame(['member'], $processed[EmberNexusConfiguration::REGISTER][EmberNexusConfiguration::REGISTER_DEFAULT_ROLES]);
    }
}
