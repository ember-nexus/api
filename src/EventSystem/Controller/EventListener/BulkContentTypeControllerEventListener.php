<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Controller\Element\PostBulkElementController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * `POST /` and `POST /<id>` have a bulk mode, selected by the media type `application/x-ndjson` of the body. Runs before
 * all other checks of the controller, so that they apply to the attributes of the bulk controller.
 */
class BulkContentTypeControllerEventListener
{
    public const string CONTENT_TYPE = 'application/x-ndjson';

    private const array ROUTES = ['post-index', 'post-element'];

    public function __construct(
        private PostBulkElementController $postBulkElementController,
    ) {
    }

    #[AsEventListener(priority: 500)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!in_array($request->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }
        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
        if (self::CONTENT_TYPE !== $mediaType) {
            return;
        }
        // read by the CORS listeners
        $request->attributes->set('_controller', PostBulkElementController::class.'::postBulk');
        $event->setController($this->postBulkElementController->postBulk(...));
    }
}
