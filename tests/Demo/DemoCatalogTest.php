<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\DemoCard;
use App\Demo\DemoCatalog;
use App\Demo\Exception\DemoDataUnavailableException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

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

    public function testVectorsAreDeterministicUnitVectorsAndOrthogonalExceptForLookalikes(): void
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

                self::assertEqualsWithDelta($this->expectedDot($card, $other), $this->dot($vector, $other->vector()), 1e-9);
            }
        }
    }

    public function testTheBundledCardsIncludeLookalikesAndAPoorScan(): void
    {
        $cards = new DemoCatalog(self::DIRECTORY, 'demo')->cards();

        self::assertCount(2, array_filter($cards, static fn (DemoCard $card): bool => $card->lookalikePosition !== null));
        self::assertCount(1, array_filter($cards, static fn (DemoCard $card): bool => $card->scanScore < 1.0));
        foreach ($cards as $card) {
            if ($card->lookalikePosition !== null) {
                self::assertNotSame($card->position, $card->lookalikePosition);
                self::assertGreaterThan(0.0, $card->similarity);
                self::assertLessThan(1.0, $card->similarity);
            }
        }
    }

    public function testAPoorScanTurnsTheQueryAwayFromTheStoredVector(): void
    {
        $card = new DemoCard(3, 'S-1', 'C', 'Sample Card A', 'a.png', 'abc', scanScore: 0.87);

        $query = $card->queryVector();

        self::assertCount(DemoCard::VECTOR_DIMENSIONS, $query);
        self::assertEqualsWithDelta(1.0, $this->dot($query, $query), 1e-9);
        // Atlas scores a dot product d as (1 + d) / 2
        self::assertEqualsWithDelta(0.87, (1 + $this->dot($query, $card->vector())) / 2, 1e-9);
        self::assertSame($card->vector(), new DemoCard(3, 'S-1', 'C', 'Sample Card A', 'a.png', 'abc')->queryVector());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidTraits(): iterable
    {
        yield 'unknown look-alike' => [[
            'similarTo' => 'NOPE-1',
            'similarity' => 0.9,
        ], 'must be the code of another card'];
        yield 'look-alike of itself' => [[
            'similarTo' => 'EMB-001',
            'similarity' => 0.9,
        ], 'must be the code of another card'];
        yield 'look-alike that is not a code' => [[
            'similarTo' => 7,
            'similarity' => 0.9,
        ], 'must be the code of another card'];
        yield 'look-alike without similarity' => [[
            'similarTo' => 'EMB-002',
        ], 'together'];
        yield 'similarity without look-alike' => [[
            'similarity' => 0.9,
        ], 'together'];
        yield 'similarity of 1' => [[
            'similarTo' => 'EMB-002',
            'similarity' => 1,
        ], 'together'];
        yield 'similarity above 1' => [[
            'similarTo' => 'EMB-002',
            'similarity' => 1.5,
        ], 'from 0 to 1'];
        yield 'similarity not a number' => [[
            'similarTo' => 'EMB-002',
            'similarity' => 'high',
        ], 'from 0 to 1'];
        yield 'scan score of 0.5' => [[
            'scanScore' => 0.5,
        ], 'above 0.5 and at most 1'];
        yield 'scan score above 1' => [[
            'scanScore' => 1.2,
        ], 'from 0 to 1'];
    }

    /**
     * @param array<string, mixed> $traits
     */
    #[DataProvider('invalidTraits')]
    public function testRefusesInconsistentLookalikeAndScanTraits(array $traits, string $message): void
    {
        $this->expectException(DemoDataUnavailableException::class);
        $this->expectExceptionMessage($message);

        $this->catalogWith($traits);
    }

    public function testReadsTheLookalikeAndScanTraitsOfACard(): void
    {
        $card = $this->catalogWith([
            'similarTo' => 'EMB-002',
            'similarity' => 0.8,
            'scanScore' => 0.9,
        ])->cards()[0] ?? self::fail('no card');

        self::assertSame(1, $card->lookalikePosition);
        self::assertSame(0.8, $card->similarity);
        self::assertSame(0.9, $card->scanScore);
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
     * A catalog of the first two sample cards, the first one with the given extra keys in cards.json.
     *
     * @param array<string, mixed> $traits
     */
    private function catalogWith(array $traits): DemoCatalog
    {
        $directory = sys_get_temp_dir() . '/demo-catalog-test-' . bin2hex(random_bytes(4));
        mkdir($directory . '/images', 0o777, true);
        foreach (['logo.png', 'emb-001.png', 'emb-002.png'] as $file) {
            copy(self::DIRECTORY . '/images/' . $file, $directory . '/images/' . $file);
        }
        file_put_contents($directory . '/cards.json', json_encode([
            'game' => [
                'name' => 'Sample Game',
                'language' => 'en',
                'logo' => 'logo.png',
            ],
            'set' => [
                'code' => 'EMB',
                'name' => 'Sample Set',
            ],
            'cards' => [
                [
                    'code' => 'EMB-001',
                    'rarity' => 'C',
                    'name' => 'Sample Card A',
                    'image' => 'emb-001.png',
                ] + $traits,
                [
                    'code' => 'EMB-002',
                    'rarity' => 'C',
                    'name' => 'Sample Card B',
                    'image' => 'emb-002.png',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            return new DemoCatalog($directory, 'demo');
        } finally {
            new Filesystem()->remove($directory);
        }
    }

    private function expectedDot(DemoCard $card, DemoCard $other): float
    {
        if ($card->lookalikePosition === $other->position) {
            return $card->similarity;
        }

        return $other->lookalikePosition === $card->position ? $other->similarity : 0.0;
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
