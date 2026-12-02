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
 * (spaces removed), must be at least five characters and must not be followed by another digit. A number that is the start of another
 * candidate's number only counts if the text after it is long enough and differs from the rest of the longer number.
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
     *                      that only occurs inside the longer number of another found candidate does not count, and
     *                      neither does a number that is the start of another candidate's number unless the text
     *                      after it shows that it is not the longer one
     */
    public function find(string $text, array $candidates): array
    {
        $lines = array_map(static fn (string $line): string => strtoupper((string) preg_replace('/\s+/', '', $line)), $this->split('/\R/', $text));
        $numbers = [];
        foreach ($candidates as $candidate) {
            $number = $this->normaliseNumber(self::cardNumber($candidate->findId));
            $numbers[$candidate->findId] = [$number, (string) preg_replace('/[^A-Z0-9]/', '', $number)];
        }

        $found = [];
        foreach ($numbers as $findId => [$number, $letters]) {
            if (\strlen($letters) >= self::MIN_LENGTH && $this->isShown($number, $letters, array_column($numbers, 1), $lines)) {
                $found[(string) $findId] = $letters;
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
     * The number is shown when it occurs without a digit after it and, for every longer number that starts with it,
     * the text after it is long enough to tell and differs from the rest of that longer number.
     *
     * @param list<string> $allLetters the letters of the numbers of all candidates
     * @param list<string> $lines
     */
    private function isShown(string $number, string $letters, array $allLetters, array $lines): bool
    {
        $continuations = [];
        foreach ($allLetters as $other) {
            if (\strlen($other) > \strlen($letters) && str_starts_with($other, $letters)) {
                $continuations[] = substr($other, \strlen($letters));
            }
        }

        return array_any($this->afterTexts($number, $lines), static fn (string $after): bool => array_all(
            $continuations,
            static fn (string $continuation): bool => \strlen($after) >= \strlen($continuation) && ! str_starts_with($after, $continuation),
        ));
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
     * The text (folded) after every place in the lines where the number occurs and is not followed by a digit. A
     * letter that only folds to a digit (the S of the rarity "SR") is not a digit, so the check looks at the
     * unfolded line; folding keeps every offset.
     *
     * @param list<string> $lines upper case, spaces removed
     *
     * @return list<string>
     */
    private function afterTexts(string $number, array $lines): array
    {
        $tokens = array_map(preg_quote(...), array_filter($this->split('/[^A-Z0-9]+/', $number), static fn (string $t): bool => $t !== ''));
        $pattern = '~' . implode('.{0,2}', $tokens) . '~';
        $afterTexts = [];
        foreach ($lines as $line) {
            $folded = strtr($line, self::LOOK_ALIKES_FROM, self::LOOK_ALIKES_TO);
            if (preg_match_all($pattern, $folded, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($matches[0] ?? [] as [$match, $offset]) {
                $end = $offset + \strlen($match);
                if (preg_match('/\d/', $line[$end] ?? '') !== 1) {
                    $afterTexts[] = substr($folded, $end);
                }
            }
        }

        return $afterTexts;
    }

    /**
     * Upper case and look-alikes folded, separators kept (they become the gaps of the search pattern).
     */
    private function normaliseNumber(string $number): string
    {
        return strtr(strtoupper(trim($number)), self::LOOK_ALIKES_FROM, self::LOOK_ALIKES_TO);
    }
}
