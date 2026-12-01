<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * The search and filters of the collection page. Every criterion is optional; the given ones combine with AND.
 */
final readonly class CollectionFilter
{
    public const int MAX_QUERY_LENGTH = 100;

    public string $query;

    public ?string $rarity;

    public function __construct(
        string $query = '',
        public ?int $gameId = null,
        public ?int $setId = null,
        ?string $rarity = null,
    ) {
        $this->query = mb_substr(trim($query), 0, self::MAX_QUERY_LENGTH);
        $trimmedRarity = $rarity === null ? '' : trim($rarity);
        $this->rarity = $trimmedRarity === '' ? null : $trimmedRarity;
    }

    /**
     * Reads GET or POST parameters leniently: anything that is not usable is treated as "no filter".
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input): self
    {
        return new self(
            self::string($input['q'] ?? null),
            self::positiveInt($input['game'] ?? null),
            self::positiveInt($input['set'] ?? null),
            self::string($input['rarity'] ?? null),
        );
    }

    public function isActive(): bool
    {
        return $this->query !== '' || $this->gameId !== null || $this->setId !== null || $this->rarity !== null;
    }

    /**
     * The parameters for a URL; criteria that are not set are left out.
     *
     * @return array<string, string|int>
     */
    public function toParameters(): array
    {
        return array_filter([
            'q' => $this->query,
            'game' => $this->gameId,
            'set' => $this->setId,
            'rarity' => $this->rarity,
        ], static fn (string|int|null $value): bool => $value !== null && $value !== '');
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (! \is_string($value) || ! ctype_digit($value) || \strlen($value) > 9) {
            return null;
        }

        $number = (int) $value;

        return $number > 0 ? $number : null;
    }
}
