<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\Exception\CacheFailedException;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Keeps what the matcher answered for a prepared photo (find ids and scores of the candidates), keyed by the SHA-256 of
 * the prepared JPEG, so that a second evaluation of the same photos (for example with another --reranker) makes no
 * paid embedding call. The files hold card keys and stay on the disk. The cache does not know the catalogue: delete
 * the folder after the cards are embedded again, the embedding model changes or the catalogue is imported anew.
 * Answers without candidates are not kept (an index that is not ready yet gives one), nor are errors.
 */
final readonly class CandidateCache
{
    public function __construct(
        private string $directory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * @return list<ScoredCard>|null null when the photo is not in the cache (or its file is unreadable)
     */
    public function get(string $jpeg): ?array
    {
        $path = $this->path($jpeg);
        $json = is_file($path) ? @file_get_contents($path) : false;
        $data = $json === false ? null : json_decode($json, true);
        if (! \is_array($data) || ! \is_array($data['candidates'] ?? null)) {
            return null;
        }
        $candidates = [];
        foreach ($data['candidates'] as $row) {
            if (! \is_array($row) || ! \is_string($row['findId'] ?? null) || ! \is_float($row['score'] ?? null) && ! \is_int($row['score'] ?? null)) {
                return null;
            }
            $candidates[] = new ScoredCard($row['findId'], (float) $row['score']);
        }

        return $candidates === [] ? null : $candidates;
    }

    public function has(string $jpeg): bool
    {
        return $this->get($jpeg) !== null;
    }

    /**
     * @param list<ScoredCard> $candidates best first
     *
     * @throws CacheFailedException when the folder cannot be written
     */
    public function put(string $jpeg, array $candidates): void
    {
        if ($candidates === []) {
            return;
        }
        $rows = array_map(static fn (ScoredCard $c): array => [
            'findId' => $c->findId,
            'score' => $c->score,
        ], $candidates);
        try {
            $this->filesystem->dumpFile($this->path($jpeg), json_encode([
                'candidates' => $rows,
            ], \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
        } catch (IOExceptionInterface $e) {
            throw new CacheFailedException('Cannot write the embedding cache: ' . $e->getMessage(), 0, $e);
        }
    }

    private function path(string $jpeg): string
    {
        return rtrim($this->directory, '/') . '/' . hash('sha256', $jpeg) . '.json';
    }
}
