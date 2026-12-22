<?php

declare(strict_types=1);

namespace App\Command;

use App\Contract\MphfInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Helper\S3ProviderNameHelper;
use App\Service\Schema\SchemaCacheService;
use App\Style\EmberNexusStyle;
use AsyncAws\S3\Result\BucketExistsWaiter;
use AsyncAws\S3\S3Client;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Laudis\Neo4j\Databags\Statement;
use MongoDB\Model\BSONDocument;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use Predis\Client as RedisClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\OutputStyle;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'healthcheck', description: 'Check the health of the API and required databases.')]
class HealthcheckCommand extends Command
{
    private OutputStyle $io;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private RedisClient $redisClient,
        private AMQPStreamConnection $amqpStreamConnection,
        private S3Client $s3Client,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private MphfInterface $mphf,
        private RedisKeyFactory $redisKeyFactory,
        private SchemaCacheService $schemaCacheService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    private function getCypherVersion(): string
    {
        $cypherInfo = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                'CALL dbms.components() YIELD versions, edition UNWIND versions AS version RETURN version, edition;'
            )
        );
        $rawVersion = $cypherInfo->first()->get('version');
        if (!is_string($rawVersion)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property version as string, not %s.', get_debug_type($rawVersion))); // @codeCoverageIgnore
        }
        $rawEdition = $cypherInfo->first()->get('edition');
        if (!is_string($rawEdition)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property edition as string, not %s.', get_debug_type($rawEdition))); // @codeCoverageIgnore
        }

        return sprintf(
            '%s (%s)',
            $rawVersion,
            $rawEdition
        );
    }

    private function getMongoVersion(): string
    {
        $mongoClient = $this->mongoEntityManager->getClient();
        $mongoDatabase = $this->mongoEntityManager->getDatabase();
        if (null === $mongoDatabase) {
            throw new Exception('Mongo database name can not be null.');
        }
        $mongo = $mongoClient->selectDatabase($mongoDatabase)->command(['buildInfo' => 1]);

        /** @var array<int, BSONDocument> $documents */
        $documents = $mongo->toArray();
        /** @var array{version: string} $buildInfo */
        $buildInfo = $documents[0]->getArrayCopy();

        return $buildInfo['version'];
    }

    private function getElasticVersion(): string
    {
        $elasticClient = $this->elasticEntityManager->getClient();
        $elastic = $elasticClient->sendRequest(new Request('GET', '/'));

        /**
         * @var array{version: array{number: string}} $info
         *
         * @psalm-suppress PossiblyUndefinedMethod
         *
         * @phpstan-ignore-next-line
         */
        $info = $elastic->asArray();

        return $info['version']['number'];
    }

    private function getRedisVersion(): string
    {
        /** @var array{Server: array{redis_version: string}} $info */
        $info = $this->redisClient->info();

        return $info['Server']['redis_version'];
    }

    private function getRabbitMqVersion(): string
    {
        /** @var array{version: array{1: string}} $properties */
        $properties = $this->amqpStreamConnection->getServerProperties();

        return $properties['version'][1];
    }

    private function getS3Provider(): string
    {
        $storageBucketResult = $this->s3Client->bucketExists(['Bucket' => $this->emberNexusConfiguration->getFileS3StorageBucket()]);
        if (!$storageBucketResult->isSuccess()) {
            throw new Exception(sprintf('Unable to connect to bucket %s.', $this->emberNexusConfiguration->getFileS3StorageBucket()));
        }
        $uploadBucketResult = $this->s3Client->bucketExists(['Bucket' => $this->emberNexusConfiguration->getFileS3UploadBucket()]);
        if (!$uploadBucketResult->isSuccess()) {
            throw new Exception(sprintf('Unable to connect to bucket %s.', $this->emberNexusConfiguration->getFileS3UploadBucket()));
        }

        $renditionBucketResult = $this->s3Client->bucketExists(['Bucket' => $this->emberNexusConfiguration->getFileS3RenditionBucket()]);
        if (!$renditionBucketResult->isSuccess()) {
            throw new Exception(sprintf('Unable to connect to bucket %s.', $this->emberNexusConfiguration->getFileS3RenditionBucket()));
        }

        return S3ProviderNameHelper::normalize($this->getS3ServerHeader($storageBucketResult));
    }

    private function getS3ServerHeader(BucketExistsWaiter $result): ?string
    {
        foreach ($result->info()['response']->getHeaders(false) as $name => $values) {
            if ('server' === strtolower($name)) {
                return $values[0] ?? null;
            }
        }

        return null;
    }

    private function getTypeIndexStatus(): string
    {
        if (!$this->mphf->isAvailable()) {
            return 'not available, elements are resolved with untyped queries';
        }
        $version = $this->redisClient->get((string) $this->redisKeyFactory->getMphfVersionRedisKey());

        return sprintf('Go extension, published version: %s', is_string($version) ? $version : 'none yet, run mphf:build');
    }

    private function getSchemaCacheStatus(): string
    {
        $status = $this->schemaCacheService->getStatus();
        if (null === $status['generation']) {
            return 'not available, schemas are read from the database';
        }

        return null === $status['builtAt']
            ? sprintf('generation %d, not built yet', $status['generation'])
            : sprintf('generation %d, built at %s', $status['generation'], $status['builtAt']);
    }

    private function getAlpineVersion(): string
    {
        $alpineVersion = \Safe\shell_exec('cat /etc/os-release | grep -i version') ?? '=unknown';

        /**
         * @psalm-suppress PossiblyUndefinedArrayOffset
         */
        return trim(explode('=', $alpineVersion, 2)[1]);
    }

    private function getCaddyVersion(): string
    {
        $caddyVersion = 'unknown';
        $caddyVersionEnv = getenv('CADDY_VERSION');
        if (is_string($caddyVersionEnv)) {
            $caddyVersion = \Safe\preg_replace('/[^0-9.]/', '', $caddyVersionEnv);
        }

        /** @var string $caddyVersion */
        return $caddyVersion;
    }

    private function getFrankenPhpVersion(): string
    {
        $frankenPhpVersion = 'unknown';
        $frankenPhpVersionOutput = getenv('FRANKENPHP_VERSION');
        if (is_string($frankenPhpVersionOutput)) {
            $frankenPhpVersion = \Safe\preg_replace('/[^0-9.]/', '', $frankenPhpVersionOutput);
        }

        /** @var string $frankenPhpVersion */
        return $frankenPhpVersion;
    }

    /**
     * @psalm-suppress InvalidFalsableReturnType
     * @psalm-suppress FalsableReturnStatement
     */
    private function getPhpVersion(): string
    {
        return phpversion();
    }

    /**
     * @psalm-suppress PossiblyUndefinedArrayOffset
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('Healthcheck');

        $this->io->startSection('Check if databases are online');
        $this->io->writeln(sprintf('Neo4j version:         %s', $this->getCypherVersion()));
        $this->io->writeln(sprintf('MongoDB version:       %s', $this->getMongoVersion()));
        $this->io->writeln(sprintf('Elasticsearch version: %s', $this->getElasticVersion()));
        $this->io->writeln(sprintf('Redis version:         %s', $this->getRedisVersion()));
        $this->io->writeln(sprintf('RabbitMQ version:      %s', $this->getRabbitMqVersion()));
        $this->io->writeln(sprintf('S3 provider:           %s', $this->getS3Provider()));
        $this->io->stopSection('All databases are online.');

        $this->io->startSection('Check runtime');
        $this->io->writeln(sprintf('Alpine version:        %s', $this->getAlpineVersion()));
        $this->io->writeln(sprintf('Caddy version:         %s', $this->getCaddyVersion()));
        $this->io->writeln(sprintf('FrankenPHP version:    %s', $this->getFrankenPhpVersion()));
        $this->io->writeln(sprintf('PHP version:           %s', $this->getPhpVersion()));
        $this->io->stopSection('Runtime is ok.');

        $this->io->startSection('Check caches and indices');
        $this->io->writeln(sprintf('Type index:            %s', $this->getTypeIndexStatus()));
        $this->io->writeln(sprintf('Schema cache:          %s', $this->getSchemaCacheStatus()));
        $this->io->stopSection('Caches and indices are ok.');

        $this->io->startSection('Check API');

        $client = new Client(['timeout' => 3]);
        $res = $client->request('GET', 'http://localhost');
        if (200 !== $res->getStatusCode() && 429 !== $res->getStatusCode()) {
            throw new Exception(sprintf('Get index endpoint is not online, expected status code 200 or 429, got %s.', $res->getStatusCode()));
        }
        $this->io->writeln('Get index endpoint is online.');

        $this->io->stopSection('API is ok.');

        $this->io->finalMessage('Status is ok.');

        return Command::SUCCESS;
    }
}
