<?php

declare(strict_types=1);

namespace App\Controller\Upload;

use App\Attribute\EndpointCorsHeaders;
use App\Factory\Type\Response\NoContentResponseFactory;
use App\Helper\Regex;
use App\Service\UploadAccessService;
use App\Type\Response\NoContentResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class HeadUploadController extends AbstractController
{
    public function __construct(
        private UploadAccessService $uploadAccessService,
        private NoContentResponseFactory $noContentResponseFactory,
    ) {
    }

    #[EndpointCorsHeaders(exposedHeaders: ['Upload-Complete', 'Upload-Finalization-Error', 'Upload-Finalization-State', 'Upload-Length', 'Upload-Limit', 'Upload-Offset'])]
    #[Route(
        '/upload/{id}',
        name: 'head-upload',
        requirements: [
            'id' => Regex::UUID_CONTROLLER,
        ],
        methods: ['HEAD']
    )]
    public function headUpload(string $id): NoContentResponse
    {
        return $this->noContentResponseFactory->createNoContentResponseWithResumableUploadHeadersFromUpload(
            $this->uploadAccessService->loadAuthorizedUpload($id)
        );
    }
}
