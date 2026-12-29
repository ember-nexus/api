<?php

declare(strict_types=1);

namespace App\Factory\Type\Response;

use App\Contract\UploadInterface;
use App\Type\Response\NoContentResponse;
use DateTimeZone;
use EmberNexusBundle\Service\EmberNexusConfiguration;

class NoContentResponseFactory
{
    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    public function createNoContentResponseWithResumableUploadHeadersFromUpload(UploadInterface $upload, ?string $location = null): NoContentResponse
    {
        $response = new NoContentResponse();
        $headers = $response->headers;

        $headers->set('Upload-Complete', sprintf('?%s', $upload->isUploadComplete() ? '1' : '0'));
        $headers->set('Upload-Offset', sprintf('%d', $upload->getUploadOffset()));

        if (null !== $location) {
            // PHP refuses header values with line breaks, so the value of a request cannot add headers
            /** @psalm-suppress TaintedHeader */
            $headers->set('Location', $location);
        }

        $finalizationState = $upload->getFinalizationState();
        if (null !== $finalizationState) {
            $headers->set('Upload-Finalization-State', $finalizationState->value);
        }
        $finalizationError = $upload->getFinalizationError();
        if (null !== $finalizationError) {
            // line breaks are removed, the header cannot add further headers
            /** @psalm-suppress TaintedHeader */
            $headers->set('Upload-Finalization-Error', trim(str_replace(["\r", "\n"], ' ', $finalizationError)));
        }
        $uploadLength = $upload->getUploadLength();
        if (null !== $uploadLength) {
            $headers->set('Upload-Length', sprintf('%d', $uploadLength));
        }

        $expires = $upload->getExpires();
        $headers->set(
            'Upload-Limit',
            sprintf(
                'max-age=%d, max-size=%d, min-append-size=%d, max-append-size=%d',
                // remaining lifetime, consistent with the `Expires` header below
                max(0, $expires->getTimestamp() - time()),
                $this->emberNexusConfiguration->getFileMaxFileSizeInBytes(),
                $this->emberNexusConfiguration->getFileUploadMinChunkSizeInBytes(),
                $this->emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes(),
            )
        );
        $headers->set('Expires', $expires->setTimezone(new DateTimeZone('UTC'))->format('D, d M Y H:i:s \\G\\M\\T'));
        $headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
