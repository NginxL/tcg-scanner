<?php

declare(strict_types=1);

namespace App\Demo;

use App\Demo\Exception\DemoDataUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * The bundled sample cards (demo/cards.json) and their images (demo/images/).
 *
 * Exists only in the "demo" environment (and refuses to be built in any other one): the demo/ directory is not part
 * of the production image, so a production container can neither serve nor seed demo data.
 */
#[When(DemoCatalog::ENVIRONMENT)]
final readonly class DemoCatalog
{
    public const string ENVIRONMENT = 'demo';

    /**
     * URL prefix under which App\Demo\Controller\DemoImageController serves the bundled images.
     */
    public const string IMAGE_URL_PREFIX = '/demo/images/';

    public string $gameName;

    public string $gameLanguage;

    public string $logoFile;

    public string $setCode;

    public string $setName;

    /**
     * @var list<DemoCard>
     */
    private array $cards;

    /**
     * @var array<string, DemoCard> by SHA-256 of the image bytes
     */
    private array $cardsByHash;

    public function __construct(
        #[Autowire('%kernel.project_dir%/demo')]
        private string $directory,
        #[Autowire('%kernel.environment%')]
        string $environment,
    ) {
        if ($environment !== self::ENVIRONMENT) {
            throw new DemoDataUnavailableException(\sprintf('Demo data is only available with APP_ENV=%s (current environment: "%s").', self::ENVIRONMENT, $environment));
        }

        $spec = $this->readSpec();
        $this->gameName = $this->string($spec['game'], 'name');
        $this->gameLanguage = $this->string($spec['game'], 'language');
        $this->logoFile = $this->string($spec['game'], 'logo');
        $this->setCode = $this->string($spec['set'], 'code');
        $this->setName = $this->string($spec['set'], 'name');
        $this->requireImage($this->logoFile);

        $cards = [];
        $cardsByHash = [];
        $positions = $this->positionsByCode($spec['cards']);
        foreach ($spec['cards'] as $position => $row) {
            if ($position >= DemoCard::MAX_CARDS) {
                throw new DemoDataUnavailableException(\sprintf('At most %d demo cards are supported.', DemoCard::MAX_CARDS));
            }

            $imageFile = $this->string($row, 'image');
            $sha256 = hash('sha256', $this->requireImage($imageFile));
            if (isset($cardsByHash[$sha256])) {
                throw new DemoDataUnavailableException(\sprintf('The demo image "%s" is identical to the image of another card.', $imageFile));
            }

            $card = new DemoCard($position, $this->string($row, 'code'), $this->string($row, 'rarity'), $this->string($row, 'name'), $imageFile, $sha256, ...$this->scanTraits($row, $positions));
            $cards[] = $card;
            $cardsByHash[$sha256] = $card;
        }

        $this->cards = $cards;
        $this->cardsByHash = $cardsByHash;
    }

    /**
     * @return list<DemoCard>
     */
    public function cards(): array
    {
        return $this->cards;
    }

    public function findByImageBytes(string $bytes): ?DemoCard
    {
        return $this->cardsByHash[hash('sha256', $bytes)] ?? null;
    }

    /**
     * Path of a bundled image, only for the file names listed in cards.json (never an arbitrary path).
     */
    public function imagePath(string $file): ?string
    {
        if ($file !== $this->logoFile && ! $this->isCardImage($file)) {
            return null;
        }

        return $this->directory . '/images/' . $file;
    }

    public function imageUrl(string $file): string
    {
        return self::IMAGE_URL_PREFIX . $file;
    }

    private function isCardImage(string $file): bool
    {
        return array_any($this->cards, fn (DemoCard $card): bool => $card->imageFile === $file);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int<0, 511>> position in cards.json by card code
     */
    private function positionsByCode(array $rows): array
    {
        $positions = [];
        foreach ($rows as $position => $row) {
            if ($position < DemoCard::MAX_CARDS) {
                $positions[$this->string($row, 'code')] = $position;
            }
        }

        return $positions;
    }

    /**
     * The optional keys of a card that shape what the demo recognition returns for its sample image: "similarTo" (the
     * code of another card, which becomes the runner-up) with "similarity" (0 to 1, exclusive), and "scanScore" (0.5
     * to 1: how well the sample image scans, 1 is perfect).
     *
     * @param array<string, mixed> $row
     * @param array<string, int<0, 511>> $positions
     *
     * @return array{lookalikePosition: int<0, 511>|null, similarity: float, scanScore: float}
     */
    private function scanTraits(array $row, array $positions): array
    {
        $code = $this->string($row, 'code');
        $similarTo = $row['similarTo'] ?? null;
        $lookalike = null;
        if ($similarTo !== null) {
            $lookalike = \is_string($similarTo) && $similarTo !== $code ? ($positions[$similarTo] ?? null) : null;
            if ($lookalike === null) {
                throw new DemoDataUnavailableException(\sprintf('cards.json: "similarTo" of %s must be the code of another card.', $code));
            }
        }

        $similarity = $this->fraction($row, 'similarity', 0.0, 'similarity');
        if (($lookalike !== null) !== ($similarity > 0.0) || $similarity >= 1.0) {
            throw new DemoDataUnavailableException(\sprintf('cards.json: %s needs "similarTo" and a "similarity" between 0 and 1 (exclusive) together.', $code));
        }

        $scanScore = $this->fraction($row, 'scanScore', 1.0, 'scanScore');
        if ($scanScore <= 0.5) {
            throw new DemoDataUnavailableException(\sprintf('cards.json: "scanScore" of %s must be above 0.5 and at most 1.', $code));
        }

        return [
            'lookalikePosition' => $lookalike,
            'similarity' => $similarity,
            'scanScore' => $scanScore,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fraction(array $row, string $key, float $default, string $label): float
    {
        $value = $row[$key] ?? $default;
        if (! \is_int($value) && ! \is_float($value) || $value < 0 || $value > 1) {
            throw new DemoDataUnavailableException(\sprintf('cards.json: "%s" must be a number from 0 to 1.', $label));
        }

        return (float) $value;
    }

    /**
     * @return array{game: array<string, mixed>, set: array<string, mixed>, cards: list<array<string, mixed>>}
     */
    private function readSpec(): array
    {
        $file = $this->directory . '/cards.json';
        $contents = is_file($file) ? file_get_contents($file) : false;
        if ($contents === false) {
            throw new DemoDataUnavailableException(\sprintf('Demo data not found: "%s" is missing. The demo/ directory is not part of the production image; run demo mode from a checkout of the repository.', $file));
        }

        $spec = json_decode($contents, true);
        if (! \is_array($spec) || ! \is_array($spec['game'] ?? null) || ! \is_array($spec['set'] ?? null) || ! \is_array($spec['cards'] ?? null) || ! array_is_list($spec['cards'])) {
            throw new DemoDataUnavailableException(\sprintf('"%s" is not valid: expected the keys "game", "set" and a list "cards".', $file));
        }

        /** @var array{game: array<string, mixed>, set: array<string, mixed>, cards: list<array<string, mixed>>} $spec */
        return $spec;
    }

    private function requireImage(string $file): string
    {
        $path = $this->directory . '/images/' . $file;
        $bytes = basename($file) === $file && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new DemoDataUnavailableException(\sprintf('Demo image not found: "%s".', $path));
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed> $data
     * @return non-empty-string
     */
    private function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! \is_string($value) || $value === '') {
            throw new DemoDataUnavailableException(\sprintf('cards.json: "%s" must be a non-empty string.', $key));
        }

        return $value;
    }
}
