<?php

namespace App\Controller;

use App\Entity\Content;
use App\Entity\User;
use App\Form\ContentType as ContentFormType;
use App\Layout\LayoutPresets;
use App\Enum\ContentType as eContentType;
use App\Repository\ContentRepository;
use App\Repository\SliderItemRepository;
use App\Security\Dashboard;
use App\Service\ArticleImageStore;
use App\Service\ArticleRenditions;
use App\Service\AudienceSynchronizer;
use App\Service\ContentPublisher;
use App\Service\DocumentConversionException;
use App\Service\ImageDownscaleException;
use App\Service\ImageDownscaler;
use App\Service\ImageUploader;
use App\Service\TvImagePreparer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/management')]
final class ContentController extends ManagementController
{
    private const IMAGE_NOT_STORED = 'Beim Speichern des Bildes gab es einen unerwarteten Fehler.';

    public function __construct(
        Dashboard $dashboard,
        EntityManagerInterface $entityManager,
        private readonly TvImagePreparer $tvImagePreparer,
        private readonly ContentPublisher $contentPublisher,
        private readonly ArticleImageStore $articleImageStore,
        private readonly ArticleRenditions $articleRenditions,
        private readonly AudienceSynchronizer $audienceSynchronizer,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($dashboard, $entityManager);
    }

    #[Route('/user/create-image', name: 'app_management_create_image')]
    public function createImage(Request $request): Response
    {
        if ($this->isTruncatedUpload($request)) {
            $this->addFlash('danger', 'Der Upload war zu groß. Erlaubt sind max. 25 MB pro Datei – bitte laden Sie weniger Dateien gleichzeitig hoch.');

            return $this->redirectToRoute('app_management_create_image');
        }

        /** @var User $creator */
        $creator = $this->getUser();
        $allowed = $this->audienceSynchronizer->allowedTargetUsers($creator);

        $content = new Content();
        $form = $this->createForm(ContentFormType::class, $content, [
            'is_article' => false,
            'multiple' => true,
            'audience_choices' => $allowed,
            'audience_all_default' => true,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile[] $imageFiles */
            $imageFiles = $form->get('imageFile')->getData();
            ['ids' => $audienceIds, 'all' => $audienceAll] = $this->extractAudience($form);

            $storedCount = 0;
            $failed = [];
            foreach ($imageFiles as $imageFile) {
                // No-JS fallback path: downscale oversized images here as well.
                try {
                    $this->tvImagePreparer->prepareForTv($imageFile->getPathname());
                } catch (DocumentConversionException | ImageDownscaleException $e) {
                    $failed[] = $imageFile->getClientOriginalName() . ': ' . $e->getMessage();
                    continue;
                }

                // Each photo is stored completely before the next one starts,
                // so a failure leaves nothing half-stored behind it.
                try {
                    $image = (new Content())->setType(eContentType::IMAGE)->setCreator($creator);
                    $this->contentPublisher->publish($image, $imageFile, $audienceIds, $audienceAll);
                } catch (\Exception $e) {
                    $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);
                    $failed[] = self::IMAGE_NOT_STORED;
                    break;
                }

                $storedCount++;
                $this->rememberUploadedImage();
            }

            foreach ($failed as $failure) {
                $this->addFlash('danger', $failure);
            }

            if ($storedCount > 0) {
                return $this->redirectToRoute('app_management_user', ['_fragment' => 'mein-slider']);
            }

            return $this->redirectToRoute('app_management_create_image');
        }

        return $this->render('management/create_content.html.twig', [
            'form' => $form->createView(),
            'page_title' => $this->tvImagePreparer->acceptsDocuments() ? 'Fotos und Dokumente hinzufügen' : 'Neue Fotos hinzufügen',
            'submit_label' => 'Hochladen',
        ], new Response(null, $this->statusFor($form)));
    }

    /**
     * AJAX endpoint of the bulk upload: receives exactly ONE image per request.
     * Processing images one at a time (instead of the whole batch in a single
     * POST) is what keeps memory usage flat and prevents server OOM. Oversized
     * images are downscaled to the TV limit instead of being rejected.
     */
    #[Route('/user/upload-image', name: 'app_management_upload_image', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function uploadImage(Request $request): JsonResponse
    {
        $file = $request->files->get('image');
        $refusal = $this->reasonToRefuseUpload($request, 'upload-image', $file);
        if (null !== $refusal) {
            return $this->uploadError($refusal);
        }

        try {
            $downscaled = $this->tvImagePreparer->prepareForTv($file->getPathname());
        } catch (DocumentConversionException | ImageDownscaleException $e) {
            return $this->uploadError($e->getMessage());
        }

        /** @var User $creator */
        $creator = $this->getUser();

        $audienceAll = $request->request->getBoolean('audienceAll');
        $audienceIds = array_map('intval', $request->request->all('audience'));

        try {
            $image = (new Content())->setType(eContentType::IMAGE)->setCreator($creator);
            $this->contentPublisher->publish($image, $file, $audienceIds, $audienceAll);
        } catch (\Exception $e) {
            $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);

            return $this->uploadError(self::IMAGE_NOT_STORED, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->rememberUploadedImage();

        return $this->json(['ok' => true, 'downscaled' => $downscaled]);
    }

    /**
     * Takes one image for an article that arranges its slide itself, the
     * moment it is chosen: several originals do not fit the one request that
     * saves the article. The article's layout then names the image by its id.
     */
    #[Route('/user/article-image', name: 'app_management_upload_article_image', methods: ['POST'])]
    public function uploadArticleImage(Request $request): JsonResponse
    {
        $file = $request->files->get('image');
        $refusal = $this->reasonToRefuseUpload($request, 'upload-article-image', $file);
        if (null !== $refusal) {
            return $this->uploadError($refusal);
        }

        $owner = $this->ownerOfArticleImages($request);
        // A document takes long to convert. The session stays locked while it
        // is open, and every other request of this login would wait for it.
        $request->getSession()->save();

        try {
            $image = $this->articleImageStore->store($file, $owner);
        } catch (DocumentConversionException | ImageDownscaleException $e) {
            return $this->uploadError($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);

            return $this->uploadError(self::IMAGE_NOT_STORED, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['ok' => true, 'id' => $image->getId()]);
    }

    /**
     * Makes the image an article shows beside its text available to a layout
     * of that article.
     */
    #[Route('/user/article-image/of-article/{id}', name: 'app_management_adopt_article_image', methods: ['POST'])]
    public function adoptArticleImage(Request $request, Content $content): JsonResponse
    {
        $this->denyAccessUnlessGranted('EDIT', $content);

        if (!$this->isCsrfTokenValid('upload-article-image', $request->request->getString('_token'))) {
            return $this->uploadError('Ungültiger CSRF-Token. Bitte laden Sie die Seite neu.');
        }

        if (null === $content->getImageUrl()) {
            return $this->uploadError('Dieser Artikel hat kein Bild.');
        }

        try {
            $image = $this->articleImageStore->storeCopyOf($content->getImageUrl(), $content->getCreator());
        } catch (\Exception $e) {
            $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);

            return $this->uploadError(self::IMAGE_NOT_STORED, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['ok' => true, 'id' => $image->getId()]);
    }

    /**
     * What the form of an article with a layout starts from. The form's own
     * field gets the part of it that could be saved as it is, so a form sent
     * without its script still carries a layout.
     *
     * @return array{layout: array<string, mixed>, presets: array<string, mixed>, article_id: int|null, adopt_url: string|null}
     */
    private function slideEditorFor(Content $article, FormInterface $form): array
    {
        $layout = LayoutPresets::startingLayoutOf($article);
        $form->get('layout')->setData(json_encode(LayoutPresets::withoutEmptyPlaces($layout)));

        $hasAnImageToTakeOver = null === $article->getLayout() && null !== $article->getImageUrl();

        return [
            'layout' => $layout,
            'presets' => LayoutPresets::all(),
            'article_id' => $article->getId(),
            'adopt_url' => $hasAnImageToTakeOver
                ? $this->generateUrl('app_management_adopt_article_image', ['id' => $article->getId()])
                : null,
        ];
    }

    /**
     * Images belong to the creator of their article, also when the admin
     * edits the article of a Kita.
     */
    private function ownerOfArticleImages(Request $request): User
    {
        $articleId = $request->request->getInt('article');
        if (0 === $articleId) {
            /** @var User $user */
            $user = $this->getUser();

            return $user;
        }

        $article = $this->entityManager->find(Content::class, $articleId) ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted('EDIT', $article);

        return $article->getCreator();
    }

    /**
     * @return string|null what to tell the user when the file cannot be taken, or null when it can
     */
    private function reasonToRefuseUpload(Request $request, string $csrfTokenId, mixed $file): ?string
    {
        // Body exceeded post_max_size: PHP dropped the whole request payload.
        if ($this->isTruncatedUpload($request)) {
            return 'Die Datei ist zu groß. Erlaubt sind maximal 25 MB pro Datei.';
        }

        if (!$this->isCsrfTokenValid($csrfTokenId, $request->request->getString('_token'))) {
            return 'Ungültiger CSRF-Token. Bitte laden Sie die Seite neu.';
        }

        if (!$file instanceof UploadedFile) {
            return 'Die Datei konnte nicht hochgeladen werden. Bitte versuchen Sie es erneut.';
        }

        if (!$file->isValid()) {
            // PHP rejected the file before our app code ran (e.g. upload_max_filesize).
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                return 'Die Datei ist zu groß. Erlaubt sind maximal 25 MB pro Datei.';
            }

            return 'Die Datei konnte nicht hochgeladen werden. Bitte versuchen Sie es erneut.';
        }

        if ($file->getSize() > ImageDownscaler::MAX_ORIGINAL_BYTES) {
            return sprintf(
                'Die Datei ist zu groß (%.1f MB). Erlaubt sind maximal 25 MB pro Datei.',
                $file->getSize() / 1_000_000
            );
        }

        if (!in_array($file->getMimeType(), $this->tvImagePreparer->acceptedMimeTypes(), true)) {
            return $this->tvImagePreparer->unacceptedTypeMessage();
        }

        return null;
    }

    /**
     * One flash entry per stored picture: the next page counts them and shows a
     * single message, also when the pictures arrived in separate requests.
     */
    private function rememberUploadedImage(): void
    {
        $this->addFlash('uploaded-image', true);
    }

    private function uploadError(string $message, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): JsonResponse
    {
        return $this->json(['ok' => false, 'error' => $message], $status);
    }

    /**
     * Downscale an oversized upload in place before it gets stored. On failure
     * the user-facing message is attached to the form's imageFile field.
     * Returns true when the file is ready to be stored.
     */
    private function downscaleOrAddError(UploadedFile $imageFile, FormInterface $form): bool
    {
        try {
            $this->tvImagePreparer->prepareForTv($imageFile->getPathname());

            return true;
        } catch (DocumentConversionException | ImageDownscaleException $e) {
            $form->get('imageFile')->addError(new FormError($e->getMessage()));

            return false;
        }
    }

    /**
     * An article that arranges its slide is saved only with the renditions its slide shows.
     */
    private function renditionsOrAddError(Content $article, FormInterface $form): bool
    {
        if (null === $article->getLayout()) {
            return true;
        }

        try {
            $this->articleRenditions->makeFor($article);

            return true;
        } catch (ImageDownscaleException $e) {
            $this->logger->warning('A rendition of an article image could not be made.', ['exception' => $e]);
            $form->get('layout')->addError(new FormError($e->getMessage()));

            return false;
        }
    }

    #[Route('/user/create-article', name: 'app_management_create_article')]
    public function createArticle(Request $request): Response
    {
        if ($this->isTruncatedUpload($request)) {
            $this->addFlash('danger', 'Der Upload war zu groß. Erlaubt sind max. 25 MB für die Datei.');

            return $this->redirectToRoute('app_management_create_article');
        }

        /** @var User $creator */
        $creator = $this->getUser();
        $allowed = $this->audienceSynchronizer->allowedTargetUsers($creator);

        $content = (new Content())->setType(eContentType::ARTICLE)->setCreator($creator);
        $form = $this->createForm(ContentFormType::class, $content, [
            'is_article' => true,
            'audience_choices' => $allowed,
            'audience_all_default' => true,
        ]);
        $slideEditor = $this->slideEditorFor($content, $form);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $backgroundColor = ContentFormType::chosenBackgroundColor($form);
            /** @var UploadedFile|null $imageFile */
            $imageFile = null === $backgroundColor ? $form->get('imageFile')->getData() : null;

            if ((null === $imageFile || $this->downscaleOrAddError($imageFile, $form)) && $this->renditionsOrAddError($content, $form)) {
                try {
                    $content->setBackgroundColor($backgroundColor);
                    ['ids' => $audienceIds, 'all' => $audienceAll] = $this->extractAudience($form);
                    $this->contentPublisher->publish($content, $imageFile, $audienceIds, $audienceAll);

                    $this->addFlash('success', 'Artikel erfolgreich erstellt!');

                    return $this->redirectToRoute('app_management_user', ['_fragment' => 'mein-slider']);
                } catch (\Exception $e) {
                    $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);
                    $this->addFlash('danger', self::IMAGE_NOT_STORED);
                }
            }
        }

        return $this->render('management/create_content.html.twig', [
            'form' => $form->createView(),
            'page_title' => 'Artikel schreiben',
            'submit_label' => 'Speichern',
            'slide_editor' => $slideEditor,
        ], new Response(null, $this->statusFor($form)));
    }

    #[Route('/user/edit-content/{id}', name: 'app_management_edit_content')]
    public function editContent(Request $request, Content $content, ImageUploader $imageUploader, SliderItemRepository $sliderItemRepository): Response
    {
        $this->denyAccessUnlessGranted('EDIT', $content);

        if ($this->isTruncatedUpload($request)) {
            $this->addFlash('danger', 'Der Upload war zu groß und konnte nicht verarbeitet werden. Bitte laden Sie eine kleinere Datei hoch (max. 25 MB).');

            return $this->redirectToRoute('app_management_edit_content', ['id' => $content->getId()]);
        }

        $creator = $content->getCreator();
        $allowed = $this->audienceSynchronizer->allowedTargetUsers($creator);
        $allowedIds = array_map(static fn (User $u) => $u->getId(), $allowed);

        // Pre-select consumers that currently receive this content (excluding the creator).
        $selected = [];
        foreach ($sliderItemRepository->findByContent($content) as $item) {
            $consumer = $item->getConsumer();
            if ($consumer->getId() !== $creator->getId() && in_array($consumer->getId(), $allowedIds, true)) {
                $selected[] = $consumer;
            }
        }

        $isArticle = $content->getType() === eContentType::ARTICLE;
        $form = $this->createForm(ContentFormType::class, $content, [
            'is_article' => $isArticle,
            'is_new' => false,
            'audience_choices' => $allowed,
            'audience_selected' => $selected,
            'audience_all_default' => $content->isAudienceAll(),
        ]);
        // An article beside its image or on its colour keeps its own form until its owner asks for a layout.
        $arrangesItsSlide = $isArticle && (null !== $content->getLayout() || $request->query->getBoolean('layout'));
        $slideEditor = $arrangesItsSlide ? $this->slideEditorFor($content, $form) : null;
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $backgroundColor = $isArticle ? ContentFormType::chosenBackgroundColor($form) : null;
            /** @var UploadedFile|null $imageFile */
            $imageFile = null === $backgroundColor ? $form->get('imageFile')->getData() : null;

            if ((null === $imageFile || $this->downscaleOrAddError($imageFile, $form)) && $this->renditionsOrAddError($content, $form)) {
                try {
                    $replacedImageUrl = null;
                    if ($imageFile || null !== $backgroundColor) {
                        $replacedImageUrl = $content->getImageUrl();
                        $content->setImageUrl($imageFile ? $imageUploader->upload($imageFile, $creator->getId()) : null);
                    }
                    $content->setBackgroundColor($backgroundColor);

                    $this->entityManager->flush();
                    $imageUploader->delete($replacedImageUrl);

                    if ($form->has('audience')) {
                        ['ids' => $audienceIds, 'all' => $audienceAll] = $this->extractAudience($form);
                        $this->audienceSynchronizer->syncContentAudience($content, $audienceIds, $audienceAll);
                        $this->entityManager->flush();
                    }

                    $this->addFlash('success', 'Inhalt erfolgreich aktualisiert!');

                    return $this->redirectToRoute('app_management_user', ['_fragment' => 'mein-slider']);
                } catch (\Exception $e) {
                    $this->logger->error('Storing an uploaded image failed.', ['exception' => $e]);
                    $this->addFlash('danger', self::IMAGE_NOT_STORED);
                }
            }
        }

        return $this->render('management/edit_content.html.twig', [
            'form' => $form->createView(),
            'page_title' => $isArticle ? 'Artikel bearbeiten' : 'Bild bearbeiten',
            'content' => $content,
            'slide_editor' => $slideEditor,
        ], new Response(null, $this->statusFor($form)));
    }

    #[Route('/user/delete-content/{id}', name: 'app_management_delete_content', methods: ['POST'])]
    public function deleteContent(Request $request, Content $content): Response
    {
        $this->denyAccessUnlessGranted('DELETE', $content);

        if ($this->isCsrfTokenValid('delete' . $content->getId(), $request->request->get('_token'))) {
            $this->entityManager->remove($content);
            $this->entityManager->flush();
            $this->addFlash('success', 'Inhalt erfolgreich gelöscht!');
        } else {
            $this->addFlash('danger', 'Ungültiger CSRF-Token.');
        }

        return $this->redirectToRoute($this->dashboard->routeOfCurrentUser());
    }

    #[Route('/content/bulk-delete', name: 'app_management_bulk_delete_content', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function bulkDeleteContent(Request $request, ContentRepository $contentRepository): Response
    {
        if (!$this->isCsrfTokenValid('bulk-delete', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Ungültiger CSRF-Token.');

            return $this->redirectToRoute($this->dashboard->routeOfCurrentUser());
        }

        $ids = $request->request->all('ids');
        $deleted = 0;

        foreach ($ids as $id) {
            $content = $contentRepository->find($id);
            if (null === $content || !$this->isGranted('DELETE', $content)) {
                continue;
            }

            $this->entityManager->remove($content);
            $deleted++;
        }

        if ($deleted > 0) {
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('%d Inhalt(e) erfolgreich gelöscht.', $deleted));
        } else {
            $this->addFlash('danger', 'Es wurden keine Inhalte gelöscht.');
        }

        return $this->redirectToRoute($this->dashboard->routeOfCurrentUser());
    }

    /**
     * @return array{ids: int[], all: bool}
     */
    private function extractAudience(FormInterface $form): array
    {
        if (!$form->has('audience')) {
            return ['ids' => [], 'all' => false];
        }

        $ids = [];
        foreach ($form->get('audience')->getData() as $user) {
            if ($user instanceof User) {
                $ids[] = $user->getId();
            }
        }

        return ['ids' => $ids, 'all' => (bool) $form->get('audienceAll')->getData()];
    }

    /**
     * Detects a POST whose body exceeded PHP's post_max_size: PHP discards $_POST/$_FILES,
     * so the form never submits and the user would otherwise get no feedback at all.
     */
    private function isTruncatedUpload(Request $request): bool
    {
        if (!$request->isMethod('POST')) {
            return false;
        }

        $contentLength = (int) $request->server->get('CONTENT_LENGTH', 0);

        return $contentLength > 0
            && 0 === $request->request->count()
            && 0 === $request->files->count();
    }
}
