<?php

namespace App\Command;

use App\Repository\ContentRepository;
use App\Service\ArticleRenditions;
use App\Service\ImageDownscaleException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Articles saved before their images got renditions show the stored files on
 * the TV until they have them. Saving an article makes them as well.
 */
#[AsCommand(
    name: 'app:make-article-renditions',
    description: 'Gives every image of an article with a layout the rendition its box shows on the TV.',
)]
class MakeArticleRenditionsCommand extends Command
{
    public function __construct(
        private readonly ContentRepository $contentRepository,
        private readonly ArticleRenditions $articleRenditions,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $failures = 0;

        foreach ($this->contentRepository->findArticlesWithLayout() as $article) {
            try {
                $this->articleRenditions->makeFor($article);
                $this->entityManager->flush();
            } catch (ImageDownscaleException $e) {
                $failures++;
                $io->warning(sprintf('Article %d "%s" keeps showing its stored files: %s', $article->getId(), $article->getTitle(), $e->getMessage()));
            }
        }

        if ($failures > 0) {
            return Command::FAILURE;
        }

        $io->success('Every image of an article with a layout has its rendition.');

        return Command::SUCCESS;
    }
}
