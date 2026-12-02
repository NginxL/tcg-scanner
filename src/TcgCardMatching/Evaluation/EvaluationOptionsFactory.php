<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Rerank\ChainRerankerFactory;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\SecondOpinion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Turns the --reranker and --embedding-cache options of app:recognition:evaluate into EvaluationOptions. The
 * evaluation asks the second opinions of its own option, not those of MATCH_RERANKER (it measures what you ask for);
 * MATCH_RERANK_AUTO_SAVE and MATCH_OCR_TIMEOUT stay those of the web.
 */
final readonly class EvaluationOptionsFactory
{
    public const string DEFAULT_CACHE_FOLDER = 'var/evaluation-cache';

    public function __construct(
        private ChainRerankerFactory $chains,
        private RerankSettings $settings,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @param string $rerankers "none", "ocr", "llm" or a comma list, as MATCH_RERANKER
     * @param string|null $cacheFolder null for the default folder inside the project
     *
     * @throws \InvalidArgumentException when a second opinion is not valid or not available (InvalidMatchSettingsException)
     *                                   or the cache folder cannot be used
     */
    public function create(string $rerankers, ?string $cacheFolder, ?\Closure $onOutcome = null): EvaluationOptions
    {
        $names = RerankSettings::parse($rerankers, '--reranker');
        $opinion = $names === [] ? null : new SecondOpinion(
            $this->chains->forNames($names, '--reranker'),
            new RerankSettings(implode(',', $names), $this->settings->autoSave, $this->settings->ocrTimeout),
        );

        return new EvaluationOptions($this->cache($cacheFolder), $opinion, $onOutcome);
    }

    private function cache(?string $folder): CandidateCache
    {
        $folder ??= $this->projectDir . '/' . self::DEFAULT_CACHE_FOLDER;
        try {
            $this->filesystem->mkdir($folder);
        } catch (IOExceptionInterface $e) {
            throw new \InvalidArgumentException(\sprintf('--embedding-cache: cannot use "%s": %s', $folder, $e->getMessage()), 0, $e);
        }

        return new CandidateCache($folder, $this->filesystem);
    }
}
