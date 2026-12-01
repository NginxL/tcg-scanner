<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * The parameter names of a translation text: ICU ({name}, {name, number}, {name, plural, one {...} other {...}}) and
 * validator style ({{ name }}). The words in the branches of a plural or select are not parameters; the texts in the
 * branches are read for parameters again.
 */
final class IcuParameters
{
    /**
     * @return list<string> sorted, without duplicates
     */
    public static function of(string $text): array
    {
        $names = [];
        if (preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $text, $validator) !== 0) {
            $names = $validator[1];
            $text = (string) preg_replace('/\{\{\s*\w+\s*\}\}/', '', $text);
        }
        $names = array_values(array_unique([...$names, ...self::icu($text)]));
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private static function icu(string $text): array
    {
        $names = [];
        foreach (self::groups($text) as $group) {
            $parts = explode(',', $group, 3);
            $names[] = trim($parts[0]);
            if (\in_array(trim($parts[1] ?? ''), ['plural', 'select', 'selectordinal'], true)) {
                foreach (self::groups($parts[2] ?? '') as $branch) {
                    $names = [...$names, ...self::icu($branch)];
                }
            }
        }

        return $names;
    }

    /**
     * The contents of the top-level {...} groups of a text.
     *
     * @return list<string>
     */
    private static function groups(string $text): array
    {
        $groups = [];
        $depth = 0;
        $start = 0;
        foreach (str_split($text) as $position => $character) {
            if ($character === '{' && $depth++ === 0) {
                $start = $position + 1;
            } elseif ($character === '}' && --$depth === 0) {
                $groups[] = substr($text, $start, $position - $start);
            }
        }

        return $groups;
    }
}
