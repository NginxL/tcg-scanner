<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\EmbeddedCardCatalogInterface;
use App\TcgCardMatching\Evaluation\Exception\ImageDownloadFailedException;
use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;
use App\TcgCardMatching\Evaluation\Exception\SampleSetException;
use App\TcgCardMatching\Evaluation\Gd;
use App\TcgCardMatching\Evaluation\Manifest\ManifestReader;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Builds a synthetic photo set: picks random cards that have an embedding, downloads the first picture of each, draws
 * the requested number of "phone photos" of it and writes them with a manifest.csv that app:recognition:evaluate reads.
 * A card whose picture cannot be fetched or decoded is skipped and reported; the next card of the shuffled list takes
 * its place, until the count is reached or twenty cards in a row failed (the image host is probably not reachable).
 */
final readonly class SampleSetBuilder
{
    private const int MAX_FAILURES_IN_A_ROW = 20;

    public function __construct(
        private EmbeddedCardCatalogInterface $catalog,
        private CardImageDownloader $downloader,
        private CardPhotoSimulator $simulator,
        private SampleManifestWriter $manifestWriter,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * @param \Closure(string, bool): void|null $onCard called for every card that was tried: its find id and whether it worked
     */
    public function build(string $directory, SampleSetOptions $options, ?\Closure $onCard = null): SampleSetResult
    {
        $manifestPath = $directory . '/' . ManifestReader::FILE_NAME;
        if (! $options->overwrite && $this->filesystem->exists($manifestPath)) {
            throw new SampleSetException(\sprintf('%s already exists; use --force to replace the set in that folder.', $manifestPath));
        }
        $candidates = $this->shuffled($options);
        $rows = [];
        $failures = [];
        $cards = 0;
        $failuresInARow = 0;
        foreach ($candidates as $findId) {
            if ($cards >= $options->count || $failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                break;
            }
            try {
                $rows = [...$rows, ...$this->photosOf($findId, $directory, $cards + 1, $options)];
                ++$cards;
                $failuresInARow = 0;
                $this->report($onCard, $findId, true);
            } catch (ImageDownloadFailedException|ImageProcessingException $e) {
                $failures[] = new SampleFailure($findId, $e->getMessage());
                ++$failuresInARow;
                $this->report($onCard, $findId, false);
            }
        }
        if ($rows === []) {
            throw new SampleSetException(\sprintf('No card picture could be turned into a photo (%d failures). First reason: %s', \count($failures), $failures[0]->reason ?? 'none'));
        }
        $this->manifestWriter->write($manifestPath, $rows);

        return new SampleSetResult($cards, \count($rows), $failures);
    }

    /**
     * @return list<string>
     */
    private function shuffled(SampleSetOptions $options): array
    {
        $findIds = $this->catalog->embeddedFindIds($options->game);
        if ($findIds === []) {
            throw new SampleSetException('No card with an embedding' . ($options->game === null ? '' : ' in the game "' . $options->game . '"') . ' was found; import the cards and run ai:store:vectorize first.');
        }

        $shuffled = [];
        foreach (new Randomizer(new Mt19937($options->seed))->shuffleArray($findIds) as $findId) {
            if (\is_string($findId)) {
                $shuffled[] = $findId;
            }
        }

        return $shuffled;
    }

    /**
     * @return list<array{file: string, find_id: string}>
     */
    private function photosOf(string $findId, string $directory, int $number, SampleSetOptions $options): array
    {
        $url = $this->catalog->firstImageUrl($findId) ?? throw new ImageDownloadFailedException('the card has no image URL.');
        $card = Gd::fromBytes($this->downloader->download($url));
        $rows = [];
        for ($variant = 1; $variant <= $options->variants; ++$variant) {
            $random = new Randomizer(new Mt19937(crc32($options->seed . '|' . $findId . '|' . $variant)));
            $file = \sprintf('sample-%04d-v%d.jpg', $number, $variant);
            $this->write($directory . '/' . $file, $this->simulator->simulate($card, $options->difficulty->profile(), $random));
            $rows[] = [
                'file' => $file,
                'find_id' => $findId,
            ];
        }

        return $rows;
    }

    private function write(string $path, string $bytes): void
    {
        try {
            $this->filesystem->dumpFile($path, $bytes);
        } catch (IOExceptionInterface $e) {
            throw new SampleSetException('Cannot write ' . $path . ': ' . $e->getMessage(), 0, $e);
        }
    }

    private function report(?\Closure $onCard, string $findId, bool $worked): void
    {
        if ($onCard instanceof \Closure) {
            $onCard($findId, $worked);
        }
    }
}
