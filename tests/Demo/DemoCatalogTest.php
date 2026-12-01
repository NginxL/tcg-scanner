<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\DemoCard;
use App\Demo\DemoCatalog;
use App\Demo\Exception\DemoDataUnavailableException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DemoCatalog::class)]
#[CoversClass(DemoCard::class)]
#[UsesClass(DemoDataUnavailableException::class)]
final class DemoCatalogTest extends TestCase
{
    private const string DIRECTORY = __DIR__ . '/../../demo';

    public function testLoadsTheBundledSampleCards(): void
    {
        $catalog = new DemoCatalog(self::DIRECTORY, 'demo');

        self::assertCount(12, $catalog->cards());
        self::assertSame('Orrery Tactics', $catalog->gameName);
    }

    public function testRefusesToRunOutsideTheDemoEnvironment(): void
    {
        $this->expectException(DemoDataUnavailableException::class);
        $this->expectExceptionMessage('only available with APP_ENV=demo');

        new DemoCatalog(self::DIRECTORY, 'prod');
    }

    public function testFailsClearlyWhenTheDataIsMissing(): void
    {
        $this->expectException(DemoDataUnavailableException::class);
        $this->expectExceptionMessage('not part of the production image');

        new DemoCatalog(sys_get_temp_dir() . '/missing-demo-data', 'demo');
    }

    public function testVectorsAreDeterministicOrthogonalUnitVectors(): void
    {
        $cards = new DemoCatalog(self::DIRECTORY, 'demo')->cards();

        self::assertSame($this->vectors($cards), $this->vectors(new DemoCatalog(self::DIRECTORY, 'demo')->cards()));

        foreach ($cards as $card) {
            $vector = $card->vector();

            self::assertCount(DemoCard::VECTOR_DIMENSIONS, $vector);
            self::assertEqualsWithDelta(1.0, array_sum(array_map(static fn (float $x): float => $x * $x, $vector)), 1e-9);
            foreach ($cards as $other) {
                if ($other === $card) {
                    continue;
                }

                self::assertEqualsWithDelta(0.0, $this->dot($vector, $other->vector()), 1e-9);
            }
        }
    }

    public function testFindsACardOnlyByTheExactBytesOfItsImage(): void
    {
        $catalog = new DemoCatalog(self::DIRECTORY, 'demo');
        $card = $catalog->cards()[0] ?? self::fail('The demo catalog has no cards.');
        $path = $catalog->imagePath($card->imageFile);
        self::assertNotNull($path);
        $bytes = (string) file_get_contents($path);

        self::assertSame($card, $catalog->findByImageBytes($bytes));
        self::assertNotInstanceOf(DemoCard::class, $catalog->findByImageBytes($bytes . "\0"));
    }

    public function testServesOnlyKnownImageFiles(): void
    {
        $catalog = new DemoCatalog(self::DIRECTORY, 'demo');

        self::assertNotNull($catalog->imagePath(($catalog->cards()[0] ?? self::fail('The demo catalog has no cards.'))->imageFile));
        self::assertNotNull($catalog->imagePath($catalog->logoFile));
        self::assertNull($catalog->imagePath('../cards.json'));
        self::assertNull($catalog->imagePath('unknown.png'));
    }

    /**
     * @param list<DemoCard> $cards
     *
     * @return list<list<float>>
     */
    private function vectors(array $cards): array
    {
        return array_map(static fn (DemoCard $card): array => $card->vector(), $cards);
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private function dot(array $a, array $b): float
    {
        return array_sum(array_map(static fn (float $x, float $y): float => $x * $y, $a, $b));
    }
}
