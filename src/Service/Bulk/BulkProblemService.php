<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Exception\ProblemJsonException;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Service\RequestIdService;
use App\Type\Bulk\BulkLine;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

/**
 * Turns the failure of a line into the problem object of its result, with the same members as the body of a problem
 * response.
 */
class BulkProblemService
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private RequestIdService $requestIdService,
        private LoggerInterface $logger,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    /**
     * Anything but a problem exception is an internal error: it is logged, its details are not part of the answer.
     *
     * @SuppressWarnings("PHPMD.EmptyCatchBlock")
     */
    public function failLine(BulkLine $line, Throwable $throwable, ?string $detail = null): void
    {
        $exception = $throwable;
        if (!($exception instanceof ProblemJsonException)) {
            $this->logger->error(sprintf('Line %d of a bulk request failed: %s', $line->number, $throwable->getMessage()), ['exception' => $throwable]);
            $exception = $this->server500InternalServerErrorExceptionFactory->createFromTemplate($detail ?? 'Other internal exception.');
        }
        $instance = null;
        try {
            $instance = $this->urlGenerator->generate(sprintf('problem-%s', $exception->getInstance() ?? 'unknown'));
        } catch (Exception) {
        }
        $problem = [
            'type' => $exception->getType(),
            'title' => $exception->getTitle(),
            'status' => $exception->getStatus(),
            'instance' => $instance ?? sprintf('urn:uuid:%s', $this->requestIdService->getRequestId()->toString()),
            'detail' => $exception->getDetail(),
            ...array_diff_key($exception->getAdditionalProperties(), array_flip(['type', 'title', 'status', 'instance', 'detail', 'exception'])),
        ];
        if ('' === $problem['detail']) {
            unset($problem['detail']);
        }
        $line->fail($exception->getStatus(), $problem);
    }
}
