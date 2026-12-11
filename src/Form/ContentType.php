<?php

namespace App\Form;

use App\Entity\Content;
use App\Entity\User;
use App\Layout\InvalidLayoutException;
use App\Service\ArticleArranger;
use App\Service\TvImagePreparer;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

class ContentType extends AbstractType
{
    public const BACKGROUND_IMAGE = 'image';
    public const BACKGROUND_COLOR = 'color';

    public function __construct(
        #[Target('article_body')] private readonly HtmlSanitizerInterface $articleBodySanitizer,
        private readonly TvImagePreparer $tvImagePreparer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ArticleArranger $articleArranger,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->addImageField($builder, $options);

        if ($options['is_article']) {
            $this->addArticleFields($builder);
            $this->addLayoutField($builder);
            $this->addBackgroundFields($builder);
        }

        // Audience selection is only shown when the creator may publish to others.
        if (!empty($options['audience_choices'])) {
            $this->addAudienceFields($builder, $options);
        }
    }

    private function addImageField(FormBuilderInterface $builder, array $options): void
    {
        $acceptsDocuments = $this->tvImagePreparer->acceptsDocuments();

        $imageOptions = [
            'label' => $acceptsDocuments ? 'Foto oder Dokument auswählen' : 'Foto auswählen',
            'mapped' => false,
            'multiple' => $options['multiple'],
            'required' => $options['is_new'] && !$options['is_article'],
            'constraints' => $options['multiple']
                ? [new All(constraints: [$this->imageConstraint()])]
                : [$this->imageConstraint()],
            'attr' => [
                'accept' => 'image/*',
            ],
        ];

        if ($options['multiple']) {
            $imageOptions['attr']['class'] = 'image-multi-upload';
            $imageOptions['label'] = $acceptsDocuments ? 'Fotos oder Dokumente auswählen' : 'Fotos auswählen';
            $imageOptions['help'] = $acceptsDocuments
                ? 'Kamera, Mediathek oder Dateien – auch PDF und Word.'
                : 'Kamera, Mediathek oder Dateien.';
        }

        if ($acceptsDocuments) {
            $imageOptions['attr']['accept'] .= ',.pdf,.doc,.docx,.odt,.rtf';
            $imageOptions['attr']['data-upload-preview-url'] = $this->urlGenerator->generate('app_management_upload_preview');
        }

        $builder->add('imageFile', FileType::class, $imageOptions);
    }

    private function imageConstraint(): File
    {
        // Images larger than 3MB are downscaled server-side to the TV limit;
        // only originals above the 25MB hard cap are rejected outright.
        return new File(
            maxSize: '25M',
            maxSizeMessage: 'Die Datei ist zu groß ({{ size }} {{ suffix }}). Erlaubt sind maximal {{ limit }} {{ suffix }}.',
            mimeTypes: $this->tvImagePreparer->acceptedMimeTypes(),
            mimeTypesMessage: $this->tvImagePreparer->unacceptedTypeMessage(),
            // Messages for PHP-level upload errors (e.g. a single file exceeding upload_max_filesize).
            uploadIniSizeErrorMessage: 'Die Datei ist zu groß. Erlaubt sind maximal {{ limit }} {{ suffix }}.',
            uploadFormSizeErrorMessage: 'Die Datei ist zu groß und konnte nicht hochgeladen werden.',
            uploadPartialErrorMessage: 'Die Datei wurde nur teilweise hochgeladen. Bitte versuchen Sie es erneut.',
            uploadNoTmpDirErrorMessage: 'Hochladen nicht möglich: Auf dem Server fehlt ein temporäres Verzeichnis.',
            uploadCantWriteErrorMessage: 'Die Datei konnte auf dem Server nicht gespeichert werden.',
            uploadErrorMessage: 'Beim Hochladen ist ein unerwarteter Fehler aufgetreten. Bitte versuchen Sie es erneut.',
        );
    }

    private function addArticleFields(FormBuilderInterface $builder): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Titel',
                'constraints' => [new NotBlank(message: 'Bitte geben Sie einen Titel an.')],
            ])
            ->add('titleCentered', ChoiceType::class, [
                'label' => 'Ausrichtung des Titels',
                'expanded' => true,
                'choices' => [
                    'Linksbündig' => false,
                    'Zentriert' => true,
                ],
                // A form rendered before this field existed is sent without it.
                'empty_data' => '0',
                'attr' => ['class' => 'choice-list-pair'],
            ])
            ->add('content', TextareaType::class, [
                'label' => 'Inhalt',
                'attr' => ['class' => 'wysiwyg'],
                'required' => false,
            ]);

        $builder->get('content')->addModelTransformer(new CallbackTransformer(
            $this->sanitizeArticleBody(...),
            $this->sanitizeArticleBody(...),
        ));
    }

    /**
     * The layout as the article form's script sends it: SlideLayout::toArray()
     * as JSON. Sent empty, the article keeps the arrangement it has. The
     * article needs its creator by now: the layout may only name images of theirs.
     */
    private function addLayoutField(FormBuilderInterface $builder): void
    {
        $builder->add('layout', HiddenType::class, ['mapped' => false, 'required' => false]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $layout = $event->getForm()->get('layout');
            if ('' === (string) $layout->getData()) {
                return;
            }

            try {
                $submitted = json_decode($layout->getData(), true, 8, JSON_THROW_ON_ERROR);
                $this->articleArranger->arrange($event->getData(), is_array($submitted) ? $submitted : []);
            } catch (\JsonException | InvalidLayoutException $e) {
                $this->logger->warning('An article form sent a layout that cannot be used.', ['exception' => $e]);
                $layout->addError(new FormError('Die Aufteilung konnte nicht übernommen werden. Bitte laden Sie die Seite neu und versuchen Sie es erneut.'));
            }
        });

        // An article that arranges its slide may leave the text out or empty. Registered
        // after the listener above: the article has its submitted layout by now.
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $text = $event->getForm()->get('content');
            $arrangesItsSlide = null !== $event->getData()->getLayout();

            if (!$arrangesItsSlide && '' === (string) $text->getData()) {
                $text->addError(new FormError('Bitte geben Sie einen Inhalt an.'));
            }
        });
    }

    /**
     * An article has either an image or a background colour. Which one, and
     * that the chosen one is there, is decided here. An article with a layout
     * places its images itself and always stands on its colour.
     */
    private function addBackgroundFields(FormBuilderInterface $builder): void
    {
        /** @var Content $article */
        $article = $builder->getData();

        $builder->add('background', ChoiceType::class, [
            'label' => 'Hintergrund',
            'mapped' => false,
            'expanded' => true,
            'choices' => [
                'Bild' => self::BACKGROUND_IMAGE,
                'Farbe' => self::BACKGROUND_COLOR,
            ],
            'data' => null === $article->getBackgroundColor() ? self::BACKGROUND_IMAGE : self::BACKGROUND_COLOR,
            'attr' => ['class' => 'choice-list-pair', 'data-background-choice' => ''],
        ]);

        $builder->add('backgroundColor', ColorType::class, [
            'label' => 'Hintergrundfarbe',
            'mapped' => false,
            'required' => false,
            'data' => $article->getBackgroundColor() ?? Content::DEFAULT_BACKGROUND_COLOR,
        ]);

        $nothingChosenMessage = $this->tvImagePreparer->acceptsDocuments()
            ? 'Bitte wählen Sie ein Foto oder Dokument aus oder stellen Sie den Hintergrund auf „Farbe“.'
            : 'Bitte wählen Sie ein Foto aus oder stellen Sie den Hintergrund auf „Farbe“.';

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($nothingChosenMessage): void {
            $form = $event->getForm();

            if (self::standsOnAColor($form)) {
                if (1 !== preg_match('/^#[0-9a-f]{6}$/i', (string) $form->get('backgroundColor')->getData())) {
                    $form->get('backgroundColor')->addError(new FormError('Bitte wählen Sie eine gültige Farbe aus.'));
                }

                return;
            }

            if (null === $form->get('imageFile')->getData() && null === $event->getData()->getImageUrl()) {
                $form->get('imageFile')->addError(new FormError($nothingChosenMessage));
            }
        });
    }

    /**
     * The colour chosen as an article's background, or null when it shows an image.
     */
    public static function chosenBackgroundColor(FormInterface $form): ?string
    {
        if (!self::standsOnAColor($form)) {
            return null;
        }

        return strtolower((string) $form->get('backgroundColor')->getData());
    }

    private static function standsOnAColor(FormInterface $form): bool
    {
        return self::BACKGROUND_COLOR === $form->get('background')->getData()
            || '' !== (string) $form->get('layout')->getData()
            || null !== $form->getData()->getLayout();
    }

    private function addAudienceFields(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('audienceAll', CheckboxType::class, [
            'mapped' => false,
            'required' => false,
            'label' => 'An alle zugewiesenen Kitas ausspielen',
            'data' => $options['audience_all_default'],
            'attr' => ['data-audience-all' => ''],
        ]);

        $builder->add('audience', EntityType::class, [
            'class' => User::class,
            'mapped' => false,
            'multiple' => true,
            'expanded' => true,
            'required' => false,
            'label' => 'Sichtbar für ausgewählte Kitas',
            'help' => 'Suchen und wählen Sie die Kitas, die diesen Inhalt im Slider sehen sollen.',
            'choice_label' => 'username',
            'choices' => $options['audience_choices'],
            'data' => $options['audience_selected'],
            'attr' => ['data-audience-list' => ''],
        ]);
    }

    private function sanitizeArticleBody(?string $html): ?string
    {
        return null === $html ? null : $this->articleBodySanitizer->sanitize($html);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Content::class,
            'is_article' => false,
            'is_new' => true,
            'multiple' => false,
            'audience_choices' => [],
            'audience_selected' => [],
            'audience_all_default' => false,
        ]);
    }
}
