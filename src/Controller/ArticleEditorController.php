<?php

namespace App\Controller;

use App\Entity\Content;
use App\Entity\SliderItem;
use App\Entity\User;
use App\Enum\ContentType as eContentType;
use App\Form\ContentType as ContentFormType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the article form asks the server while an article is being written.
 */
#[Route('/management/user/article')]
final class ArticleEditorController extends AbstractController
{
    /**
     * The empty TV page the article form shows in its preview frame.
     */
    #[Route('/preview', name: 'app_management_article_preview', methods: ['GET'])]
    public function previewScreen(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('slider/preview.html.twig', [
            'watermark' => $user->isAdmin() ? 'Name der Kita' : $user->getUsername(),
        ]);
    }

    /**
     * The slide an article form would produce as it is filled in right now.
     * Nothing is validated or stored; an image is put in by the form's script.
     */
    #[Route('/preview', name: 'app_management_article_preview_slide', methods: ['POST'])]
    public function previewSlide(Request $request): Response
    {
        $article = (new Content())->setType(eContentType::ARTICLE);
        $form = $this->createForm(ContentFormType::class, $article, ['is_article' => true]);
        $form->submit($request->request->all($form->getName()), false);
        $article->setBackgroundColor(ContentFormType::chosenBackgroundColor($form));

        return $this->render('slider/_slides.html.twig', [
            'items' => [(new SliderItem())->setContent($article)],
            'lazy_images' => false,
        ]);
    }

    /**
     * Text pasted into the editor, reduced to what an article may contain.
     */
    #[Route('/clean-text', name: 'app_management_article_clean_text', methods: ['POST'])]
    public function cleanText(Request $request, #[Target('article_body')] HtmlSanitizerInterface $articleBodySanitizer): Response
    {
        return new Response($articleBodySanitizer->sanitize($request->request->getString('html')));
    }

    /**
     * Answered only while the user is logged in. The article form asks before
     * it is sent: sent after the session has ended, the article would be lost.
     */
    #[Route('/session', name: 'app_management_article_session', methods: ['GET'])]
    public function session(): Response
    {
        return new Response();
    }
}
