<?php

declare(strict_types=1);

namespace App\Tests\Functional\Templates;

use PHPUnit\Framework\TestCase;

/**
 * Everything a person reads goes through a translation key ('...'|trans), so a template must not contain text of its own:
 * neither text between the tags nor the text attributes aria-label, title, placeholder and alt. Names that are not
 * translated (the product name, the language names) are listed below. Run it after adding a template.
 */
final class NoHardCodedTextTest extends TestCase
{
    /**
     * Text that is allowed to stand in a template as it is.
     */
    private const array ALLOWED = [
        'TCG Scanner',
        'EN',
        'DE',
        'you@example.com',
        'john.doe@example.com',
    ];

    private const array TEXT_ATTRIBUTES = ['aria-label', 'title', 'placeholder', 'alt', 'aria-description'];

    public function testTemplatesHaveNoTextOfTheirOwn(): void
    {
        $root = \dirname(__DIR__, 3) . '/templates';
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (! str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            foreach ($this->textsOf((string) file_get_contents($file->getPathname())) as $text) {
                $found[] = substr($file->getPathname(), \strlen($root) + 1) . ': ' . $text;
            }
        }

        self::assertSame([], $found, 'text in a template without a translation key');
    }

    public function testTheCheckFindsHardCodedText(): void
    {
        self::assertSame(['Hello'], $this->textsOf('<p class="x">Hello</p>'));
        self::assertSame(['Close'], $this->textsOf('<button aria-label="Close">{{ icon }}</button>'));
        self::assertSame(['Search'], $this->textsOf('<input placeholder="Search">'));
        self::assertSame([], $this->textsOf('<p>{{ \'a.b\'|trans }}</p><input placeholder="{{ \'a.c\'|trans }}">{# Hello #}'));
        self::assertSame([], $this->textsOf('<svg><title>Words</title></svg><script>var a = "words";</script>'));
        self::assertSame([], $this->textsOf('<p>© {{ year }} · TCG Scanner</p><span aria-hidden="true">✕</span>'));
    }

    /**
     * @return list<string>
     */
    private function textsOf(string $template): array
    {
        $source = (string) preg_replace(
            ['/\{#.*?#\}/s', '/<!--.*?-->/s', '/<svg\b.*?<\/svg>/si', '/<script\b.*?<\/script>/si', '/<style\b.*?<\/style>/si'],
            '',
            $template,
        );
        $texts = [...$this->attributeTexts($source), ...$this->textNodes($source)];

        $found = [];
        foreach ($texts as $text) {
            $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($text)));
            $text = trim(str_replace(self::ALLOWED, '', $text), " \t·©/|:,.-");
            if ($this->isText($text)) {
                $found[] = $text;
            }
        }

        return $found;
    }

    private function isText(string $text): bool
    {
        // A value with {{ }} or {% %} is built from a translation
        return preg_match('/\p{L}{2,}/u', $text) === 1 && ! str_contains($text, '{{') && ! str_contains($text, '{%');
    }

    /**
     * @return list<string> the literal values of the text attributes
     */
    private function attributeTexts(string $source): array
    {
        preg_match_all('/\s(?:' . implode('|', self::TEXT_ATTRIBUTES) . ')="([^"]*)"/', $source, $matches);

        return $matches[1];
    }

    /**
     * @return list<string> the text between the tags, without Twig tags and expressions
     */
    private function textNodes(string $source): array
    {
        $source = (string) preg_replace(['/\{%.*?%\}/s', '/\{\{.*?\}\}/s'], ' ', $source);
        // A tag, with quoted attribute values that can contain ">" (data-action="click->controller#method")
        $source = (string) preg_replace('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', "\n", $source);

        return array_map(trim(...), explode("\n", $source));
    }
}
