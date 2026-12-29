<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Exception\InvalidUuidException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Service\ExternalId\ExternalIdService;
use App\Type\ExternalId;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Replaces an external id in the URL with the id of its element, so that everything after it works with the id.
 */
class ExternalIdControllerEventListener
{
    public function __construct(
        private ExternalIdService $externalIdService,
        private LoggerInterface $logger,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    // after the replay of idempotent requests (340), as a repeated `DELETE` can't resolve its external id anymore, and
    // before element locks and preconditions (330, 320, 192), which need the id
    #[AsEventListener(priority: 335)]
    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $id = $request->attributes->get('id');
        if (!$event->isMainRequest()
            || !is_string($id)
            || $request->isMethod(Request::METHOD_OPTIONS)
            || $request->attributes->getBoolean(IdempotencyKeyControllerEventListener::REQUEST_ATTRIBUTE_REPLAYED)
        ) {
            return;
        }
        try {
            $externalId = ExternalId::fromString($id);
        } catch (InvalidUuidException) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        if (null === $externalId) {
            return;
        }
        // the same answer as for an element which can't be read
        $elementId = $this->externalIdService->resolve($externalId) ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        $request->attributes->set('id', $elementId->toString());
        $this->logger->info('Resolved an external id.', ['externalId' => $id, 'elementId' => $elementId->toString()]);
    }
}
