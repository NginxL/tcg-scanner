<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Tests\Support\IcuParameters;
use App\Tests\Support\TranslationFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The catalogues in translations/ (one file per domain and language): every language has exactly the same keys, no text
 * is empty, a text has the same parameters in both languages, every key that the code asks for exists and every key is
 * used somewhere. `bin/console lint:translations` (make quality) checks the syntax of the files.
 */
final class TranslationCatalogueTest extends TestCase
{
    /**
     * Keys that code builds from a prefix: language.name.<code>, error.status.<status code>
     */
    private const array DYNAMIC_PREFIXES = ['language.name.', 'error.status.'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function domainProvider(): iterable
    {
        foreach (TranslationFiles::domains() as $domain) {
            yield $domain => [$domain];
        }
    }

    public function testThereIsACatalogueForEveryLanguageOfEveryDomainAndNoOtherLanguage(): void
    {
        $files = TranslationFiles::files();

        foreach (TranslationFiles::domains() as $domain) {
            self::assertContains($domain . '.en.yaml', $files);
            self::assertContains($domain . '.de.yaml', $files);
        }
        self::assertCount(2 * \count(TranslationFiles::domains()), $files, 'only English and German');
    }

    #[DataProvider('domainProvider')]
    public function testBothLanguagesHaveExactlyTheSameKeys(string $domain): void
    {
        $english = array_keys(TranslationFiles::catalogue($domain, 'en'));
        $german = array_keys(TranslationFiles::catalogue($domain, 'de'));

        self::assertSame([], array_values(array_diff($english, $german)), 'keys that the German catalogue lacks');
        self::assertSame([], array_values(array_diff($german, $english)), 'keys that the English catalogue lacks');
    }

    #[DataProvider('domainProvider')]
    public function testNoTextIsEmpty(string $domain): void
    {
        foreach (['en', 'de'] as $locale) {
            foreach (TranslationFiles::catalogue($domain, $locale) as $key => $text) {
                self::assertNotSame('', trim($text), $domain . '.' . $locale . ' ' . $key);
            }
        }
    }

    #[DataProvider('domainProvider')]
    public function testATextHasTheSameParametersInBothLanguages(string $domain): void
    {
        $german = TranslationFiles::catalogue($domain, 'de');
        foreach (TranslationFiles::catalogue($domain, 'en') as $key => $text) {
            self::assertSame(IcuParameters::of($text), IcuParameters::of($german[$key] ?? ''), $domain . ' ' . $key);
        }
    }

    public function testEveryKeyThatTheCodeAsksForExists(): void
    {
        $known = [...array_keys(TranslationFiles::catalogue('messages+intl-icu', 'en')), ...array_keys(TranslationFiles::catalogue('validators', 'en'))];
        $missing = [];
        foreach (TranslationFiles::sources() as $file => $source) {
            // 'a.b.c'|trans, 'a.b.c'|trans({...}), ->trans('a.b.c' ...)
            preg_match_all("/'([a-z0-9_]+(?:\\.[a-z0-9_]+)+)'\\s*\\|\\s*trans\\b|->trans\\(\\s*'([a-z0-9_]+(?:\\.[a-z0-9_]+)+)'/", $source, $matches);
            foreach (array_diff([...$matches[1], ...$matches[2]], ['', ...$known]) as $key) {
                $missing[] = $key . ' (' . $file . ')';
            }
        }

        self::assertSame([], $missing, 'keys used in code or templates without a text');
    }

    public function testEveryKeyIsUsedSomewhere(): void
    {
        $code = implode("\n", TranslationFiles::sources());
        $unused = [];
        foreach (['messages+intl-icu', 'validators'] as $domain) {
            foreach (array_keys(TranslationFiles::catalogue($domain, 'en')) as $key) {
                if (! $this->isUsed($key, $code)) {
                    $unused[] = $domain . ' ' . $key;
                }
            }
        }

        self::assertSame([], $unused, 'keys that nothing uses (delete them)');
    }

    private function isUsed(string $key, string $code): bool
    {
        if (str_contains($code, "'" . $key . "'")) {
            return true;
        }
        return array_any(self::DYNAMIC_PREFIXES, fn (string $prefix): bool => str_starts_with($key, $prefix) && str_contains($code, "'" . $prefix . "'"));
    }
}
