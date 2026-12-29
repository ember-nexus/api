<?php

declare(strict_types=1);

namespace App\EventSystem\Request\EventListener;

use App\Exception\InvalidUuidException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Service\ExternalId\ExternalIdService;
use App\Type\ExternalId;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Replaces an external id in the URL with the id of its element, so that everything after it works with the id. Runs
 * after routing and authentication.
 */
class ExternalIdRequestEventListener
{
    public function __construct(
        private ExternalIdService $externalIdService,
        private LoggerInterface $logger,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    #[AsEventListener(priority: -8)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $id = $request->attributes->get('id');
        if (!$event->isMainRequest() || !is_string($id) || $request->isMethod(Request::METHOD_OPTIONS)) {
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
