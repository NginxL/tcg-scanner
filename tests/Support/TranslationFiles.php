<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * Reads the translation catalogues (translations/) and the sources that use them (templates, PHP code, scripts).
 */
final class TranslationFiles
{
    private const string ROOT = __DIR__ . '/../..';

    /**
     * @return list<string> the domains that have an English catalogue, sorted
     */
    public static function domains(): array
    {
        $domains = [];
        foreach (self::glob('*.en.yaml') as $file) {
            $domains[] = (string) preg_replace('/\.en\.yaml$/', '', basename($file));
        }
        sort($domains);

        return $domains;
    }

    /**
     * @return list<string> the file names in translations/
     */
    public static function files(): array
    {
        return array_map(basename(...), self::glob('*.yaml'));
    }

    /**
     * The catalogue as dotted key => text (the files are nested by page).
     *
     * @return array<string, string>
     */
    public static function catalogue(string $domain, string $locale): array
    {
        $data = Yaml::parseFile(self::ROOT . '/translations/' . $domain . '.' . $locale . '.yaml');
        \assert(\is_array($data));

        return self::flatten($data, '');
    }

    /**
     * @return array<string, string> file => source of the templates, PHP code and scripts
     */
    public static function sources(): array
    {
        $sources = [];
        foreach (['templates', 'src', 'assets'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                \assert($file instanceof \SplFileInfo);
                if (preg_match('/\.(twig|php|js)$/', $file->getFilename()) === 1) {
                    $sources[$directory . '/' . substr($file->getPathname(), \strlen(self::ROOT . '/' . $directory) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private static function glob(string $pattern): array
    {
        $files = glob(self::ROOT . '/translations/' . $pattern);

        return $files === false ? [] : $files;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<string, string>
     */
    private static function flatten(array $node, string $prefix): array
    {
        $flat = [];
        foreach ($node as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (\is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = \is_scalar($value) ? (string) $value : '';
            }
        }

        return $flat;
    }
}
