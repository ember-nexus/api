<?php

declare(strict_types=1);

namespace App\Type;

/**
 * State of the asynchronous finalization of a completed upload, i.e. the merge of its chunks into the file of the
 * upload target. An upload whose last chunk was not received yet has no finalization state.
 */
enum UploadFinalizationState: string
{
    /**
     * All chunks were received; the file is being created in the background.
     */
    case FINALIZING = 'finalizing';

    /**
     * The file of the upload target was created. The record only remains to answer status requests.
     */
    case COMPLETED = 'completed';

    /**
     * The file could not be created, the upload can not be resumed and has to be restarted.
     */
    case FAILED = 'failed';

    public function isTerminal(): bool
    {
        return self::FINALIZING !== $this;
    }
}
