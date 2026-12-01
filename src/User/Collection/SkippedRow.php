<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * A row of the import file that was not imported. The reason is a fixed English text (for logs and tests), never a value
 * from the file. The user reads its translation: translationKey() and translationParameters() derive the message key
 * (domain "messages") and its parameters from the reason, so adding a reason means adding a pattern below.
 */
final readonly class SkippedRow
{
    /**
     * Reason pattern => [message key, parameter name of the first capture group or null].
     *
     * @var array<string, array{string, string|null}>
     */
    private const array TRANSLATIONS = [
        '/^the card is already in row (\d+)$/' => ['csv.skip.duplicate', 'row'],
        '/^column find_id is missing or empty$/' => ['csv.skip.no_key', null],
        '/^quantity is not a whole number from 1 to (\d+)$/' => ['csv.skip.bad_quantity', 'max'],
        '/^unknown card$/' => ['csv.skip.unknown_card', null],
    ];

    /**
     * @param int $row row number as a spreadsheet shows it (the header is row 1)
     */
    public function __construct(
        public int $row,
        public string $reason,
    ) {
    }

    /**
     * The message key of the reason; the English reason itself when it has no translation.
     */
    public function translationKey(): string
    {
        return $this->translation()[0] ?? $this->reason;
    }

    /**
     * @return array<string, string> numbers as text: they are shown as they are, without a thousands separator
     */
    public function translationParameters(): array
    {
        $translation = $this->translation();

        return $translation !== null && $translation[1] !== null ? [
            $translation[1] => (string) $translation[2],
        ] : [];
    }

    /**
     * @return array{string, string|null, int}|null
     */
    private function translation(): ?array
    {
        foreach (self::TRANSLATIONS as $pattern => [$key, $parameter]) {
            if (preg_match($pattern, $this->reason, $matches) === 1) {
                return [$key, $parameter, (int) ($matches[1] ?? 0)];
            }
        }

        return null;
    }
}
