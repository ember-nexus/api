<?php

declare(strict_types=1);

namespace App\Wrapper;

use AsyncAws\S3\Result\AbortMultipartUploadOutput;
use AsyncAws\S3\Result\CopyObjectOutput;
use AsyncAws\S3\Result\ObjectExistsWaiter;

/**
 * Wrapped function can not be mocked, as relevant internal methods are final. See existing issue on GitHub:
 * https://github.com/async-aws/aws/issues/1306
 *
 * @codeCoverageIgnore
 */
class S3ClientWrapper
{
    public function isSuccessFromObjectExistsWaiter(ObjectExistsWaiter $objectExistsWaiter): bool
    {
        return $objectExistsWaiter->isSuccess();
    }

    /**
     * One of the `STATE_*` constants of the waiter: success, pending (not found) or failure.
     */
    public function getStateFromObjectExistsWaiter(ObjectExistsWaiter $objectExistsWaiter): string
    {
        return $objectExistsWaiter->getState();
    }

    public function resolveCopyObjectOutput(CopyObjectOutput $copyObjectOutput): bool
    {
        return $copyObjectOutput->resolve();
    }

    public function resolveAbortMultipartUploadOutput(AbortMultipartUploadOutput $abortMultipartUploadOutput): bool
    {
        return $abortMultipartUploadOutput->resolve();
    }
}
