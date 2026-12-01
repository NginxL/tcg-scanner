<?php

declare(strict_types=1);

namespace App\Tests\Functional\Templates;

use App\Shared\TcgCard\Entity\TcgGame;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The game library must never make the browser load a logo from a third-party host.
 */
final class BrowseLogoTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function logoProvider(): iterable
    {
        yield 'local path is rendered' => ['/demo/images/logo.png', true];
        yield 'remote URL is ignored' => ['https://publisher.example/logo.png', false];
        yield 'protocol-relative URL is ignored' => ['//publisher.example/logo.png', false];
        yield 'empty logo shows the name' => ['', false];
    }

    #[DataProvider('logoProvider')]
    public function testLogoIsOnlyRenderedForLocalPaths(string $logo, bool $expectImage): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        \assert($twig instanceof Environment);

        $game = new TcgGame()->setName('Sample Game')->setLanguage('en')->setLogo($logo);
        $html = $twig->render('browse/index.html.twig', [
            'games' => [$game],
        ]);

        self::assertStringNotContainsString('publisher.example', $html);
        if ($expectImage) {
            self::assertStringContainsString('src="' . $logo . '"', $html);
        } else {
            self::assertStringNotContainsString('<img', $html);
            self::assertStringContainsString('Sample Game', $html);
        }
    }
}
