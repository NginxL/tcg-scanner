<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\Ocr\Exception\OcrFailedException;
use App\TcgCardMatching\Rerank\RerankVerdict;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Second opinion that reads the card number printed on the card (Tesseract) and picks the candidate that carries it.
 * Exactly one candidate number found: that candidate. None or several: undecided. The views of the photo are read one
 * after the other until a number is found; MATCH_OCR_TIMEOUT is the time for all of them together. A bad photo, a
 * missing program or a timeout never throw: the verdict is undecided with the reason, and the reason is logged.
 */
final readonly class OcrCardNumberReranker implements CandidateRerankerInterface
{
    public const string SOURCE = 'ocr';

    public const float DEFAULT_TIMEOUT = 3.0;

    public function __construct(
        private PhotoViews $views,
        private TesseractReader $reader,
        private CardNumberFinder $finder,
        private LoggerInterface $logger,
        #[Autowire('%env(float:MATCH_OCR_TIMEOUT)%')]
        private float $timeout = self::DEFAULT_TIMEOUT,
    ) {
    }

    #[\Override]
    public function rerank(string $jpeg, array $candidates): RerankVerdict
    {
        $deadline = microtime(true) + $this->timeout;
        $looked = 0;
        try {
            foreach ($this->views->of($jpeg) as $view) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    throw OcrFailedException::timedOut($this->timeout);
                }
                ++$looked;
                $found = $this->finder->find($this->reader->read($view, $remaining), $candidates);
                if ($found !== []) {
                    return $this->verdict($found, $view->name);
                }
            }
        } catch (OcrFailedException $e) {
            $this->logger->warning('The card number could not be read', [
                'reason' => $e->getMessage(),
            ]);

            return RerankVerdict::undecided(self::SOURCE, $e->getMessage());
        }

        return RerankVerdict::undecided(self::SOURCE, $looked === 0 ? 'The photo is not an image' : 'No candidate number found in the text');
    }

    /**
     * @param non-empty-list<string> $found
     */
    private function verdict(array $found, string $viewName): RerankVerdict
    {
        if (\count($found) > 1) {
            return RerankVerdict::undecided(self::SOURCE, \sprintf('%d candidate numbers found (%s)', \count($found), $viewName));
        }

        return new RerankVerdict($found[0], self::SOURCE, 'number read in: ' . $viewName);
    }
}
