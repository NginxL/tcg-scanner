<?php

declare(strict_types=1);

namespace App\Tests\Functional\Templates;

use PHPUnit\Framework\TestCase;

/**
 * The Content-Security-Policy (ContentSecurityPolicySubscriber) forbids inline scripts and styles, so a template that
 * contains one would silently stop working in the browser. Code lives in assets/, behaviour in Stimulus controllers.
 *
 * E-mail templates are exempt: a mail client does not apply the CSP of the site, and mail clients need inline CSS.
 */
final class NoInlineCodeTest extends TestCase
{
    private const array FORBIDDEN = [
        'an inline <script>' => '/<script(?![^>]*\ssrc=)/i',
        'a <style> element' => '/<style[\s>]/i',
        'a style attribute' => '/\sstyle\s*=/i',
        'an event handler attribute' => '/\son[a-z]+\s*=\s*["\']/i',
        'a javascript: URL' => '/javascript:/i',
    ];

    public function testTemplatesContainNoInlineCode(): void
    {
        $root = \dirname(__DIR__, 3) . '/templates';
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (! str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            if (str_ends_with($file->getFilename(), '_email.html.twig')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // Twig comments may talk about these things
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
            foreach (self::FORBIDDEN as $what => $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $found[] = substr($file->getPathname(), \strlen($root) + 1) . ': ' . $what;
                }
            }
        }

        self::assertSame([], $found, "Templates with inline code that the Content-Security-Policy blocks:\n" . implode("\n", $found));
    }
}
