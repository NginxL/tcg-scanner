<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\RerankCandidate;

/**
 * Finds the numbers of candidate cards in text that Tesseract read from a photo. The card number is the find id
 * without its rarity ("ABC/W12-345 R" has the number "ABC/W12-345").
 *
 * Both sides are normalised the same way: upper case, and the letters that OCR and print mix up with digits count as
 * those digits (O is 0, I and L are 1, S is 5, B is 8, Z is 2). Two cards whose numbers differ only in such letters
 * then both match, and the answer is not unique, which is the safe outcome. The separators of the number ("/", "-")
 * match any one or two characters, because they are what OCR misreads most. A number is looked for line by line
 * (spaces removed), must be at least five characters and must not be followed by another digit.
 */
final readonly class CardNumberFinder
{
    public const int MIN_LENGTH = 5;

    private const string LOOK_ALIKES_FROM = 'OILSBZ';

    private const string LOOK_ALIKES_TO = '011582';

    /**
     * @param list<RerankCandidate> $candidates
     *
     * @return list<string> the find ids of the candidates whose number is in the text, without duplicates; a number
     *                      that only occurs inside the longer number of another found candidate does not count
     */
    public function find(string $text, array $candidates): array
    {
        $lines = array_map($this->normaliseLine(...), $this->split('/\R/', $text));
        $found = [];
        foreach ($candidates as $candidate) {
            $number = $this->normaliseNumber(self::cardNumber($candidate->findId));
            $letters = (string) preg_replace('/[^A-Z0-9]/', '', $number);
            if (\strlen($letters) >= self::MIN_LENGTH && $this->occursIn($number, $lines)) {
                $found[$candidate->findId] = $letters;
            }
        }

        return array_keys(array_filter($found, static fn (string $number): bool => array_all(
            $found,
            static fn (string $other): bool => $other === $number || ! str_contains($other, $number),
        )));
    }

    /**
     * The find id without its rarity (the last word), as printed on the card.
     */
    public static function cardNumber(string $findId): string
    {
        return preg_replace('/\s+\S+$/', '', trim($findId)) ?? $findId;
    }

    /**
     * @return list<string>
     */
    private function split(string $pattern, string $subject): array
    {
        $parts = preg_split($pattern, $subject);

        return $parts === false ? [] : $parts;
    }

    /**
     * @param list<string> $lines
     */
    private function occursIn(string $number, array $lines): bool
    {
        $tokens = array_map(preg_quote(...), array_filter($this->split('/[^A-Z0-9]+/', $number), static fn (string $t): bool => $t !== ''));
        $pattern = '~' . implode('.{0,2}', $tokens) . '(?!\d)~';

        return array_any($lines, static fn (string $line): bool => preg_match($pattern, $line) === 1);
    }

    private function normaliseLine(string $line): string
    {
        return strtr(strtoupper((string) preg_replace('/\s+/', '', $line)), self::LOOK_ALIKES_FROM, self::LOOK_ALIKES_TO);
    }

    /**
     * Upper case and look-alikes folded, separators kept (they become the gaps of the search pattern).
     */
    private function normaliseNumber(string $number): string
    {
        return strtr(strtoupper(trim($number)), self::LOOK_ALIKES_FROM, self::LOOK_ALIKES_TO);
    }
}
