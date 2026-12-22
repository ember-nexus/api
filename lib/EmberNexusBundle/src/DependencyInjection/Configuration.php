<?php

declare(strict_types=1);

namespace EmberNexusBundle\DependencyInjection;

use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\JwtConfiguration;
use EmberNexusBundle\Service\RenditionsConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function Safe\preg_match;

class Configuration implements ConfigurationInterface
{
    public const int HALF_AN_HOUR_IN_SECONDS = 1800;
    public const int THREE_HOURS_IN_SECONDS = 3600 * 3;
    public const int THIRTEEN_MONTHS_IN_SECONDS = 3600 * 24 * (365 + 31);
    public const int TWO_WEEKS_IN_SECONDS = 3600 * 24 * 14;
    public const int CACHE_ETAG_DEFAULT_UPPER_LIMIT_IN_COLLECTION_ENDPOINTS = 100;
    public const int EXPRESSION_WARNING_LENGTH = 512;
    public const int EXPRESSION_MAX_LENGTH = 10 * 1024;
    public const int EXPRESSION_TIMEOUT_IN_MILLISECONDS = 5000;
    public const int EXPRESSION_MAX_GEO_POSITIONS = 1000;
    public const int SIZE_OF_10GIB_IN_BYTES = 10 * 1024 * 1024 * 1024;
    public const int SIZE_OF_101MIB_IN_BYTES = 101 * 1024 * 1024;
    public const int SIZE_OF_5MIB_IN_BYTES = 5 * 1024 * 1024;
    public const int ONE_HOUR_IN_SECONDS = 3600;
    public const int ONE_DAY_IN_SECONDS = 86400;
    public const int ONE_WEEK_IN_SECONDS = 604800;

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('ember_nexus');
        $rootNode = $treeBuilder->getRootNode();
        $rootNode
            ->children()

            ->arrayNode(EmberNexusConfiguration::ROLES)
                ->info('Roles are named sets of capabilities, which can be assigned to users. Capabilities unlock instance-wide features and do not grant access to elements, except that user.manage and group.manage make all users and groups readable. Defining roles replaces the default roles completely, e.g. to define a limited admin role or none at all. Allowed capabilities are role.assign, user.manage, group.manage, index.manage, schema.manage, embedding.create, lock.unlock and the wildcard "*", which stands for all capabilities. The default is the single role admin with the capability "*"; the key of each entry is the name of the role.')
                ->example([
                    EmberNexusConfiguration::DEFAULT_ADMIN_ROLE => [EmberNexusConfiguration::ROLES_CAPABILITIES => [EmberNexusConfiguration::CAPABILITY_WILDCARD]],
                    'schema-manager' => [EmberNexusConfiguration::ROLES_CAPABILITIES => [EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE]],
                ])
                ->normalizeKeys(false)
                ->useAttributeAsKey('name', false)
                ->defaultValue([EmberNexusConfiguration::DEFAULT_ADMIN_ROLE => [EmberNexusConfiguration::ROLES_CAPABILITIES => [EmberNexusConfiguration::CAPABILITY_WILDCARD]]])
                ->arrayPrototype()
                    ->children()
                        ->arrayNode(EmberNexusConfiguration::ROLES_CAPABILITIES)
                            ->info('Capabilities of the role.')
                            ->isRequired()
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->validate()
                    ->always(self::validateRoles(...))
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::PAGE_SIZE)
                ->info('Affects how many elements can be returned in collection responses.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::PAGE_SIZE_MIN)
                        ->info('Minimum number of elements which are always returned, if they exist.')
                        ->min(1)
                        ->defaultValue(5)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::PAGE_SIZE_DEFAULT)
                        ->info('Default number of elements which are returned if they exist.')
                        ->min(1)
                        ->defaultValue(25)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::PAGE_SIZE_MAX)
                        ->info('Maximum number of elements which are returned in a single response. Should not be way more than 100, as performance problems may arise.')
                        ->min(1)
                        ->defaultValue(100)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::REGISTER)
                ->info('Handles the /register endpoint.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode(EmberNexusConfiguration::REGISTER_ENABLED)
                        ->info('If true, the /register endpoint is active and anonymous users can create accounts.')
                        ->defaultTrue()
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::REGISTER_UNIQUE_IDENTIFIER)
                        ->info('The property name of the identifier. Identifier must be unique across the API, usually the email.')
                        ->defaultValue('email')
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::REGISTER_UNIQUE_IDENTIFIER_REGEX)
                        ->info('Either false or a regex for checking the identifier content. Defaults to a loose check for an "@" sign, since the identifier is an email address by default.')
                        ->defaultValue('/^[^\s@]+@[^\s@]+$/')
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::REGISTER_DEFAULT_ROLES)
                        ->info('Roles which are assigned to users when they register via the /register endpoint, e.g. a member role. Every role must be defined in "roles". The roles are assigned once, when the account is created; changing this list does not affect existing users. Users created via the command user:create only get the roles given explicitly.')
                        ->example(['member'])
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::EXPRESSION)
                ->info('Configures settings related to the execution of expressions')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::EXPRESSION_WARNING_LENGTH)
                        ->info('Minimum length for executable expressions to trigger a warning in the logs.')
                        ->min(1)
                        ->defaultValue(self::EXPRESSION_WARNING_LENGTH)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::EXPRESSION_MAX_LENGTH)
                        ->info('Maximum length for executable expressions. Exceeding the limit will throw an exception.')
                        ->min(1)
                        ->defaultValue(self::EXPRESSION_MAX_LENGTH)
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::EXPRESSION_TIMEOUT_IN_MILLISECONDS)
                        ->info(sprintf('Maximum runtime of the Go Expr Lang CLI call in milliseconds, at least %d. Can be set to null to disable the limit.', EmberNexusConfiguration::EXPRESSION_MIN_TIMEOUT_IN_MILLISECONDS))
                        ->defaultValue(self::EXPRESSION_TIMEOUT_IN_MILLISECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::EXPRESSION_MAX_GEO_POSITIONS)
                        ->info('Maximum number of positions which one call of a geo function (e.g. geoContains) reads, summed over its geometry arguments. Larger inputs fail the expression.')
                        ->min(1)
                        ->defaultValue(self::EXPRESSION_MAX_GEO_POSITIONS)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::EMBEDDING)
                ->info('Configures the providers which turn texts into vectors (embeddings). Providers must offer the request and response format of OpenAI\'s POST /v1/embeddings, which is supported by most hosted and local inference servers. Vector properties of schemas and the search step text-embedding reference providers by their name.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode(EmberNexusConfiguration::EMBEDDING_PROVIDERS)
                        ->info('Embedding providers, the key of each entry is the name of the provider. No provider is defined by default.')
                        ->example([
                            'openai' => [
                                EmberNexusConfiguration::EMBEDDING_PROVIDER_URL => 'https://api.openai.com/v1/embeddings',
                                EmberNexusConfiguration::EMBEDDING_PROVIDER_MODEL => 'text-embedding-3-small',
                                EmberNexusConfiguration::EMBEDDING_PROVIDER_DIMENSIONS => 1536,
                                EmberNexusConfiguration::EMBEDDING_PROVIDER_API_KEY => '%env(OPENAI_API_KEY)%',
                            ],
                        ])
                        ->normalizeKeys(false)
                        ->useAttributeAsKey('name', false)
                        ->arrayPrototype()
                            ->children()
                                ->scalarNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_URL)
                                    ->info('URL of the endpoint, e.g. https://api.openai.com/v1/embeddings.')
                                    ->isRequired()
                                    ->cannotBeEmpty()
                                ->end()
                                ->scalarNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_MODEL)
                                    ->info('Name of the model, sent as "model" with every request.')
                                    ->isRequired()
                                    ->cannotBeEmpty()
                                ->end()
                                ->integerNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_DIMENSIONS)
                                    ->info('Number of dimensions of the vectors which the model returns. Vector properties which use the provider get this number of dimensions, vectors of other lengths are rejected.')
                                    ->isRequired()
                                    ->min(1)
                                ->end()
                                ->scalarNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_API_KEY)
                                    ->info('Sent as bearer token in the Authorization header, if set. Use an environment variable or a Symfony secret, e.g. "%env(OPENAI_API_KEY)%", instead of writing the key into the file.')
                                    ->defaultNull()
                                ->end()
                                ->booleanNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_SEND_DIMENSIONS)
                                    ->info('If true, the number of dimensions is sent as "dimensions" with every request. Only some models support it, e.g. OpenAI\'s text-embedding-3 models, which can shorten their vectors.')
                                    ->defaultFalse()
                                ->end()
                                ->booleanNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_BATCH)
                                    ->info('If true, the background job sends several texts in one request, which is faster and often cheaper. Disable it for providers which accept a single text only.')
                                    ->defaultTrue()
                                ->end()
                                ->integerNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_BATCH_SIZE)
                                    ->info('Maximum number of texts in one request, if batch is true.')
                                    ->min(1)
                                    ->defaultValue(EmbeddingProviderConfiguration::DEFAULT_BATCH_SIZE)
                                ->end()
                                ->integerNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_CONCURRENCY)
                                    ->info('Maximum number of requests the background job sends to this provider at the same time. Requests to different providers always run at the same time.')
                                    ->min(1)
                                    ->defaultValue(EmbeddingProviderConfiguration::DEFAULT_CONCURRENCY)
                                ->end()
                                ->integerNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_TIMEOUT_IN_SECONDS)
                                    ->info('Maximum duration of one request in seconds, including the connection.')
                                    ->min(1)
                                    ->defaultValue(EmbeddingProviderConfiguration::DEFAULT_TIMEOUT_IN_SECONDS)
                                ->end()
                                ->scalarNode(EmberNexusConfiguration::EMBEDDING_PROVIDER_CA_FILE)
                                    ->info('Path of a file with the certificates of trusted certificate authorities (PEM). If not set, the certificate bundle of the system is used, /etc/ssl/certs/ca-certificates.crt in the Docker image.')
                                    ->defaultNull()
                                ->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->always(self::validateEmbeddingProviderNames(...))
                        ->end()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::SEARCH)
                ->info('Configures settings related to the search endpoint.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode(EmberNexusConfiguration::SEARCH_EXPLAIN_FAILURES)
                        ->info('If true, failed search steps and expressions are explained with the debug data and allowlisted diagnostics of the database. If false, only a short 400 error is returned, without debug data and failure details.')
                        ->defaultTrue()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::ELEMENT_ACCESS)
                ->info('Configures the GET /{id}/access endpoint, which lists who is allowed to do what with an element.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::ELEMENT_ACCESS_MAX_PRINCIPALS)
                        ->info('Maximum number of distinct users and groups in one response. If more would be listed, the list is cut and "truncated" is set to true.')
                        ->min(1)
                        ->defaultValue(50)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::SCHEMA)
                ->info('Configures the schemas of types.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::SCHEMA_MAX_RULES)
                        ->info('Maximum number of rules of one schema. Every rule is evaluated on every write of an element of the type, so more rules make writes slower.')
                        ->min(0)
                        ->defaultValue(16)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::MPHF)
                ->info('Configures the schedule of the element type index (id to type lookup table), which is built by the mphf:build command. The command runs every few minutes, but only builds if the next build time has come or the Redis overlay is big.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::MPHF_INTERVAL_IN_SECONDS)
                        ->info('Time between two scheduled builds. At most 7 days.')
                        ->min(1)
                        ->max(self::ONE_WEEK_IN_SECONDS)
                        ->defaultValue(self::ONE_DAY_IN_SECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::MPHF_VARIANCE_INTERVAL_IN_SECONDS)
                        ->info('After each build, the next build time is moved by a random part of this value, earlier or later, so that instances which run side by side do not build at the same time. Must not be bigger than the interval.')
                        ->min(0)
                        ->defaultValue(self::THREE_HOURS_IN_SECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::MPHF_OVERLAY_THRESHOLD_IN_ELEMENTS)
                        ->info('If more elements than this were created since the last build, the next run of mphf:build builds right away, whatever the next build time is.')
                        ->min(0)
                        ->defaultValue(100000)
                    ->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $mphf): bool => $mphf[EmberNexusConfiguration::MPHF_VARIANCE_INTERVAL_IN_SECONDS] > $mphf[EmberNexusConfiguration::MPHF_INTERVAL_IN_SECONDS])
                    ->thenInvalid(sprintf('"%s" must not be bigger than "%s", the next build could be scheduled in the past.', EmberNexusConfiguration::MPHF_VARIANCE_INTERVAL_IN_SECONDS, EmberNexusConfiguration::MPHF_INTERVAL_IN_SECONDS))
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::INSTANCE_CONFIGURATION)
                ->info('Configures the /instance-configuration endpoint.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode(EmberNexusConfiguration::INSTANCE_CONFIGURATION_ENABLED)
                        ->info('If true, enables the endpoint. If false, 403 error messages are returned.')
                        ->defaultTrue()
                    ->end()
                    ->booleanNode(EmberNexusConfiguration::INSTANCE_CONFIGURATION_SHOW_VERSION)
                        ->info('If false, the version number is omitted.')
                        ->defaultTrue()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::CORS)
                ->info('Configures Cross-Origin Resource Sharing (CORS).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->variableNode(EmberNexusConfiguration::CORS_ALLOWED_ORIGINS)
                        ->info('Origins which may use the API from a browser, either a single origin, a list of origins (e.g. "https://app.example.com") or "*" for all origins. If not set, the origin of each request is sent back (parrot mode), i.e. every origin is allowed. Responses to requests from unlisted origins carry no Access-Control-Allow-Origin header.')
                        ->defaultNull()
                        ->beforeNormalization()
                            ->ifString()
                            ->then(static fn (string $origin): array => [$origin])
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (mixed $origins): bool => null !== $origins && (!is_array($origins) || 0 === count($origins) || [] !== array_filter($origins, static fn (mixed $origin): bool => !is_string($origin) || '' === $origin)))
                            ->thenInvalid('"allowedOrigins" must be null, a non-empty string or a non-empty list of non-empty strings.')
                        ->end()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::WEBDAV)
                ->info('Configures the WebDAV endpoints.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->enumNode(EmberNexusConfiguration::WEBDAV_IMPLICIT_ELEMENTS)
                        ->info('How WebDAV writes to implicit files and folders, i.e. elements which are not of the type File or Folder, but appear as such because they have a file or own one. "binaryOnly": deleting removes only the binary, the element stays. "readOnly": all WebDAV write operations on implicit elements are answered with 403. Recursive deletes follow the same setting.')
                        ->values([EmberNexusConfiguration::WEBDAV_IMPLICIT_ELEMENTS_BINARY_ONLY, EmberNexusConfiguration::WEBDAV_IMPLICIT_ELEMENTS_READ_ONLY])
                        ->defaultValue(EmberNexusConfiguration::WEBDAV_IMPLICIT_ELEMENTS_BINARY_ONLY)
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::WEBDAV_COPY)
                        ->info('Limits of the WebDAV method COPY.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode(EmberNexusConfiguration::WEBDAV_COPY_MAX_ELEMENTS)
                                ->info('Maximum number of files and folders which one request may copy, larger ones are refused with 409.')
                                ->min(1)
                                ->defaultValue(2500)
                            ->end()
                            ->integerNode(EmberNexusConfiguration::WEBDAV_COPY_MAX_SYNCHRONOUS_ELEMENTS)
                                ->info('Copies of up to this many files and folders are done within the request, larger ones by cron:copy-descendants.')
                                ->min(0)
                                ->defaultValue(25)
                            ->end()
                            ->integerNode(EmberNexusConfiguration::WEBDAV_COPY_MAX_SYNCHRONOUS_BYTES)
                                ->info('Copies whose files are larger than this in total are done by cron:copy-descendants.')
                                ->min(0)
                                ->defaultValue(536870912)
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::RENDITIONS)
                ->info('Configures renditions, i.e. machine-made derivatives of the file of an element (thumbnails, previews, ...), which are written by workers.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::RENDITIONS_RETRY_AFTER)
                        ->info('Seconds sent as Retry-After when a rendition does not exist yet and its generation was requested. This is a guess, not a measured value.')
                        ->min(0)
                        ->defaultValue(360)
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::RENDITIONS_DEFINITIONS)
                        ->info('Rendition definitions by name. The name must match [a-z0-9][a-z0-9._-]* with at most 64 characters and must not be a valid element id. The API only knows name, description and size limit; "config" is passed to workers as it is. Defining any entry replaces the defaults.')
                        ->useAttributeAsKey('name')
                        ->arrayPrototype()
                            ->children()
                                ->scalarNode(EmberNexusConfiguration::RENDITIONS_DEFINITION_DESCRIPTION)->defaultValue('')->end()
                                ->integerNode(EmberNexusConfiguration::RENDITIONS_DEFINITION_MAX_SIZE)
                                    ->info('Maximum size of the rendition in bytes, also capped by the global upload limit and 100 MB.')
                                    ->min(1)
                                    ->max(RenditionsConfiguration::MAX_SIZE_LIMIT)
                                    ->defaultValue(1048576)
                                ->end()
                                ->variableNode(EmberNexusConfiguration::RENDITIONS_DEFINITION_CONFIG)
                                    ->info('Opaque configuration for workers, e.g. width, height and format.')
                                    ->defaultValue([])
                                    ->validate()
                                        ->ifTrue(static fn (mixed $value): bool => !is_array($value))
                                        ->thenInvalid('"config" must be a map.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->defaultValue(RenditionsConfiguration::DEFAULT_DEFINITIONS)
                        ->validate()
                            ->always(static function (array $definitions): array {
                                foreach (array_keys($definitions) as $name) {
                                    RenditionsConfiguration::assertValidName((string) $name);
                                }

                                return $definitions;
                            })
                        ->end()
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::WORKERS)
                ->info('Configures workers, which process elements in the background, and their jobs.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode(EmberNexusConfiguration::WORKERS_MATCH_IN_REQUEST)
                        ->info('Whether workers are matched during the write request. If false, the matching is done in the background; clients may also ask for that per request.')
                        ->defaultTrue()
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_TOKEN_TTL_IN_SECONDS)
                        ->info('Lifetime of the JWT of a job; heartbeats issue a new one.')
                        ->min(1)
                        ->defaultValue(1800)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_MAX_JOB_DURATION_IN_SECONDS)
                        ->info('Hard limit of the duration of a job, including heartbeats.')
                        ->min(1)
                        ->defaultValue(86400)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_START_WINDOW_IN_SECONDS)
                        ->info('Jobs which were not handed out to a worker within this time are dropped.')
                        ->min(1)
                        ->defaultValue(1209600)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_MAX_ATTEMPTS)
                        ->info('Number of attempts of a job before it is dead lettered or passed to the next candidate.')
                        ->min(1)
                        ->defaultValue(5)
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::WORKERS_BACKOFF_IN_SECONDS)
                        ->info('Delay before attempt 2, 3 and all following ones. The effective delay is rounded up to the next timeout check.')
                        ->integerPrototype()->min(0)->end()
                        ->defaultValue([180, 600, 3600])
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::WORKERS_DEAD_LETTER_REPLAY_IN_SECONDS)
                        ->info('Delays of the automatic replays of dead letters; after the last one the job stays dead.')
                        ->integerPrototype()->min(1)->end()
                        ->defaultValue([3600, 21600, 86400])
                    ->end()
                    ->arrayNode(EmberNexusConfiguration::WORKERS_PRIORITY_WEIGHTS)
                        ->info('Relative frequency in which the endpoint next takes jobs of the priorities.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode(WorkersConfiguration::PRIORITY_HIGH)->min(1)->defaultValue(6)->end()
                            ->integerNode(WorkersConfiguration::PRIORITY_NORMAL)->min(1)->defaultValue(3)->end()
                            ->integerNode(WorkersConfiguration::PRIORITY_LOW)->min(1)->defaultValue(1)->end()
                        ->end()
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_TIMEOUT_CHECK_INTERVAL_IN_SECONDS)
                        ->info('Time until the reminder of a job is checked. Crashed jobs are detected this long (plus the start delay of the background job) after their deadline.')
                        ->min(1)
                        ->defaultValue(180)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::WORKERS_ENQUEUE_ALL_PAUSE_THRESHOLD)
                        ->info('worker:run --all pauses while the low priority queue of the worker holds more jobs than this.')
                        ->min(1)
                        ->defaultValue(1000)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::JWT)
                ->info('Configures the JWTs which the API issues, e.g. for the jobs of workers.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode(EmberNexusConfiguration::JWT_SIGNING_KID)
                        ->info('kid of the key in the JWT key folder which signs new JWTs. Without it, no JWTs are issued. Every key of the folder verifies.')
                        ->defaultNull()
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::JWT_ISSUER)
                        ->info('Value of the iss claim of issued JWTs, which is also required when verifying them.')
                        ->cannotBeEmpty()
                        ->defaultValue(JwtConfiguration::DEFAULT_ISSUER)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::TOKEN)
                ->info('Configures token settings.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::TOKEN_MIN_LIFETIME_IN_SECONDS)
                        ->info('Minimum lifetime of created tokens.')
                        ->defaultValue(self::HALF_AN_HOUR_IN_SECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::TOKEN_DEFAULT_LIFETIME_IN_SECONDS)
                        ->info('Default lifetime of created tokens.')
                        ->defaultValue(self::THREE_HOURS_IN_SECONDS)
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::TOKEN_MAX_LIFETIME_IN_SECONDS)
                        ->info('Maximum lifetime of created tokens. Can be set to false to disable maximum limit.')
                        ->defaultValue(self::THIRTEEN_MONTHS_IN_SECONDS)
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::TOKEN_DELETE_EXPIRED_TOKENS_AUTOMATICALLY_IN_SECONDS)
                        ->info('Expired tokens will be deleted after defined time. Can be set to false to disable auto delete feature.')
                        ->defaultValue(self::TWO_WEEKS_IN_SECONDS)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::CACHE)
                ->info('Configures the cache.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode(EmberNexusConfiguration::CACHE_ETAG_SEED)
                        ->info('Seed used to generate Etag values. Changing it invalidates all data cached by clients.')
                        ->defaultValue('')
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::CACHE_ETAG_UPPER_LIMIT_IN_COLLECTION_ENDPOINTS)
                        ->info('Maximum number of items in a collection for which to generate Etags. Bigger collection do not contain Etags due to performance problems.')
                        ->defaultValue(self::CACHE_ETAG_DEFAULT_UPPER_LIMIT_IN_COLLECTION_ENDPOINTS)
                    ->end()
                ->end()
            ->end()

            ->arrayNode(EmberNexusConfiguration::FILE)
                ->info('Configures behavior related to files.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode(EmberNexusConfiguration::FILE_MAX_FILE_SIZE_IN_BYTES)
                        ->info('Maximum supported file size in bytes. Note: Upstream services like S3 have limits of their own (5TB).')
                        ->min(1)
                        ->defaultValue(self::SIZE_OF_10GIB_IN_BYTES)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_UPLOAD_EXPIRES_AFTER_FIRST_REQUEST_IN_SECONDS)
                        ->info('Number of seconds after which unfinished uploads are expired.')
                        ->min(0)
                        ->defaultValue(self::THREE_HOURS_IN_SECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_UPLOAD_CHUNK_DIGITS_LENGTH)
                        ->info('Number of digits for the upload chunk counter. Number of max chunks can be limited by upstream services, e.g. AWS can only support up to 10.000 chunks, i.e. a chunk digits length of 4.')
                        ->min(1)
                        ->defaultValue(4)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_UPLOAD_MIN_CHUNK_SIZE_IN_BYTES)
                        ->info('Minimum size in bytes of uploaded chunks. Limited by the S3 provider, e.g. AWS requires that chunks are at least 5 MiB big.')
                        ->min(0)
                        ->defaultValue(self::SIZE_OF_5MIB_IN_BYTES)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_UPLOAD_MAX_CHUNK_SIZE_IN_BYTES)
                        ->info('Maximum size in bytes of uploaded chunks. Limited by the S3 provider, Caddy and the PHP configuration.')
                        ->min(1)
                        ->defaultValue(self::SIZE_OF_101MIB_IN_BYTES)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_EXPIRED_UPLOAD_CAN_BE_DELETED_AFTER_EXPIRATION_IN_SECONDS)
                        ->info('Grace period after an upload expires during which the cron:delete-expired-uploads command will not yet delete it. Gives clients a bit of leeway past the expiration date before their partial upload and its S3 chunks are removed.')
                        ->min(0)
                        ->defaultValue(self::ONE_HOUR_IN_SECONDS)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_FINISHED_UPLOAD_RETENTION_IN_SECONDS)
                        ->info('How long the record of a finished (completed or failed) resumable upload stays available for status requests; afterwards its URL answers 404. Counted from the end of the finalization, the record is deleted by the cron:delete-expired-uploads command once this period and its grace period have passed.')
                        ->min(0)
                        ->defaultValue(self::THREE_HOURS_IN_SECONDS)
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET)
                        ->info('Name of the S3 bucket used for storage of files. Multiple S3 providers are supported (e.g. MinIO, VersityGW, SeaweedFS), but this bucket and the upload bucket must be hosted on the same S3 provider/instance, and must not share the same name.')
                        ->defaultValue('api-storage')
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET)
                        ->info('Name of the S3 bucket used for temporary storage of uploads. Must be hosted on the same S3 provider/instance as the storage bucket, and must not share its name.')
                        ->defaultValue('api-upload')
                    ->end()
                    ->scalarNode(EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET)
                        ->info('Name of the S3 bucket used for renditions (thumbnails, previews, ...). Must be hosted on the same S3 provider/instance as the storage bucket, and must not share its name with the storage or upload bucket. Uses the same folder levels as the storage bucket.')
                        ->defaultValue('api-renditions')
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVELS)
                        ->info('Number of levels (folders) used within the S3 storage bucket.')
                        ->min(1)
                        ->defaultValue(3)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET_LEVEL_LENGTH)
                        ->info('Number of characters used for each level (folder) in the S3 storage bucket.')
                        ->min(1)
                        ->defaultValue(2)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVELS)
                        ->info('Number of levels (folders) used within the S3 upload bucket.')
                        ->min(1)
                        ->defaultValue(2)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET_LEVEL_LENGTH)
                        ->info('Number of characters used for each level (folder) in the S3 upload bucket.')
                        ->min(1)
                        ->defaultValue(2)
                    ->end()
                    ->integerNode(EmberNexusConfiguration::FILE_S3_MAX_HOST_CONNECTIONS)
                        ->info('Maximum number of concurrent HTTP connections kept open to the S3 host. Used to parallelize otherwise sequential S3 operations, e.g. copying the parts of a large file during merge. Must be greater than 1.')
                        ->min(2)
                        ->defaultValue(16)
                    ->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $file): bool => $file[EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET] === $file[EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET])
                    ->thenInvalid(sprintf('"%s" and "%s" must not be the same bucket name.', EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET, EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET))
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $file): bool => $file[EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET] === $file[EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET] || $file[EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET] === $file[EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET])
                    ->thenInvalid(sprintf('"%s" must not share its name with "%s" or "%s".', EmberNexusConfiguration::FILE_S3_RENDITION_BUCKET, EmberNexusConfiguration::FILE_S3_STORAGE_BUCKET, EmberNexusConfiguration::FILE_S3_UPLOAD_BUCKET))
                ->end()
            ->end()

            ->end()
            ->validate()
                ->always(self::validateRegisterDefaultRoles(...))
            ->end()
        ;

        return $treeBuilder;
    }

    /**
     * Default roles of the registration must exist, otherwise the API refuses to start.
     *
     * @param array<array-key, mixed> $configuration
     *
     * @return array<array-key, mixed>
     */
    private static function validateRegisterDefaultRoles(array $configuration): array
    {
        /** @psalm-suppress MixedAssignment */
        $roles = $configuration[EmberNexusConfiguration::ROLES] ?? [];
        /** @psalm-suppress MixedAssignment */
        $register = $configuration[EmberNexusConfiguration::REGISTER] ?? [];
        /** @psalm-suppress MixedAssignment */
        $defaultRoles = is_array($register) ? ($register[EmberNexusConfiguration::REGISTER_DEFAULT_ROLES] ?? []) : [];
        if (!is_array($roles) || !is_array($defaultRoles)) {
            return $configuration;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($defaultRoles as $defaultRole) {
            if (!is_string($defaultRole)) {
                throw new InvalidConfigurationException(sprintf('Default roles of the registration must be role names, got %s.', get_debug_type($defaultRole)));
            }
            if (!array_key_exists($defaultRole, $roles)) {
                throw new InvalidConfigurationException(sprintf("Default role '%s' of the registration is not defined in the roles of the configuration; defined roles are: %s.", $defaultRole, [] === $roles ? 'none' : implode(', ', array_map(strval(...), array_keys($roles)))));
            }
        }

        return $configuration;
    }

    /**
     * @param array<array-key, mixed> $providers
     *
     * @return array<array-key, mixed>
     */
    private static function validateEmbeddingProviderNames(array $providers): array
    {
        foreach (array_keys($providers) as $name) {
            if (!preg_match(EmberNexusConfiguration::EMBEDDING_PROVIDER_NAME_REGEX, (string) $name)) {
                throw new InvalidConfigurationException(sprintf("Embedding provider name '%s' is invalid, it must match %s.", $name, EmberNexusConfiguration::EMBEDDING_PROVIDER_NAME_REGEX));
            }
        }

        return $providers;
    }

    /**
     * @param array<array-key, array{capabilities: array<array-key, mixed>}> $roles
     *
     * @return array<array-key, array{capabilities: array<array-key, mixed>}>
     */
    private static function validateRoles(array $roles): array
    {
        foreach ($roles as $roleName => $role) {
            $roleName = (string) $roleName;
            if (!preg_match(EmberNexusConfiguration::ROLE_NAME_REGEX, $roleName)) {
                throw new InvalidConfigurationException(sprintf("Role name '%s' is invalid, it must match %s.", $roleName, EmberNexusConfiguration::ROLE_NAME_REGEX));
            }
            /** @psalm-suppress MixedAssignment */
            foreach ($role[EmberNexusConfiguration::ROLES_CAPABILITIES] as $capability) {
                if (EmberNexusConfiguration::CAPABILITY_WILDCARD !== $capability && !(is_string($capability) && EmberNexusConfiguration::isBuiltInCapability($capability))) {
                    throw new InvalidConfigurationException(sprintf("Role '%s' references the unknown capability '%s'; known capabilities are %s and the wildcard '%s'.", $roleName, is_string($capability) ? $capability : get_debug_type($capability), implode(', ', EmberNexusConfiguration::BUILT_IN_CAPABILITIES), EmberNexusConfiguration::CAPABILITY_WILDCARD));
                }
            }
        }

        return $roles;
    }
}
