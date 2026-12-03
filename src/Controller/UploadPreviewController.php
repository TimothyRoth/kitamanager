<?php

namespace App\Controller;

use App\Service\DocumentConversionException;
use App\Service\ImageDownscaleException;
use App\Service\ImageDownscaler;
use App\Service\TvImagePreparer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What a picture field asks the server before its file is uploaded for good.
 */
final class UploadPreviewController extends AbstractController
{
    /**
     * The picture the TV would show for the file: of a document its first page.
     * Nothing is stored.
     */
    #[Route('/management/user/upload-preview', name: 'app_management_upload_preview', methods: ['POST'])]
    public function tvPicture(Request $request, TvImagePreparer $tvImagePreparer): Response
    {
        $file = $request->files->get('file');
        // 422 says that no picture could be made of this file; the script then
        // shows the reason instead of uploading it. A failed transfer is no such answer.
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        if ($file->getSize() > ImageDownscaler::MAX_ORIGINAL_BYTES) {
            return $this->rejected('Die Datei ist zu groß. Erlaubt sind maximal 25 MB.');
        }

        if (!in_array($file->getMimeType(), $tvImagePreparer->acceptedMimeTypes(), true)) {
            return $this->rejected($tvImagePreparer->unacceptedTypeMessage());
        }

        // A conversion can take long. The session stays locked while it is
        // open, and every other request of this login would wait for it.
        $request->getSession()->save();

        try {
            $tvImagePreparer->prepareForTv($file->getPathname());
        } catch (DocumentConversionException | ImageDownscaleException $e) {
            return $this->rejected($e->getMessage());
        }

        return new Response($file->getContent(), Response::HTTP_OK, ['Content-Type' => $file->getMimeType()]);
    }

    private function rejected(string $message): Response
    {
        return new Response($message, Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
