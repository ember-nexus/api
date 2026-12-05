<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EmberNexusBundle\Service;

use EmberNexusBundle\DependencyInjection\Configuration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

#[Small]
#[CoversClass(EmberNexusConfiguration::class)]
class EmberNexusConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function createFromConfig(array $config): EmberNexusConfiguration
    {
        $processedConfiguration = (new Processor())->processConfiguration(new Configuration(), [$config]);

        return EmberNexusConfiguration::createFromConfiguration($processedConfiguration);
    }

    public function testSearchExplainFailuresDefaultsToTrueAndCanBeDisabled(): void
    {
        $this->assertTrue($this->createFromConfig([])->isSearchExplainFailures());
        $this->assertFalse($this->createFromConfig([
            EmberNexusConfiguration::SEARCH => [EmberNexusConfiguration::SEARCH_EXPLAIN_FAILURES => false],
        ])->isSearchExplainFailures());
    }

    public function testFinishedUploadRetentionDefaultsToThreeHoursAndCanBeOverwritten(): void
    {
        $this->assertSame(10800, $this->createFromConfig([])->getFileFinishedUploadRetentionInSeconds());
        $this->assertSame(60, $this->createFromConfig([
            EmberNexusConfiguration::FILE => [EmberNexusConfiguration::FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS => 60],
        ])->getFileFinishedUploadRetentionInSeconds());
    }

    public function testExpressionMaxGeoPositionsDefaultsTo1000AndCanBeOverwritten(): void
    {
        $this->assertSame(1000, $this->createFromConfig([])->getExpressionMaxGeoPositions());
        $this->assertSame(500, $this->createFromConfig([
            EmberNexusConfiguration::EXPRESSION => [EmberNexusConfiguration::EXPRESSION_MAX_GEO_POSITIONS => 500],
        ])->getExpressionMaxGeoPositions());
    }

    public function testExpressionTimeoutDefaultsTo5000Milliseconds(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([]);

        $this->assertSame(5000, $emberNexusConfiguration->getExpressionTimeoutInMilliseconds());
    }

    public function testExpressionTimeoutCanBeOverwritten(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([
            EmberNexusConfiguration::EXPRESSION => [
                EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => 1234,
            ],
        ]);

        $this->assertSame(1234, $emberNexusConfiguration->getExpressionTimeoutInMilliseconds());
    }

    public function testExpressionTimeoutCanBeSetToNull(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([
            EmberNexusConfiguration::EXPRESSION => [
                EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => null,
            ],
        ]);

        $this->assertNull($emberNexusConfiguration->getExpressionTimeoutInMilliseconds());
    }

    public function testExpressionTimeoutBelowMinimumIsRejectedDuringConfigurationCreation(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expression timeout must be null or at least 100 milliseconds.');

        $this->createFromConfig([
            EmberNexusConfiguration::EXPRESSION => [
                EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS => 99,
            ],
        ]);
    }

    public function testSetExpressionTimeoutInMillisecondsAcceptsNull(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();
        $emberNexusConfiguration->setExpressionTimeoutInMilliseconds(null);

        $this->assertNull($emberNexusConfiguration->getExpressionTimeoutInMilliseconds());
    }

    public function testSetExpressionTimeoutInMillisecondsAcceptsMinimumValue(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();
        $emberNexusConfiguration->setExpressionTimeoutInMilliseconds(EmberNexusConfiguration::EXPRESSION_MIN_TIMEOUT_IN_MILLISECONDS);

        $this->assertSame(100, $emberNexusConfiguration->getExpressionTimeoutInMilliseconds());
    }

    public function testSetExpressionTimeoutInMillisecondsRejectsValueBelowMinimum(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expression timeout must be null or at least 100 milliseconds.');

        $emberNexusConfiguration->setExpressionTimeoutInMilliseconds(99);
    }

    public function testRegisterUniqueIdentifierRegexDefaultsToLooseEmailCheck(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([]);

        $this->assertSame('/^[^\s@]+@[^\s@]+$/', $emberNexusConfiguration->getRegisterUniqueIdentifierRegex());
    }

    public function testRegisterUniqueIdentifierRegexCanBeDisabled(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([
            EmberNexusConfiguration::REGISTER => [
                EmberNexusConfiguration::REGISTER_UNIQUE_IDENTIFIER_REGEX => false,
            ],
        ]);

        $this->assertFalse($emberNexusConfiguration->getRegisterUniqueIdentifierRegex());
    }

    public function testRegisterUniqueIdentifierRegexCanBeOverwritten(): void
    {
        $emberNexusConfiguration = $this->createFromConfig([
            EmberNexusConfiguration::REGISTER => [
                EmberNexusConfiguration::REGISTER_UNIQUE_IDENTIFIER_REGEX => '/^[0-9]+$/',
            ],
        ]);

        $this->assertSame('/^[0-9]+$/', $emberNexusConfiguration->getRegisterUniqueIdentifierRegex());
    }

    #[WithoutErrorHandler]
    public function testInvalidRegisterUniqueIdentifierRegexIsRejectedDuringConfigurationCreation(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Unique identifier regex '/this is not valid(/' is not a valid regular expression.");

        $this->createFromConfig([
            EmberNexusConfiguration::REGISTER => [
                EmberNexusConfiguration::REGISTER_UNIQUE_IDENTIFIER_REGEX => '/this is not valid(/',
            ],
        ]);
    }

    public function testSetRegisterUniqueIdentifierRegexAcceptsFalse(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();
        $emberNexusConfiguration->setRegisterUniqueIdentifierRegex(false);

        $this->assertFalse($emberNexusConfiguration->getRegisterUniqueIdentifierRegex());
    }

    public function testSetRegisterUniqueIdentifierRegexAcceptsValidPattern(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();
        $emberNexusConfiguration->setRegisterUniqueIdentifierRegex('/^[0-9]+$/');

        $this->assertSame('/^[0-9]+$/', $emberNexusConfiguration->getRegisterUniqueIdentifierRegex());
    }

    #[WithoutErrorHandler]
    public function testSetRegisterUniqueIdentifierRegexRejectsInvalidPattern(): void
    {
        $emberNexusConfiguration = new EmberNexusConfiguration();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Unique identifier regex '/this is not valid(/' is not a valid regular expression.");

        $emberNexusConfiguration->setRegisterUniqueIdentifierRegex('/this is not valid(/');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function processDefaultConfiguration(): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [[]]);
    }

    public function testCreateFromConfigurationAcceptsNumericStrings(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration[EmberNexusConfiguration::PAGE_SIZE][EmberNexusConfiguration::PAGE_SIZE_MIN] = '5';

        $emberNexusConfiguration = EmberNexusConfiguration::createFromConfiguration($configuration);

        $this->assertSame(5, $emberNexusConfiguration->getPageSizeMin());
    }

    public function testCreateFromConfigurationRejectsNonNumericInteger(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration[EmberNexusConfiguration::PAGE_SIZE][EmberNexusConfiguration::PAGE_SIZE_MIN] = 'abc';

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Configuration key 'pageSize.min' must be int, got string.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsNonScalarString(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration[EmberNexusConfiguration::CACHE][EmberNexusConfiguration::CACHE_ETAG_SEED] = ['not', 'a', 'string'];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Configuration key 'cache.etagSeed' must be string, got array.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsMissingKey(): void
    {
        $configuration = $this->processDefaultConfiguration();
        unset($configuration[EmberNexusConfiguration::PAGE_SIZE][EmberNexusConfiguration::PAGE_SIZE_MIN]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Configuration must contain key 'pageSize.min'.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsMissingSection(): void
    {
        $configuration = $this->processDefaultConfiguration();
        unset($configuration[EmberNexusConfiguration::PAGE_SIZE]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Configuration must contain key 'pageSize'.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationAcceptsFalseForOptionalTokenLifetimes(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration[EmberNexusConfiguration::TOKEN][EmberNexusConfiguration::TOKEN_MAX_LIFETIME_IN_SECONDS] = false;
        $configuration[EmberNexusConfiguration::TOKEN][EmberNexusConfiguration::TOKEN_DELETE_EXPIRED_TOKENS_AUTOMATICALLY_IN_SECONDS] = false;

        $emberNexusConfiguration = EmberNexusConfiguration::createFromConfiguration($configuration);

        $this->assertFalse($emberNexusConfiguration->getTokenMaxLifetimeInSeconds());
        $this->assertFalse($emberNexusConfiguration->getTokenDeleteExpiredTokensAutomaticallyInSeconds());
    }

    public function testDefaultRoleIsAnAdminWithTheWildcard(): void
    {
        $configuration = $this->createFromConfig([]);
        $this->assertSame(['admin' => ['*']], $configuration->getRoles());
        $this->assertTrue($configuration->hasRole('admin'));
        $this->assertSame(['*'], $configuration->getRoleCapabilities('admin'));
    }

    public function testRolesOfTheConfigurationReplaceTheDefaultRoles(): void
    {
        $configuration = $this->createFromConfig(['roles' => [
            'limited-admin' => ['capabilities' => ['role.assign', 'user.manage', 'role.assign']],
            'nobody' => ['capabilities' => []],
        ]]);

        $this->assertSame(['limited-admin' => ['role.assign', 'user.manage'], 'nobody' => []], $configuration->getRoles());
        $this->assertFalse($configuration->hasRole('admin'));
        $this->assertNull($configuration->getRoleCapabilities('admin'));
        $this->assertSame([], $configuration->getRoleCapabilities('nobody'));
    }

    public function testThereCanBeNoRolesAtAll(): void
    {
        $configuration = $this->createFromConfig(['roles' => []]);
        $this->assertSame([], $configuration->getRoles());
        $this->assertFalse($configuration->hasRole('admin'));
    }

    public function testCreateFromConfigurationRejectsUnknownCapabilities(): void
    {
        $configuration = (new Processor())->processConfiguration(new Configuration(), [[]]);
        $configuration['roles'] = ['broken' => ['capabilities' => ['index.*']]];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Role 'broken' references the unknown capability 'index.*'");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsInvalidRoleNames(): void
    {
        $configuration = (new Processor())->processConfiguration(new Configuration(), [[]]);
        $configuration['roles'] = ['my role' => ['capabilities' => []]];

        $this->expectException(Exception::class);
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsRolesWhichAreNotArrays(): void
    {
        $configuration = (new Processor())->processConfiguration(new Configuration(), [[]]);
        $configuration['roles'] = ['broken' => 'admin'];

        $this->expectException(Exception::class);
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsNonStringCapabilities(): void
    {
        $configuration = (new Processor())->processConfiguration(new Configuration(), [[]]);
        $configuration['roles'] = ['broken' => ['capabilities' => [['index.manage']]]];

        $this->expectException(Exception::class);
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testRegisterDefaultRolesAreEmptyByDefault(): void
    {
        $configuration = $this->createFromConfig([]);
        $this->assertSame([], $configuration->getRegisterDefaultRoles());
        $this->assertSame([], $configuration->getPrivilegedRegisterDefaultRoles());
    }

    public function testRegisterDefaultRolesCanBeConfigured(): void
    {
        $configuration = $this->createFromConfig([
            'roles' => [
                'member' => ['capabilities' => []],
                'indexer' => ['capabilities' => ['index.manage']],
            ],
            'register' => ['defaultRoles' => ['member', 'indexer', 'member']],
        ]);

        $this->assertSame(['member', 'indexer'], $configuration->getRegisterDefaultRoles());
        $this->assertSame([], $configuration->getPrivilegedRegisterDefaultRoles());
    }

    public function testPrivilegedRegisterDefaultRolesContainTheWildcardAndRoleAssign(): void
    {
        $configuration = $this->createFromConfig([
            'roles' => [
                'admin' => ['capabilities' => ['*']],
                'role-manager' => ['capabilities' => ['role.assign']],
                'member' => ['capabilities' => ['index.manage']],
            ],
            'register' => ['defaultRoles' => ['admin', 'role-manager', 'member']],
        ]);

        $this->assertSame(['admin', 'role-manager'], $configuration->getPrivilegedRegisterDefaultRoles());
    }

    public function testCreateFromConfigurationRejectsUndefinedRegisterDefaultRoles(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration['register']['defaultRoles'] = ['member'];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Default role 'member' of the registration is not defined in the roles of the configuration.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testCreateFromConfigurationRejectsNonStringRegisterDefaultRoles(): void
    {
        $configuration = $this->processDefaultConfiguration();
        $configuration['register']['defaultRoles'] = [['admin']];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Configuration key 'register.defaultRoles' must be list of strings, got array.");
        EmberNexusConfiguration::createFromConfiguration($configuration);
    }

    public function testThereAreNoEmbeddingProvidersByDefault(): void
    {
        $this->assertSame([], $this->createFromConfig([])->getEmbeddingProviders());
        $this->assertNull($this->createFromConfig([])->getEmbeddingProvider('test'));
    }

    public function testEmbeddingProvidersAreCreated(): void
    {
        $configuration = $this->createFromConfig([EmberNexusConfiguration::EMBEDDING => [EmberNexusConfiguration::EMBEDDING_PROVIDERS => [
            'local' => ['url' => 'http://tei/v1/embeddings', 'model' => 'small', 'dimensions' => 384],
            'openai' => ['url' => 'https://api.openai.com/v1/embeddings', 'model' => 'text-embedding-3-small', 'dimensions' => 512, 'apiKey' => 'secret', 'sendDimensions' => true, 'batch' => false, 'batchSize' => 8, 'concurrency' => 2, 'timeoutInSeconds' => 3, 'caFile' => '/etc/ssl/ca.pem'],
            'empty-key' => ['url' => 'http://a', 'model' => 'm', 'dimensions' => 1, 'apiKey' => '', 'caFile' => ''],
        ]]]);

        $this->assertSame(['local', 'openai', 'empty-key'], array_keys($configuration->getEmbeddingProviders()));
        $local = $configuration->getEmbeddingProvider('local');
        $this->assertNotNull($local);
        $this->assertSame(384, $local->dimensions);
        $this->assertNull($local->apiKey);
        $this->assertTrue($local->batch);
        $this->assertSame(32, $local->getEffectiveBatchSize());
        $this->assertSame(30, $local->timeoutInSeconds);
        $this->assertSame(4, $local->getEffectiveConcurrency());
        $openai = $configuration->getEmbeddingProvider('openai');
        $this->assertNotNull($openai);
        $this->assertSame('secret', $openai->apiKey);
        $this->assertTrue($openai->sendDimensions);
        $this->assertSame(1, $openai->getEffectiveBatchSize());
        $this->assertSame(3, $openai->timeoutInSeconds);
        $this->assertSame(2, $openai->getEffectiveConcurrency());
        $this->assertSame('/etc/ssl/ca.pem', $openai->caFile);
        $this->assertNull($configuration->getEmbeddingProvider('empty-key')?->apiKey);
        $this->assertNull($configuration->getEmbeddingProvider('empty-key')?->caFile);
    }

    public function testEmbeddingProvidersNeedAnHttpUrl(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must be an http:// or https:// URL');
        $this->createFromConfig([EmberNexusConfiguration::EMBEDDING => [EmberNexusConfiguration::EMBEDDING_PROVIDERS => [
            'local' => ['url' => 'file:///etc/passwd', 'model' => 'small', 'dimensions' => 384],
        ]]]);
    }

    public function testEmbeddingCreateIsABuiltInCapability(): void
    {
        $configuration = $this->createFromConfig([EmberNexusConfiguration::ROLES => ['search' => [EmberNexusConfiguration::ROLES_CAPABILITIES => ['embedding.create']]]]);
        $this->assertSame(['embedding.create'], $configuration->getRoleCapabilities('search'));
    }
}
