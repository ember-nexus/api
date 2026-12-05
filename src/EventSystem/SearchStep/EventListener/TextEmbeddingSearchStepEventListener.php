<?php

declare(strict_types=1);

namespace App\EventSystem\SearchStep\EventListener;

use App\EventSystem\SearchStep\Event\SearchStepEvent;
use App\Exception\EmbeddingProviderException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Server503ServiceUnavailableExceptionFactory;
use App\Service\CapabilityService;
use App\Service\Embedding\EmbeddingProviderClient;
use App\Service\ExpressionService;
use App\Type\SearchStepType;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Turns a text into a vector with an embedding provider, e.g. for a kNN query of a later Elasticsearch step. It does not
 * search itself, its result is `{vector, provider, dimensions}`.
 *
 * The query is the text, or an expression in `{{ }}` which returns it, e.g. `{{ text }}` for saved searches with the
 * parameter `text`. The parameter `provider` names the embedding provider. Every call is a request to the provider,
 * which can cost money, so the step requires the capability `embedding.create`.
 */
class TextEmbeddingSearchStepEventListener
{
    public const SearchStepType TYPE = SearchStepType::TEXT_EMBEDDING;
    public const int MAX_TEXT_LENGTH = 8192;

    public function __construct(
        private CapabilityService $capabilityService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private EmbeddingProviderClient $embeddingProviderClient,
        private ExpressionService $expressionService,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Server503ServiceUnavailableExceptionFactory $server503ServiceUnavailableExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onSearchStepEvent(SearchStepEvent $event): void
    {
        if (self::TYPE !== $event->getType()) {
            return;
        }
        $event->addDebugData('step-handler', sprintf('%s (%s)', self::TYPE->value, self::class));
        $start = microtime(true);
        $event->addDebugData('start', $start);

        if (!$this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_EMBEDDING_CREATE)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("The search step %s requires the capability '%s'.", self::TYPE->value, EmberNexusConfiguration::CAPABILITY_EMBEDDING_CREATE));
        }

        $parameters = $event->getParameters();
        $providerName = $parameters['provider'] ?? null;
        $providers = array_keys($this->emberNexusConfiguration->getEmbeddingProviders());
        if (!is_string($providerName) || !in_array($providerName, $providers, true)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('parameters.provider', [] === $providers ? 'the name of an embedding provider, but this instance has none configured' : sprintf('the name of a configured embedding provider, one of %s', implode(', ', $providers)), $providerName);
        }
        $provider = $this->emberNexusConfiguration->getEmbeddingProvider($providerName);
        if (null === $provider) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('parameters.provider', 'the name of a configured embedding provider', $providerName);
        }

        $text = $this->getText($event);

        try {
            $vector = $this->embeddingProviderClient->embed($provider, [$text])[0];
        } catch (EmbeddingProviderException $exception) {
            $this->logger->error('An embedding provider failed during a search.', ['provider' => $providerName, 'exception' => $exception->getMessage()]);
            throw $this->server503ServiceUnavailableExceptionFactory->createFromTemplate(sprintf('embedding provider %s', $providerName));
        }

        $event->setResults([
            'vector' => $vector,
            'provider' => $providerName,
            'dimensions' => count($vector),
        ]);
        $end = microtime(true);
        $event->addDebugData('end', $end);
        $event->addDebugData('duration', $end - $start);
    }

    private function getText(SearchStepEvent $event): string
    {
        $query = $event->getQuery();
        if (is_string($query) && str_starts_with($query, '{{') && str_ends_with($query, '}}')) {
            /** @psalm-suppress MixedAssignment */
            $query = $this->expressionService->runExpression(substr($query, 2, -2), $event->getParameters());
        }
        if (!is_string($query) || '' === trim($query) || mb_strlen($query) > self::MAX_TEXT_LENGTH) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('query', sprintf('non-empty string of at most %d characters, the text, or an expression in {{ }} which returns it', self::MAX_TEXT_LENGTH), $query);
        }

        return $query;
    }
}
