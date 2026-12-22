<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

use Exception;

/**
 * @psalm-suppress MissingConstructor
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength")
 * @SuppressWarnings("PHPMD.TooManyFields")
 */
class EmberNexusConfiguration
{
    public const string CAPABILITY_WILDCARD = '*';
    public const string CAPABILITY_ROLE_ASSIGN = 'role.assign';
    public const string CAPABILITY_USER_MANAGE = 'user.manage';
    public const string CAPABILITY_GROUP_MANAGE = 'group.manage';
    public const string CAPABILITY_INDEX_MANAGE = 'index.manage';
    public const string CAPABILITY_SCHEMA_MANAGE = 'schema.manage';
    public const string CAPABILITY_EMBEDDING_CREATE = 'embedding.create';
    public const string CAPABILITY_LOCK_UNLOCK = 'lock.unlock';
    public const string CAPABILITY_WORKER_DEFINE = 'worker.define';
    public const string CAPABILITY_RENDITION_WRITE = 'rendition.write';
    /**
     * `rendition.write.<name>` allows writing one rendition, the names come from the rendition definitions.
     */
    public const string CAPABILITY_RENDITION_WRITE_PREFIX = 'rendition.write.';
    /**
     * Capabilities which are defined by the API itself; roles may only reference these and the wildcard.
     */
    public const array BUILT_IN_CAPABILITIES = [
        self::CAPABILITY_ROLE_ASSIGN,
        self::CAPABILITY_USER_MANAGE,
        self::CAPABILITY_GROUP_MANAGE,
        self::CAPABILITY_INDEX_MANAGE,
        self::CAPABILITY_SCHEMA_MANAGE,
        self::CAPABILITY_EMBEDDING_CREATE,
        self::CAPABILITY_LOCK_UNLOCK,
        self::CAPABILITY_WORKER_DEFINE,
        self::CAPABILITY_RENDITION_WRITE,
    ];

    /**
     * Whether the capability is defined by the API: a built-in one or one for a single rendition.
     */
    public static function isBuiltInCapability(string $capability): bool
    {
        if (in_array($capability, self::BUILT_IN_CAPABILITIES, true)) {
            return true;
        }

        return str_starts_with($capability, self::CAPABILITY_RENDITION_WRITE_PREFIX)
            && RenditionsConfiguration::isValidName(substr($capability, strlen(self::CAPABILITY_RENDITION_WRITE_PREFIX)));
    }

    public const string ROLE_NAME_REGEX = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    public const string DEFAULT_ADMIN_ROLE = 'admin';
    public const string ROLES = 'roles';
    public const string ROLES_CAPABILITIES = 'capabilities';

    public const string PAGE_SIZE = 'pageSize';
    public const string PAGE_SIZE_MIN = 'min';
    public const string PAGE_SIZE_DEFAULT = 'default';
    public const string PAGE_SIZE_MAX = 'max';

    public const string REGISTER = 'register';
    public const string REGISTER_ENABLED = 'enabled';
    public const string REGISTER_UNIQUE_IDENTIFIER = 'uniqueIdentifier';
    public const string REGISTER_UNIQUE_IDENTIFIER_REGEX = 'uniqueIdentifierRegex';
    public const string REGISTER_DEFAULT_ROLES = 'defaultRoles';

    public const string EXPRESSION = 'expression';
    public const string EXPRESSION_WARNING_LENGTH = 'warningLength';
    public const string EXPRESSION_MAX_LENGTH = 'maxLength';
    public const string EXPRESSION_TIMEOUT_IN_MILLISECONDS = 'timeoutInMilliseconds';
    public const int EXPRESSION_MIN_TIMEOUT_IN_MILLISECONDS = 100;
    public const string EXPRESSION_MAX_GEO_POSITIONS = 'maxGeoPositions';

    public const string EMBEDDING = 'embedding';
    public const string EMBEDDING_PROVIDERS = 'providers';
    public const string EMBEDDING_PROVIDER_URL = 'url';
    public const string EMBEDDING_PROVIDER_MODEL = 'model';
    public const string EMBEDDING_PROVIDER_DIMENSIONS = 'dimensions';
    public const string EMBEDDING_PROVIDER_API_KEY = 'apiKey';
    public const string EMBEDDING_PROVIDER_SEND_DIMENSIONS = 'sendDimensions';
    public const string EMBEDDING_PROVIDER_BATCH = 'batch';
    public const string EMBEDDING_PROVIDER_BATCH_SIZE = 'batchSize';
    public const string EMBEDDING_PROVIDER_CONCURRENCY = 'concurrency';
    public const string EMBEDDING_PROVIDER_TIMEOUT_IN_SECONDS = 'timeoutInSeconds';
    public const string EMBEDDING_PROVIDER_CA_FILE = 'caFile';
    public const string EMBEDDING_PROVIDER_NAME_REGEX = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    public const string SEARCH = 'search';
    public const string SEARCH_EXPLAIN_FAILURES = 'explainFailures';

    public const string ELEMENT_ACCESS = 'elementAccess';
    public const string ELEMENT_ACCESS_MAX_PRINCIPALS = 'maxPrincipals';
    public const string SCHEMA = 'schema';
    public const string SCHEMA_MAX_RULES = 'maxRules';

    public const string MPHF = 'mphf';
    public const string MPHF_INTERVAL_IN_SECONDS = 'intervalInSeconds';
    public const string MPHF_VARIANCE_INTERVAL_IN_SECONDS = 'varianceIntervalInSeconds';
    public const string MPHF_OVERLAY_THRESHOLD_IN_ELEMENTS = 'overlayThresholdInElements';

    public const string INSTANCE_CONFIGURATION = 'instanceConfiguration';
    public const string INSTANCE_CONFIGURATION_ENABLED = 'enabled';
    public const string INSTANCE_CONFIGURATION_SHOW_VERSION = 'showVersion';

    public const string CORS = 'cors';
    public const string CORS_ALLOWED_ORIGINS = 'allowedOrigins';
    public const string WEBDAV = 'webdav';
    public const string WEBDAV_IMPLICIT_ELEMENTS = 'implicitElements';
    public const string WEBDAV_IMPLICIT_ELEMENTS_BINARY_ONLY = 'binaryOnly';
    public const string WEBDAV_IMPLICIT_ELEMENTS_READ_ONLY = 'readOnly';

    public const string WEBDAV_COPY = 'copy';
    public const string WEBDAV_COPY_MAX_ELEMENTS = 'maxElements';
    public const string WEBDAV_COPY_MAX_SYNCHRONOUS_ELEMENTS = 'maxSynchronousElements';
    public const string WEBDAV_COPY_MAX_SYNCHRONOUS_BYTES = 'maxSynchronousBytes';

    public const string RENDITIONS = 'renditions';
    public const string RENDITIONS_RETRY_AFTER = 'retryAfter';
    public const string RENDITIONS_DEFINITIONS = 'definitions';
    public const string RENDITIONS_DEFINITION_DESCRIPTION = 'description';
    public const string RENDITIONS_DEFINITION_MAX_SIZE = 'maxSize';
    public const string RENDITIONS_DEFINITION_CONFIG = 'config';
    public const string WORKERS = 'workers';
    public const string WORKERS_MATCH_IN_REQUEST = 'matchInRequest';
    public const string WORKERS_TOKEN_TTL_IN_SECONDS = 'tokenTtlInSeconds';
    public const string WORKERS_MAX_JOB_DURATION_IN_SECONDS = 'maxJobDurationInSeconds';
    public const string WORKERS_START_WINDOW_IN_SECONDS = 'startWindowInSeconds';
    public const string WORKERS_MAX_ATTEMPTS = 'maxAttempts';
    public const string WORKERS_BACKOFF_IN_SECONDS = 'backoffInSeconds';
    public const string WORKERS_DEAD_LETTER_REPLAY_IN_SECONDS = 'deadLetterReplayInSeconds';
    public const string WORKERS_PRIORITY_WEIGHTS = 'priorityWeights';
    public const string WORKERS_TIMEOUT_CHECK_INTERVAL_IN_SECONDS = 'timeoutCheckIntervalInSeconds';
    public const string WORKERS_ENQUEUE_ALL_PAUSE_THRESHOLD = 'enqueueAllPauseThreshold';

    public const string JWT = 'jwt';
    public const string JWT_SIGNING_KID = 'signingKid';
    public const string JWT_ISSUER = 'issuer';

    public const string TOKEN = 'token';
    public const string TOKEN_MIN_LIFETIME_IN_SECONDS = 'minLifetimeInSeconds';
    public const string TOKEN_DEFAULT_LIFETIME_IN_SECONDS = 'defaultLifetimeInSeconds';
    public const string TOKEN_MAX_LIFETIME_IN_SECONDS = 'maxLifetimeInSeconds';
    public const string TOKEN_DELETE_EXPIRED_TOKENS_AUTOMATICALLY_IN_SECONDS = 'tokenDeleteExpiredTokensAutomaticallyInSeconds';
    public const string CACHE = 'cache';
    public const string CACHE_ETAG_SEED = 'etagSeed';
    public const string CACHE_ETAG_UPPER_LIMIT_IN_COLLECTION_ENDPOINTS = 'etagUpperLimitInCollectionEndpoints';

    public const string FILE = 'file';
    public const string FILE_MAX_FILE_SIZE_IN_BYTES = 'maxFileSizeInBytes';
    public const string FILE_UPLOAD_EXPIRES_AFTER_FIRST_REQUEST_IN_SECONDS = 'uploadExpiresAfterFirstRequestInSeconds';
    public const string FILE_UPLOAD_CHUNK_DIGITS_LENGTH = 'uploadChunkDigitsLength';
    public const string FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES = 'uploadMinChunkSizeInBytes';
    public const string FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES = 'uploadMaxChunkSizeInBytes';
    public const string FILE_EXPIRED_UPLOAD_CAN_BE_DELETED_AFTER_EXPIRATION_IN_SECONDS = 'expiredUploadCanBeDeletedAfterExpirationInSeconds';
    public const string FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS = 'finishedUploadRetentionInSeconds';
    public const string FILE_S3_STORAGE_BUCKET = 'S3StorageBucket';
    public const string FILE_S3_UPLOAD_BUCKET = 'S3UploadBucket';
    public const string FILE_S3_RENDITION_BUCKET = 'S3RenditionBucket';
    public const string FILE_S3_STORAGE_BUCKET_LEVELS = 'S3StorageBucketLevels';
    public const string FILE_S3_STORAGE_BUCKET_LEVEL_LENGTH = 'S3StorageBucketLevelLength';
    public const string FILE_S3_UPLOAD_BUCKET_LEVELS = 'S3UploadBucketLevels';
    public const string FILE_S3_UPLOAD_BUCKET_LEVEL_LENGTH = 'S3UploadBucketLevelLength';
    public const string FILE_S3_MAX_HOST_CONNECTIONS = 'S3MaxHostConnections';

    /**
     * @var array<string, list<string>> capabilities of each role, by role name
     */
    private array $roles = [self::DEFAULT_ADMIN_ROLE => [self::CAPABILITY_WILDCARD]];

    private int $pageSizeMin;
    private int $pageSizeDefault;
    private int $pageSizeMax;
    private bool $registerEnabled;
    private string $registerUniqueIdentifier;
    private string|false $registerUniqueIdentifierRegex;
    /**
     * @var list<string>
     */
    private array $registerDefaultRoles = [];
    private int $expressionWarningLength;
    private int $expressionMaxLength;
    private ?int $expressionTimeoutInMilliseconds = null;
    private int $expressionMaxGeoPositions = 1000;
    private bool $searchExplainFailures = true;
    /**
     * @var array<string, EmbeddingProviderConfiguration>
     */
    private array $embeddingProviders = [];
    private int $elementAccessMaxPrincipals = 50;
    private int $schemaMaxRules = 16;
    private int $mphfIntervalInSeconds = 86400;
    private int $mphfVarianceIntervalInSeconds = 10800;
    private int $mphfOverlayThresholdInElements = 100000;
    private bool $instanceConfigurationEnabled;
    private bool $instanceConfigurationShowVersion;
    private int $tokenMinLifetimeInSeconds;
    private int $tokenDefaultLifetimeInSeconds;
    private int|false $tokenMaxLifetimeInSeconds;
    private int|false $tokenDeleteExpiredTokensAutomaticallyInSeconds;
    private string $cacheEtagSeed;
    private int $cacheEtagUpperLimitInCollectionEndpoints;

    /**
     * @var list<string>|null null = parrot mode
     */
    private ?array $corsAllowedOrigins;

    private string $webDavImplicitElements = self::WEBDAV_IMPLICIT_ELEMENTS_BINARY_ONLY;

    private ?WorkersConfiguration $workers = null;
    private ?RenditionsConfiguration $renditions = null;
    private string $fileS3RenditionBucket = 'api-renditions';
    private ?JwtConfiguration $jwt = null;

    private int $webDavCopyMaxElements = 2500;
    private int $webDavCopyMaxSynchronousElements = 25;
    private int $webDavCopyMaxSynchronousBytes = 536870912;

    private int $fileMaxFileSizeInBytes;
    private int $fileUploadExpiresAfterFirstRequestInSeconds;
    private int $fileUploadChunkDigitsLength;
    private int $fileUploadMinChunkSizeInBytes;
    private int $fileUploadMaxChunkSizeInBytes;
    private int $fileExpiredUploadCanBeDeletedAfterExpirationInSeconds;
    private int $fileFinishedUploadRetentionInSeconds;
    private string $fileS3StorageBucket;
    private string $fileS3UploadBucket;
    private int $fileS3StorageBucketLevels;
    private int $fileS3StorageBucketLevelLength;
    private int $fileS3UploadBucketLevels;
    private int $fileS3UploadBucketLevelLength;
    private int $fileS3MaxHostConnections;

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     *
     * @psalm-suppress MixedAssignment
     */
    private static function getValueFromConfig(array $configuration, array $keyParts): mixed
    {
        $currentKeyParts = [];
        $current = $configuration;
        foreach ($keyParts as $keyPart) {
            $currentKeyParts[] = $keyPart;
            if (!is_array($current) || !array_key_exists($keyPart, $current)) {
                throw new Exception(sprintf("Configuration must contain key '%s'.", implode('.', $currentKeyParts)));
            }
            $current = $current[$keyPart];
        }

        return $current;
    }

    /**
     * @param list<string> $keyParts
     */
    private static function createInvalidTypeException(array $keyParts, string $expectedType, mixed $value): Exception
    {
        return new Exception(sprintf("Configuration key '%s' must be %s, got %s.", implode('.', $keyParts), $expectedType, get_debug_type($value)));
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private static function getRenditionsFromConfig(array $configuration): RenditionsConfiguration
    {
        $rawDefinitions = self::getValueFromConfig($configuration, [self::RENDITIONS, self::RENDITIONS_DEFINITIONS]);
        if (!is_array($rawDefinitions)) {
            throw self::createInvalidTypeException([self::RENDITIONS, self::RENDITIONS_DEFINITIONS], 'array', $rawDefinitions);
        }
        $definitions = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawDefinitions as $name => $rawDefinition) {
            $keys = [self::RENDITIONS, self::RENDITIONS_DEFINITIONS, (string) $name];
            if (!is_array($rawDefinition)) {
                throw self::createInvalidTypeException($keys, 'array', $rawDefinition);
            }
            $description = $rawDefinition[self::RENDITIONS_DEFINITION_DESCRIPTION] ?? '';
            $maxSize = $rawDefinition[self::RENDITIONS_DEFINITION_MAX_SIZE] ?? null;
            $definitionConfig = $rawDefinition[self::RENDITIONS_DEFINITION_CONFIG] ?? [];
            if (!is_string($description)) {
                throw self::createInvalidTypeException([...$keys, self::RENDITIONS_DEFINITION_DESCRIPTION], 'string', $description);
            }
            if (!is_int($maxSize)) {
                throw self::createInvalidTypeException([...$keys, self::RENDITIONS_DEFINITION_MAX_SIZE], 'int', $maxSize);
            }
            if (!is_array($definitionConfig)) {
                throw self::createInvalidTypeException([...$keys, self::RENDITIONS_DEFINITION_CONFIG], 'array', $definitionConfig);
            }
            /** @var array<string, mixed> $definitionConfig */
            $definitions[(string) $name] = new RenditionDefinitionConfiguration((string) $name, $description, $maxSize, $definitionConfig);
        }

        return new RenditionsConfiguration(
            retryAfterInSeconds: self::getIntValueFromConfig($configuration, [self::RENDITIONS, self::RENDITIONS_RETRY_AFTER]),
            definitions: $definitions,
        );
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private static function getWorkersFromConfig(array $configuration): WorkersConfiguration
    {
        $keys = [self::WORKERS];
        $raw = self::getValueFromConfig($configuration, $keys);
        if (!is_array($raw)) {
            throw self::createInvalidTypeException($keys, 'array', $raw);
        }
        $matchInRequest = self::getValueFromConfig($configuration, [self::WORKERS, self::WORKERS_MATCH_IN_REQUEST]);
        if (!is_bool($matchInRequest)) {
            throw self::createInvalidTypeException([self::WORKERS, self::WORKERS_MATCH_IN_REQUEST], 'bool', $matchInRequest);
        }
        $weights = [];
        $rawWeights = self::getValueFromConfig($configuration, [self::WORKERS, self::WORKERS_PRIORITY_WEIGHTS]);
        if (!is_array($rawWeights)) {
            throw self::createInvalidTypeException([self::WORKERS, self::WORKERS_PRIORITY_WEIGHTS], 'array', $rawWeights);
        }
        foreach (WorkersConfiguration::PRIORITIES as $priority) {
            $weights[$priority] = self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_PRIORITY_WEIGHTS, $priority]);
        }

        return new WorkersConfiguration(
            matchInRequest: $matchInRequest,
            tokenTtlInSeconds: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_TOKEN_TTL_IN_SECONDS]),
            maxJobDurationInSeconds: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_MAX_JOB_DURATION_IN_SECONDS]),
            startWindowInSeconds: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_START_WINDOW_IN_SECONDS]),
            maxAttempts: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_MAX_ATTEMPTS]),
            backoffInSeconds: self::getIntListFromConfig($configuration, [self::WORKERS, self::WORKERS_BACKOFF_IN_SECONDS]),
            deadLetterReplayInSeconds: self::getIntListFromConfig($configuration, [self::WORKERS, self::WORKERS_DEAD_LETTER_REPLAY_IN_SECONDS]),
            priorityWeights: $weights,
            timeoutCheckIntervalInSeconds: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_TIMEOUT_CHECK_INTERVAL_IN_SECONDS]),
            enqueueAllPauseThreshold: self::getIntValueFromConfig($configuration, [self::WORKERS, self::WORKERS_ENQUEUE_ALL_PAUSE_THRESHOLD]),
        );
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private static function getJwtFromConfig(array $configuration): JwtConfiguration
    {
        $kid = self::getValueFromConfig($configuration, [self::JWT, self::JWT_SIGNING_KID]);
        if (null !== $kid && !is_string($kid)) {
            throw self::createInvalidTypeException([self::JWT, self::JWT_SIGNING_KID], 'string or null', $kid);
        }
        $issuer = self::getValueFromConfig($configuration, [self::JWT, self::JWT_ISSUER]);
        if (!is_string($issuer) || '' === $issuer) {
            throw self::createInvalidTypeException([self::JWT, self::JWT_ISSUER], 'non-empty string', $issuer);
        }

        return new JwtConfiguration('' === $kid ? null : $kid, $issuer);
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     *
     * @return list<int>
     */
    private static function getIntListFromConfig(array $configuration, array $keyParts): array
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (!is_array($value)) {
            throw self::createInvalidTypeException($keyParts, 'list of integers', $value);
        }
        $list = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $item) {
            if (!is_int($item) && !(is_string($item) && ctype_digit($item))) {
                throw self::createInvalidTypeException($keyParts, 'list of integers', $value);
            }
            $list[] = (int) $item;
        }

        return $list;
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     */
    private static function getIntValueFromConfig(array $configuration, array $keyParts): int
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (!is_int($value) && !is_numeric($value)) {
            throw self::createInvalidTypeException($keyParts, 'int', $value);
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     */
    private static function getNullableIntValueFromConfig(array $configuration, array $keyParts): ?int
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (null === $value) {
            return null;
        }
        if (!is_int($value) && !is_numeric($value)) {
            throw self::createInvalidTypeException($keyParts, 'int or null', $value);
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     */
    private static function getIntOrFalseValueFromConfig(array $configuration, array $keyParts): int|false
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (false === $value) {
            return false;
        }
        if (!is_int($value) && !is_numeric($value)) {
            throw self::createInvalidTypeException($keyParts, 'int or false', $value);
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     */
    private static function getStringValueFromConfig(array $configuration, array $keyParts): string
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (!is_scalar($value)) {
            throw self::createInvalidTypeException($keyParts, 'string', $value);
        }

        return (string) $value;
    }

    /**
     * @param array<array-key, mixed> $configuration
     * @param list<string>            $keyParts
     */
    private static function getStringOrFalseValueFromConfig(array $configuration, array $keyParts): string|false
    {
        $value = self::getValueFromConfig($configuration, $keyParts);
        if (false === $value) {
            return false;
        }
        if (!is_scalar($value)) {
            throw self::createInvalidTypeException($keyParts, 'string or false', $value);
        }

        return (string) $value;
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    public static function createFromConfiguration(array $configuration): self
    {
        $emberNexusConfiguration = new self();

        $emberNexusConfiguration->setPageSizeMin(self::getIntValueFromConfig(
            $configuration,
            [
                self::PAGE_SIZE,
                self::PAGE_SIZE_MIN,
            ]
        ));
        $emberNexusConfiguration->setPageSizeDefault(self::getIntValueFromConfig(
            $configuration,
            [
                self::PAGE_SIZE,
                self::PAGE_SIZE_DEFAULT,
            ]
        ));
        $emberNexusConfiguration->setPageSizeMax(self::getIntValueFromConfig(
            $configuration,
            [
                self::PAGE_SIZE,
                self::PAGE_SIZE_MAX,
            ]
        ));

        if ($emberNexusConfiguration->getPageSizeMax() < $emberNexusConfiguration->getPageSizeMin()) {
            throw new Exception('pagesize max must be smaller or equal to pagesize min.');
        }
        if ($emberNexusConfiguration->getPageSizeDefault() < $emberNexusConfiguration->getPageSizeMin()) {
            throw new Exception('default page size must be at least as big as min pagesize');
        }
        if ($emberNexusConfiguration->getPageSizeMax() < $emberNexusConfiguration->getPageSizeDefault()) {
            throw new Exception('default page size must be equal or less than max page size.');
        }

        $emberNexusConfiguration->setRegisterEnabled((bool) self::getValueFromConfig(
            $configuration,
            [
                self::REGISTER,
                self::REGISTER_ENABLED,
            ]
        ));
        $emberNexusConfiguration->setRegisterUniqueIdentifier(self::getStringValueFromConfig(
            $configuration,
            [
                self::REGISTER,
                self::REGISTER_UNIQUE_IDENTIFIER,
            ]
        ));
        $emberNexusConfiguration->setRegisterUniqueIdentifierRegex(self::getStringOrFalseValueFromConfig(
            $configuration,
            [
                self::REGISTER,
                self::REGISTER_UNIQUE_IDENTIFIER_REGEX,
            ]
        ));

        $emberNexusConfiguration->setExpressionWarningLength(self::getIntValueFromConfig(
            $configuration,
            [
                self::EXPRESSION,
                self::EXPRESSION_WARNING_LENGTH,
            ]
        ));
        $emberNexusConfiguration->setExpressionMaxLength(self::getIntValueFromConfig(
            $configuration,
            [
                self::EXPRESSION,
                self::EXPRESSION_MAX_LENGTH,
            ]
        ));
        $emberNexusConfiguration->setExpressionTimeoutInMilliseconds(self::getNullableIntValueFromConfig(
            $configuration,
            [
                self::EXPRESSION,
                self::EXPRESSION_TIMEOUT_IN_MILLISECONDS,
            ]
        ));
        $emberNexusConfiguration->setExpressionMaxGeoPositions(self::getIntValueFromConfig(
            $configuration,
            [
                self::EXPRESSION,
                self::EXPRESSION_MAX_GEO_POSITIONS,
            ]
        ));

        $emberNexusConfiguration->setSearchExplainFailures((bool) self::getValueFromConfig(
            $configuration,
            [
                self::SEARCH,
                self::SEARCH_EXPLAIN_FAILURES,
            ]
        ));

        $emberNexusConfiguration->setEmbeddingProvidersFromConfiguration($configuration);

        $emberNexusConfiguration->setRolesFromConfiguration($configuration);
        // depends on the roles, which must be set before
        $emberNexusConfiguration->setRegisterDefaultRolesFromConfiguration($configuration);

        $emberNexusConfiguration->setElementAccessMaxPrincipals(self::getIntValueFromConfig($configuration, [self::ELEMENT_ACCESS, self::ELEMENT_ACCESS_MAX_PRINCIPALS]));
        $emberNexusConfiguration->setSchemaMaxRules(self::getIntValueFromConfig($configuration, [self::SCHEMA, self::SCHEMA_MAX_RULES]));

        $emberNexusConfiguration->setMphfIntervalInSeconds(self::getIntValueFromConfig($configuration, [self::MPHF, self::MPHF_INTERVAL_IN_SECONDS]));
        $emberNexusConfiguration->setMphfVarianceIntervalInSeconds(self::getIntValueFromConfig($configuration, [self::MPHF, self::MPHF_VARIANCE_INTERVAL_IN_SECONDS]));
        $emberNexusConfiguration->setMphfOverlayThresholdInElements(self::getIntValueFromConfig($configuration, [self::MPHF, self::MPHF_OVERLAY_THRESHOLD_IN_ELEMENTS]));

        $emberNexusConfiguration->setInstanceConfigurationEnabled((bool) self::getValueFromConfig(
            $configuration,
            [
                self::INSTANCE_CONFIGURATION,
                self::INSTANCE_CONFIGURATION_ENABLED,
            ]
        ));
        $emberNexusConfiguration->setInstanceConfigurationShowVersion((bool) self::getValueFromConfig(
            $configuration,
            [
                self::INSTANCE_CONFIGURATION,
                self::INSTANCE_CONFIGURATION_SHOW_VERSION,
            ]
        ));

        $corsAllowedOrigins = self::getValueFromConfig($configuration, [self::CORS, self::CORS_ALLOWED_ORIGINS]);
        if (null !== $corsAllowedOrigins && !is_array($corsAllowedOrigins)) {
            throw self::createInvalidTypeException([self::CORS, self::CORS_ALLOWED_ORIGINS], 'list of strings or null', $corsAllowedOrigins);
        }
        $emberNexusConfiguration->setCorsAllowedOrigins(null === $corsAllowedOrigins ? null : array_values(array_filter($corsAllowedOrigins, is_string(...))));

        $webDavImplicitElements = self::getValueFromConfig($configuration, [self::WEBDAV, self::WEBDAV_IMPLICIT_ELEMENTS]);
        if (!is_string($webDavImplicitElements)) {
            throw self::createInvalidTypeException([self::WEBDAV, self::WEBDAV_IMPLICIT_ELEMENTS], 'string', $webDavImplicitElements);
        }
        $emberNexusConfiguration->setWebDavImplicitElements($webDavImplicitElements);

        $emberNexusConfiguration->setWebDavCopyMaxElements(self::getIntValueFromConfig($configuration, [self::WEBDAV, self::WEBDAV_COPY, self::WEBDAV_COPY_MAX_ELEMENTS]));
        $emberNexusConfiguration->setWebDavCopyMaxSynchronousElements(self::getIntValueFromConfig($configuration, [self::WEBDAV, self::WEBDAV_COPY, self::WEBDAV_COPY_MAX_SYNCHRONOUS_ELEMENTS]));
        $emberNexusConfiguration->setWebDavCopyMaxSynchronousBytes(self::getIntValueFromConfig($configuration, [self::WEBDAV, self::WEBDAV_COPY, self::WEBDAV_COPY_MAX_SYNCHRONOUS_BYTES]));

        $emberNexusConfiguration->setWorkers(self::getWorkersFromConfig($configuration));
        $emberNexusConfiguration->setRenditions(self::getRenditionsFromConfig($configuration));
        $emberNexusConfiguration->setJwt(self::getJwtFromConfig($configuration));

        $emberNexusConfiguration->setTokenMinLifetimeInSeconds(self::getIntValueFromConfig(
            $configuration,
            [
                self::TOKEN,
                self::TOKEN_MIN_LIFETIME_IN_SECONDS,
            ]
        ));
        $emberNexusConfiguration->setTokenDefaultLifetimeInSeconds(self::getIntValueFromConfig(
            $configuration,
            [
                self::TOKEN,
                self::TOKEN_DEFAULT_LIFETIME_IN_SECONDS,
            ]
        ));
        $emberNexusConfiguration->setTokenMaxLifetimeInSeconds(self::getIntOrFalseValueFromConfig(
            $configuration,
            [
                self::TOKEN,
                self::TOKEN_MAX_LIFETIME_IN_SECONDS,
            ]
        ));
        $emberNexusConfiguration->setTokenDeleteExpiredTokensAutomaticallyInSeconds(self::getIntOrFalseValueFromConfig(
            $configuration,
            [
                self::TOKEN,
                self::TOKEN_DELETE_EXPIRED_TOKENS_AUTOMATICALLY_IN_SECONDS,
            ]
        ));

        if (false !== $emberNexusConfiguration->getTokenMaxLifetimeInSeconds()) {
            if ($emberNexusConfiguration->getTokenMaxLifetimeInSeconds() < $emberNexusConfiguration->getTokenMinLifetimeInSeconds()) {
                throw new Exception('token max lifetime must be longer than min lifetime.');
            }
            if ($emberNexusConfiguration->getTokenDefaultLifetimeInSeconds() > $emberNexusConfiguration->getTokenMaxLifetimeInSeconds()) {
                throw new Exception('Token default lifetime must by shorter or equal to max lifetime.');
            }
        }
        if ($emberNexusConfiguration->getTokenDefaultLifetimeInSeconds() < $emberNexusConfiguration->getTokenMinLifetimeInSeconds()) {
            throw new Exception('token default lifetime must be equal or longer to min lifetime.');
        }

        $emberNexusConfiguration->setCacheEtagSeed(self::getStringValueFromConfig(
            $configuration,
            [
                self::CACHE,
                self::CACHE_ETAG_SEED,
            ]
        ));

        $emberNexusConfiguration->setCacheEtagUpperLimitInCollectionEndpoints(self::getIntValueFromConfig(
            $configuration,
            [
                self::CACHE,
                self::CACHE_ETAG_UPPER_LIMIT_IN_COLLECTION_ENDPOINTS,
            ]
        ));

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_MAX_FILE_SIZE_IN_BYTES,
            ]
        );
        $emberNexusConfiguration->setFileMaxFileSizeInBytes($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_UPLOAD_EXPIRES_AFTER_FIRST_REQUEST_IN_SECONDS,
            ]
        );
        $emberNexusConfiguration->setFileUploadExpiresAfterFirstRequestInSeconds($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_UPLOAD_CHUNK_DIGITS_LENGTH,
            ]
        );
        $emberNexusConfiguration->setFileUploadChunkDigitsLength($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES,
            ]
        );
        $emberNexusConfiguration->setFileUploadMinChunkSizeInBytes($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES,
            ]
        );
        $emberNexusConfiguration->setFileUploadMaxChunkSizeInBytes($value);

        if ($emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes() < $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()) {
            throw new Exception(sprintf('%s.%s can not be smaller than %s.%s.', self::FILE, self::FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES, self::FILE, self::FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES));
        }

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_EXPIRED_UPLOAD_CAN_BE_DELETED_AFTER_EXPIRATION_IN_SECONDS,
            ]
        );
        $emberNexusConfiguration->setFileExpiredUploadCanBeDeletedAfterExpirationInSeconds($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS,
            ]
        );
        $emberNexusConfiguration->setFileFinishedUploadRetentionInSeconds($value);

        $value = self::getStringValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_STORAGE_BUCKET,
            ]
        );
        $emberNexusConfiguration->setFileS3StorageBucket($value);

        $value = self::getStringValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_UPLOAD_BUCKET,
            ]
        );
        $emberNexusConfiguration->setFileS3UploadBucket($value);

        $value = self::getStringValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_RENDITION_BUCKET,
            ]
        );
        $emberNexusConfiguration->setFileS3RenditionBucket($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_STORAGE_BUCKET_LEVELS,
            ]
        );
        $emberNexusConfiguration->setFileS3StorageBucketLevels($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_STORAGE_BUCKET_LEVEL_LENGTH,
            ]
        );
        $emberNexusConfiguration->setFileS3StorageBucketLevelLength($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_UPLOAD_BUCKET_LEVELS,
            ]
        );
        $emberNexusConfiguration->setFileS3UploadBucketLevels($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_UPLOAD_BUCKET_LEVEL_LENGTH,
            ]
        );
        $emberNexusConfiguration->setFileS3UploadBucketLevelLength($value);

        $value = self::getIntValueFromConfig(
            $configuration,
            [
                self::FILE,
                self::FILE_S3_MAX_HOST_CONNECTIONS,
            ]
        );
        $emberNexusConfiguration->setFileS3MaxHostConnections($value);

        return $emberNexusConfiguration;
    }

    public function getPageSizeMin(): int
    {
        return $this->pageSizeMin;
    }

    public function setPageSizeMin(int $pageSizeMin): static
    {
        $this->pageSizeMin = $pageSizeMin;

        return $this;
    }

    public function getPageSizeDefault(): int
    {
        return $this->pageSizeDefault;
    }

    public function setPageSizeDefault(int $pageSizeDefault): static
    {
        $this->pageSizeDefault = $pageSizeDefault;

        return $this;
    }

    public function getPageSizeMax(): int
    {
        return $this->pageSizeMax;
    }

    public function setPageSizeMax(int $pageSizeMax): static
    {
        $this->pageSizeMax = $pageSizeMax;

        return $this;
    }

    public function isRegisterEnabled(): bool
    {
        return $this->registerEnabled;
    }

    public function setRegisterEnabled(bool $registerEnabled): static
    {
        $this->registerEnabled = $registerEnabled;

        return $this;
    }

    public function getRegisterUniqueIdentifier(): string
    {
        return $this->registerUniqueIdentifier;
    }

    public function setRegisterUniqueIdentifier(string $registerUniqueIdentifier): static
    {
        if (0 === strlen($registerUniqueIdentifier)) {
            throw new Exception('Unique identifier can not be an empty string.');
        }
        if (!\Safe\preg_match('/^[A-Za-z0-9_]+$/', $registerUniqueIdentifier)) {
            throw new Exception("Unique identifier must only contain alphanumeric characters and '_'.");
        }
        $this->registerUniqueIdentifier = $registerUniqueIdentifier;

        return $this;
    }

    public function getRegisterUniqueIdentifierRegex(): string|false
    {
        return $this->registerUniqueIdentifierRegex;
    }

    /**
     * @SuppressWarnings("PHPMD.ErrorControlOperator")
     */
    public function setRegisterUniqueIdentifierRegex(string|false $registerUniqueIdentifierRegex): static
    {
        if (false !== $registerUniqueIdentifierRegex) {
            try {
                // the pattern's validity is being tested here, so a native PHP warning on failure is expected noise;
                // it is suppressed since the exception below already surfaces the failure
                @\Safe\preg_match($registerUniqueIdentifierRegex, '');
            } catch (\Safe\Exceptions\PcreException $pcreException) {
                throw new Exception(sprintf("Unique identifier regex '%s' is not a valid regular expression.", $registerUniqueIdentifierRegex), previous: $pcreException);
            }
        }
        $this->registerUniqueIdentifierRegex = $registerUniqueIdentifierRegex;

        return $this;
    }

    /**
     * Roles which are assigned to users when they register via `POST /register`.
     *
     * @return list<string>
     */
    public function getRegisterDefaultRoles(): array
    {
        return $this->registerDefaultRoles;
    }

    /**
     * @param list<string> $registerDefaultRoles
     */
    public function setRegisterDefaultRoles(array $registerDefaultRoles): static
    {
        foreach ($registerDefaultRoles as $role) {
            if (!$this->hasRole($role)) {
                throw new Exception(sprintf("Default role '%s' of the registration is not defined in the roles of the configuration.", $role));
            }
        }
        $this->registerDefaultRoles = array_values(array_unique($registerDefaultRoles));

        return $this;
    }

    /**
     * Default roles of the registration which contain the wildcard or role.assign, i.e. which hand out admin rights
     * to everyone who registers.
     *
     * @return list<string>
     */
    public function getPrivilegedRegisterDefaultRoles(): array
    {
        return array_values(array_filter(
            $this->registerDefaultRoles,
            fn (string $role): bool => [] !== array_intersect(
                $this->roles[$role] ?? [],
                [self::CAPABILITY_WILDCARD, self::CAPABILITY_ROLE_ASSIGN]
            )
        ));
    }

    public function getExpressionWarningLength(): int
    {
        return $this->expressionWarningLength;
    }

    public function setExpressionWarningLength(int $expressionWarningLength): static
    {
        $this->expressionWarningLength = $expressionWarningLength;

        return $this;
    }

    public function getExpressionMaxLength(): int
    {
        return $this->expressionMaxLength;
    }

    public function setExpressionMaxLength(int $expressionMaxLength): static
    {
        $this->expressionMaxLength = $expressionMaxLength;

        return $this;
    }

    public function getExpressionTimeoutInMilliseconds(): ?int
    {
        return $this->expressionTimeoutInMilliseconds;
    }

    public function setExpressionTimeoutInMilliseconds(?int $expressionTimeoutInMilliseconds): static
    {
        if (null !== $expressionTimeoutInMilliseconds && $expressionTimeoutInMilliseconds < self::EXPRESSION_MIN_TIMEOUT_IN_MILLISECONDS) {
            throw new Exception(sprintf('Expression timeout must be null or at least %d milliseconds.', self::EXPRESSION_MIN_TIMEOUT_IN_MILLISECONDS));
        }
        $this->expressionTimeoutInMilliseconds = $expressionTimeoutInMilliseconds;

        return $this;
    }

    public function getExpressionMaxGeoPositions(): int
    {
        return $this->expressionMaxGeoPositions;
    }

    public function setExpressionMaxGeoPositions(int $expressionMaxGeoPositions): static
    {
        $this->expressionMaxGeoPositions = $expressionMaxGeoPositions;

        return $this;
    }

    public function isSearchExplainFailures(): bool
    {
        return $this->searchExplainFailures;
    }

    public function setSearchExplainFailures(bool $searchExplainFailures): static
    {
        $this->searchExplainFailures = $searchExplainFailures;

        return $this;
    }

    /**
     * The section `embedding` is optional, configurations which were processed before it existed lack it.
     *
     * @param array<array-key, mixed> $configuration
     *
     * @psalm-suppress MixedAssignment
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function setEmbeddingProvidersFromConfiguration(array $configuration): void
    {
        $rawEmbedding = $configuration[self::EMBEDDING] ?? [];
        if (!is_array($rawEmbedding)) {
            throw self::createInvalidTypeException([self::EMBEDDING], 'array', $rawEmbedding);
        }
        $rawProviders = $rawEmbedding[self::EMBEDDING_PROVIDERS] ?? [];
        if (!is_array($rawProviders)) {
            throw self::createInvalidTypeException([self::EMBEDDING, self::EMBEDDING_PROVIDERS], 'array', $rawProviders);
        }
        $providers = [];
        foreach ($rawProviders as $name => $rawProvider) {
            $name = (string) $name;
            $keyParts = [self::EMBEDDING, self::EMBEDDING_PROVIDERS, $name];
            if (!\Safe\preg_match(self::EMBEDDING_PROVIDER_NAME_REGEX, $name)) {
                throw new Exception(sprintf("Embedding provider name '%s' is invalid, it must match %s.", $name, self::EMBEDDING_PROVIDER_NAME_REGEX));
            }
            if (!is_array($rawProvider)) {
                throw self::createInvalidTypeException($keyParts, 'array', $rawProvider);
            }
            $url = self::getStringValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_URL]);
            if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
                throw new Exception(sprintf("Configuration key '%s' must be an http:// or https:// URL.", implode('.', [...$keyParts, self::EMBEDDING_PROVIDER_URL])));
            }
            $apiKey = $rawProvider[self::EMBEDDING_PROVIDER_API_KEY] ?? null;
            if (null !== $apiKey && !is_string($apiKey)) {
                throw self::createInvalidTypeException([...$keyParts, self::EMBEDDING_PROVIDER_API_KEY], 'string or null', $apiKey);
            }
            $caFile = $rawProvider[self::EMBEDDING_PROVIDER_CA_FILE] ?? null;
            if (null !== $caFile && !is_string($caFile)) {
                throw self::createInvalidTypeException([...$keyParts, self::EMBEDDING_PROVIDER_CA_FILE], 'string or null', $caFile);
            }
            $providers[$name] = new EmbeddingProviderConfiguration(
                name: $name,
                url: $url,
                model: self::getStringValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_MODEL]),
                dimensions: self::getIntValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_DIMENSIONS]),
                apiKey: '' === $apiKey ? null : $apiKey,
                sendDimensions: (bool) ($rawProvider[self::EMBEDDING_PROVIDER_SEND_DIMENSIONS] ?? false),
                batch: (bool) ($rawProvider[self::EMBEDDING_PROVIDER_BATCH] ?? true),
                batchSize: array_key_exists(self::EMBEDDING_PROVIDER_BATCH_SIZE, $rawProvider) ? self::getIntValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_BATCH_SIZE]) : EmbeddingProviderConfiguration::DEFAULT_BATCH_SIZE,
                concurrency: array_key_exists(self::EMBEDDING_PROVIDER_CONCURRENCY, $rawProvider) ? self::getIntValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_CONCURRENCY]) : EmbeddingProviderConfiguration::DEFAULT_CONCURRENCY,
                timeoutInSeconds: array_key_exists(self::EMBEDDING_PROVIDER_TIMEOUT_IN_SECONDS, $rawProvider) ? self::getIntValueFromConfig($rawProvider, [self::EMBEDDING_PROVIDER_TIMEOUT_IN_SECONDS]) : EmbeddingProviderConfiguration::DEFAULT_TIMEOUT_IN_SECONDS,
                caFile: '' === $caFile ? null : $caFile,
            );
        }
        $this->embeddingProviders = $providers;
    }

    /**
     * @return array<string, EmbeddingProviderConfiguration>
     */
    public function getEmbeddingProviders(): array
    {
        return $this->embeddingProviders;
    }

    public function getEmbeddingProvider(string $name): ?EmbeddingProviderConfiguration
    {
        return $this->embeddingProviders[$name] ?? null;
    }

    /**
     * @param array<string, EmbeddingProviderConfiguration> $embeddingProviders
     */
    public function setEmbeddingProviders(array $embeddingProviders): static
    {
        $this->embeddingProviders = $embeddingProviders;

        return $this;
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private function setRolesFromConfiguration(array $configuration): void
    {
        $rawRoles = self::getValueFromConfig($configuration, [self::ROLES]);
        if (!is_array($rawRoles)) {
            throw self::createInvalidTypeException([self::ROLES], 'array', $rawRoles);
        }
        $roles = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawRoles as $roleName => $rawRole) {
            $roleName = (string) $roleName;
            if (!\Safe\preg_match(self::ROLE_NAME_REGEX, $roleName)) {
                throw new Exception(sprintf("Role name '%s' is invalid, it must match %s.", $roleName, self::ROLE_NAME_REGEX));
            }
            if (!is_array($rawRole)) {
                throw self::createInvalidTypeException([self::ROLES, $roleName], 'array', $rawRole);
            }
            $rawCapabilities = self::getValueFromConfig($rawRole, [self::ROLES_CAPABILITIES]);
            if (!is_array($rawCapabilities)) {
                throw self::createInvalidTypeException([self::ROLES, $roleName, self::ROLES_CAPABILITIES], 'array', $rawCapabilities);
            }
            $capabilities = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($rawCapabilities as $capability) {
                if (!is_string($capability)) {
                    throw self::createInvalidTypeException([self::ROLES, $roleName, self::ROLES_CAPABILITIES], 'list of strings', $capability);
                }
                if (self::CAPABILITY_WILDCARD !== $capability && !self::isBuiltInCapability($capability)) {
                    throw new Exception(sprintf("Role '%s' references the unknown capability '%s'; known capabilities are %s and the wildcard '%s'.", $roleName, $capability, implode(', ', self::BUILT_IN_CAPABILITIES), self::CAPABILITY_WILDCARD));
                }
                $capabilities[] = $capability;
            }
            $roles[$roleName] = array_values(array_unique($capabilities));
        }
        $this->roles = $roles;
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private function setRegisterDefaultRolesFromConfiguration(array $configuration): void
    {
        $keyParts = [self::REGISTER, self::REGISTER_DEFAULT_ROLES];
        $rawRoles = self::getValueFromConfig($configuration, $keyParts);
        if (!is_array($rawRoles)) {
            throw self::createInvalidTypeException($keyParts, 'array', $rawRoles);
        }
        $roles = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawRoles as $role) {
            if (!is_string($role)) {
                throw self::createInvalidTypeException($keyParts, 'list of strings', $role);
            }
            $roles[] = $role;
        }
        $this->setRegisterDefaultRoles($roles);
    }

    /**
     * @return array<string, list<string>> capabilities of each role, by role name
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function hasRole(string $roleName): bool
    {
        return array_key_exists($roleName, $this->roles);
    }

    /**
     * @return list<string>|null null if the role does not exist
     */
    public function getRoleCapabilities(string $roleName): ?array
    {
        return $this->roles[$roleName] ?? null;
    }

    public function getElementAccessMaxPrincipals(): int
    {
        return $this->elementAccessMaxPrincipals;
    }

    public function setElementAccessMaxPrincipals(int $elementAccessMaxPrincipals): static
    {
        $this->elementAccessMaxPrincipals = $elementAccessMaxPrincipals;

        return $this;
    }

    public function getSchemaMaxRules(): int
    {
        return $this->schemaMaxRules;
    }

    public function setSchemaMaxRules(int $schemaMaxRules): static
    {
        $this->schemaMaxRules = $schemaMaxRules;

        return $this;
    }

    public function getMphfIntervalInSeconds(): int
    {
        return $this->mphfIntervalInSeconds;
    }

    public function setMphfIntervalInSeconds(int $mphfIntervalInSeconds): static
    {
        $this->mphfIntervalInSeconds = $mphfIntervalInSeconds;

        return $this;
    }

    public function getMphfVarianceIntervalInSeconds(): int
    {
        return $this->mphfVarianceIntervalInSeconds;
    }

    public function setMphfVarianceIntervalInSeconds(int $mphfVarianceIntervalInSeconds): static
    {
        $this->mphfVarianceIntervalInSeconds = $mphfVarianceIntervalInSeconds;

        return $this;
    }

    public function getMphfOverlayThresholdInElements(): int
    {
        return $this->mphfOverlayThresholdInElements;
    }

    public function setMphfOverlayThresholdInElements(int $mphfOverlayThresholdInElements): static
    {
        $this->mphfOverlayThresholdInElements = $mphfOverlayThresholdInElements;

        return $this;
    }

    public function isInstanceConfigurationEnabled(): bool
    {
        return $this->instanceConfigurationEnabled;
    }

    public function setInstanceConfigurationEnabled(bool $instanceConfigurationEnabled): static
    {
        $this->instanceConfigurationEnabled = $instanceConfigurationEnabled;

        return $this;
    }

    public function isInstanceConfigurationShowVersion(): bool
    {
        return $this->instanceConfigurationShowVersion;
    }

    public function setInstanceConfigurationShowVersion(bool $instanceConfigurationShowVersion): static
    {
        $this->instanceConfigurationShowVersion = $instanceConfigurationShowVersion;

        return $this;
    }

    /**
     * @return list<string>|null null if the origin of the request is sent back, "*" is a regular list entry
     */
    public function getCorsAllowedOrigins(): ?array
    {
        return $this->corsAllowedOrigins;
    }

    /**
     * @param list<string>|null $corsAllowedOrigins
     */
    public function setCorsAllowedOrigins(?array $corsAllowedOrigins): static
    {
        $this->corsAllowedOrigins = $corsAllowedOrigins;

        return $this;
    }

    public function getFileS3RenditionBucket(): string
    {
        return $this->fileS3RenditionBucket;
    }

    public function setFileS3RenditionBucket(string $fileS3RenditionBucket): static
    {
        $this->fileS3RenditionBucket = $fileS3RenditionBucket;

        return $this;
    }

    public function getRenditions(): RenditionsConfiguration
    {
        return $this->renditions ?? new RenditionsConfiguration();
    }

    public function setRenditions(RenditionsConfiguration $renditions): static
    {
        $this->renditions = $renditions;

        return $this;
    }

    public function getWorkers(): WorkersConfiguration
    {
        return $this->workers ?? new WorkersConfiguration();
    }

    public function setWorkers(WorkersConfiguration $workers): static
    {
        $this->workers = $workers;

        return $this;
    }

    public function getJwt(): JwtConfiguration
    {
        return $this->jwt ?? new JwtConfiguration();
    }

    public function setJwt(JwtConfiguration $jwt): static
    {
        $this->jwt = $jwt;

        return $this;
    }

    public function getWebDavImplicitElements(): string
    {
        return $this->webDavImplicitElements;
    }

    public function setWebDavImplicitElements(string $webDavImplicitElements): static
    {
        $this->webDavImplicitElements = $webDavImplicitElements;

        return $this;
    }

    public function getWebDavCopyMaxElements(): int
    {
        return $this->webDavCopyMaxElements;
    }

    public function setWebDavCopyMaxElements(int $webDavCopyMaxElements): static
    {
        $this->webDavCopyMaxElements = $webDavCopyMaxElements;

        return $this;
    }

    public function getWebDavCopyMaxSynchronousElements(): int
    {
        return $this->webDavCopyMaxSynchronousElements;
    }

    public function setWebDavCopyMaxSynchronousElements(int $webDavCopyMaxSynchronousElements): static
    {
        $this->webDavCopyMaxSynchronousElements = $webDavCopyMaxSynchronousElements;

        return $this;
    }

    public function getWebDavCopyMaxSynchronousBytes(): int
    {
        return $this->webDavCopyMaxSynchronousBytes;
    }

    public function setWebDavCopyMaxSynchronousBytes(int $webDavCopyMaxSynchronousBytes): static
    {
        $this->webDavCopyMaxSynchronousBytes = $webDavCopyMaxSynchronousBytes;

        return $this;
    }

    /**
     * Whether WebDAV must not change implicit files and folders at all.
     */
    public function areWebDavImplicitElementsReadOnly(): bool
    {
        return self::WEBDAV_IMPLICIT_ELEMENTS_READ_ONLY === $this->webDavImplicitElements;
    }

    public function getTokenMinLifetimeInSeconds(): int
    {
        return $this->tokenMinLifetimeInSeconds;
    }

    public function setTokenMinLifetimeInSeconds(int $tokenMinLifetimeInSeconds): static
    {
        $this->tokenMinLifetimeInSeconds = $tokenMinLifetimeInSeconds;

        return $this;
    }

    public function getTokenDefaultLifetimeInSeconds(): int
    {
        return $this->tokenDefaultLifetimeInSeconds;
    }

    public function setTokenDefaultLifetimeInSeconds(int $tokenDefaultLifetimeInSeconds): static
    {
        $this->tokenDefaultLifetimeInSeconds = $tokenDefaultLifetimeInSeconds;

        return $this;
    }

    public function getTokenMaxLifetimeInSeconds(): false|int
    {
        return $this->tokenMaxLifetimeInSeconds;
    }

    public function setTokenMaxLifetimeInSeconds(int|false $tokenMaxLifetimeInSeconds): static
    {
        $this->tokenMaxLifetimeInSeconds = $tokenMaxLifetimeInSeconds;

        return $this;
    }

    public function getTokenDeleteExpiredTokensAutomaticallyInSeconds(): int|false
    {
        return $this->tokenDeleteExpiredTokensAutomaticallyInSeconds;
    }

    public function setTokenDeleteExpiredTokensAutomaticallyInSeconds(int|false $tokenDeleteExpiredTokensAutomaticallyInSeconds): static
    {
        $this->tokenDeleteExpiredTokensAutomaticallyInSeconds = $tokenDeleteExpiredTokensAutomaticallyInSeconds;

        return $this;
    }

    public function getCacheEtagSeed(): string
    {
        return $this->cacheEtagSeed;
    }

    public function setCacheEtagSeed(string $cacheEtagSeed): static
    {
        $this->cacheEtagSeed = $cacheEtagSeed;

        return $this;
    }

    public function getCacheEtagUpperLimitInCollectionEndpoints(): int
    {
        return $this->cacheEtagUpperLimitInCollectionEndpoints;
    }

    public function setCacheEtagUpperLimitInCollectionEndpoints(int $cacheEtagUpperLimitInCollectionEndpoints): static
    {
        $this->cacheEtagUpperLimitInCollectionEndpoints = $cacheEtagUpperLimitInCollectionEndpoints;

        return $this;
    }

    public function getFileMaxFileSizeInBytes(): int
    {
        return $this->fileMaxFileSizeInBytes;
    }

    public function setFileMaxFileSizeInBytes(int $fileMaxFileSizeInBytes): static
    {
        $this->fileMaxFileSizeInBytes = $fileMaxFileSizeInBytes;

        return $this;
    }

    public function getFileUploadExpiresAfterFirstRequestInSeconds(): int
    {
        return $this->fileUploadExpiresAfterFirstRequestInSeconds;
    }

    public function setFileUploadExpiresAfterFirstRequestInSeconds(int $fileUploadExpiresAfterFirstRequestInSeconds): static
    {
        $this->fileUploadExpiresAfterFirstRequestInSeconds = $fileUploadExpiresAfterFirstRequestInSeconds;

        return $this;
    }

    public function getFileUploadChunkDigitsLength(): int
    {
        return $this->fileUploadChunkDigitsLength;
    }

    public function setFileUploadChunkDigitsLength(int $fileUploadChunkDigitsLength): static
    {
        if ($fileUploadChunkDigitsLength < 1) {
            throw new Exception('Chunk digits can not be less than 1.');
        }
        $this->fileUploadChunkDigitsLength = $fileUploadChunkDigitsLength;

        return $this;
    }

    public function getFileUploadMinChunkSizeInBytes(): int
    {
        return $this->fileUploadMinChunkSizeInBytes;
    }

    public function setFileUploadMinChunkSizeInBytes(int $fileUploadMinChunkSizeInBytes): static
    {
        $this->fileUploadMinChunkSizeInBytes = $fileUploadMinChunkSizeInBytes;

        return $this;
    }

    public function getFileUploadMaxChunkSizeInBytes(): int
    {
        return $this->fileUploadMaxChunkSizeInBytes;
    }

    public function setFileUploadMaxChunkSizeInBytes(int $fileUploadMaxChunkSizeInBytes): static
    {
        $this->fileUploadMaxChunkSizeInBytes = $fileUploadMaxChunkSizeInBytes;

        return $this;
    }

    public function getFileExpiredUploadCanBeDeletedAfterExpirationInSeconds(): int
    {
        return $this->fileExpiredUploadCanBeDeletedAfterExpirationInSeconds;
    }

    public function setFileExpiredUploadCanBeDeletedAfterExpirationInSeconds(int $fileExpiredUploadCanBeDeletedAfterExpirationInSeconds): static
    {
        $this->fileExpiredUploadCanBeDeletedAfterExpirationInSeconds = $fileExpiredUploadCanBeDeletedAfterExpirationInSeconds;

        return $this;
    }

    public function getFileFinishedUploadRetentionInSeconds(): int
    {
        return $this->fileFinishedUploadRetentionInSeconds;
    }

    public function setFileFinishedUploadRetentionInSeconds(int $fileFinishedUploadRetentionInSeconds): static
    {
        $this->fileFinishedUploadRetentionInSeconds = $fileFinishedUploadRetentionInSeconds;

        return $this;
    }

    public function getFileS3StorageBucket(): string
    {
        return $this->fileS3StorageBucket;
    }

    public function setFileS3StorageBucket(string $fileS3StorageBucket): static
    {
        $this->fileS3StorageBucket = $fileS3StorageBucket;

        return $this;
    }

    public function getFileS3UploadBucket(): string
    {
        return $this->fileS3UploadBucket;
    }

    public function setFileS3UploadBucket(string $fileS3UploadBucket): static
    {
        $this->fileS3UploadBucket = $fileS3UploadBucket;

        return $this;
    }

    public function getFileS3StorageBucketLevels(): int
    {
        return $this->fileS3StorageBucketLevels;
    }

    public function setFileS3StorageBucketLevels(int $fileS3StorageBucketLevels): static
    {
        $this->fileS3StorageBucketLevels = $fileS3StorageBucketLevels;

        return $this;
    }

    public function getFileS3StorageBucketLevelLength(): int
    {
        return $this->fileS3StorageBucketLevelLength;
    }

    public function setFileS3StorageBucketLevelLength(int $fileS3StorageBucketLevelLength): static
    {
        $this->fileS3StorageBucketLevelLength = $fileS3StorageBucketLevelLength;

        return $this;
    }

    public function getFileS3UploadBucketLevels(): int
    {
        return $this->fileS3UploadBucketLevels;
    }

    public function setFileS3UploadBucketLevels(int $fileS3UploadBucketLevels): static
    {
        $this->fileS3UploadBucketLevels = $fileS3UploadBucketLevels;

        return $this;
    }

    public function getFileS3UploadBucketLevelLength(): int
    {
        return $this->fileS3UploadBucketLevelLength;
    }

    public function setFileS3UploadBucketLevelLength(int $fileS3UploadBucketLevelLength): static
    {
        $this->fileS3UploadBucketLevelLength = $fileS3UploadBucketLevelLength;

        return $this;
    }

    public function getFileS3MaxHostConnections(): int
    {
        return $this->fileS3MaxHostConnections;
    }

    public function setFileS3MaxHostConnections(int $fileS3MaxHostConnections): static
    {
        $this->fileS3MaxHostConnections = $fileS3MaxHostConnections;

        return $this;
    }
}
