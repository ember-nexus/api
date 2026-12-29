<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client422UnprocessableContentExceptionFactory;
use App\Security\AuthProvider;
use App\Service\IdempotencyKeyService;
use App\Type\IdempotencyRecord;
use App\Type\Response\IdempotentReplayResponse;
use App\Type\Uuid;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Requests with an `Idempotency-Key` are executed once: a repetition gets the stored response of the first one. After
 * a client error (4xx) the key is free again. Server errors (5xx) are stored like successful responses: the write may
 * have happened partly, as the databases share no transaction, so it must not run a second time.
 *
 * The request is replayed before element locks and preconditions are checked, as the first execution changed what they
 * check: a repeated `PATCH` with `If-Match` would fail with 412, a repeated `DELETE` with 404.
 */
class IdempotencyKeyControllerEventListener
{
    /**
     * Response headers which belong to the result of a request, all others are added to every response anyway.
     *
     * @var list<string>
     */
    private const array STORED_HEADERS = [
        // otherwise Symfony derives another one from `Expires`
        'Cache-Control',
        'Content-Type',
        'ETag',
        'Expires',
        'Location',
        'Preference-Applied',
        'Upload-Complete',
        'Upload-Length',
        'Upload-Limit',
        'Upload-Offset',
    ];

    public const string REQUEST_ATTRIBUTE_REPLAYED = '_idempotencyKeyReplayed';
    private const string REQUEST_ATTRIBUTE_RESERVATION = '_idempotencyKeyReservation';

    public function __construct(
        private IdempotencyKeyService $idempotencyKeyService,
        private AuthProvider $authProvider,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client422UnprocessableContentExceptionFactory $client422UnprocessableContentExceptionFactory,
    ) {
    }

    // after the general permission checks (384, 380), before element locks (330, 320) and preconditions (192)
    #[AsEventListener(priority: 340)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $attributes = $event->getAttributes(EndpointSupportsIdempotencyKey::class);
        if (0 === count($attributes)) {
            return;
        }
        /** @var EndpointSupportsIdempotencyKey $attribute */
        $attribute = $attributes[0];
        $request = $event->getRequest();
        $key = $this->idempotencyKeyService->getKeyFromRequest($request);
        if (null === $key) {
            return;
        }
        $userId = $this->authProvider->getUserId();
        $fingerprint = $this->idempotencyKeyService->getFingerprint($request, $attribute->isBodyFingerprinted());

        $record = $this->idempotencyKeyService->reserve($userId, $key, $fingerprint);
        if (is_string($record)) {
            $request->attributes->set(self::REQUEST_ATTRIBUTE_RESERVATION, [$userId, $key, $fingerprint, $record]);

            return;
        }
        if (!hash_equals($record->getFingerprint(), $fingerprint)) {
            throw $this->client422UnprocessableContentExceptionFactory->createFromDetail("The value of header 'Idempotency-Key' was already used for a different request.");
        }
        $status = $record->getStatus();
        if (null === $status) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("A request with the same 'Idempotency-Key' is still being processed, please retry once it has finished.");
        }

        $response = new IdempotentReplayResponse($record->getBody(), $status, $record->getHeaders());
        $request->attributes->set(self::REQUEST_ATTRIBUTE_REPLAYED, true);
        // the closure has no attributes, so all checks which run after this one are skipped
        $event->setController(static fn (): IdempotentReplayResponse => $response);
    }

    // late, so that the response is complete
    #[AsEventListener(priority: -64)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        /** @var array{Uuid, string, string, string}|null $reservation */
        $reservation = $request->attributes->get(self::REQUEST_ATTRIBUTE_RESERVATION);
        if (null === $reservation) {
            return;
        }
        $request->attributes->remove(self::REQUEST_ATTRIBUTE_RESERVATION);
        [$userId, $key, $fingerprint, $token] = $reservation;

        $response = $event->getResponse();
        if ($response->isClientError()) {
            $this->idempotencyKeyService->release($userId, $key, $token);

            return;
        }
        $headers = [];
        foreach (self::STORED_HEADERS as $name) {
            // all lines: e.g. every applied preference has its own
            $values = array_values(array_filter($response->headers->all($name), is_string(...)));
            if ([] !== $values) {
                $headers[$name] = $values;
            }
        }
        $this->idempotencyKeyService->complete($userId, $key, $token, new IdempotencyRecord(
            $fingerprint,
            $response->getStatusCode(),
            $headers,
            (string) $response->getContent()
        ));
    }
}
