<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Gd;
use App\TcgCardMatching\Evaluation\SampleSet\BackgroundPainter;
use App\TcgCardMatching\Evaluation\SampleSet\CardPhotoSimulator;
use App\TcgCardMatching\Evaluation\SampleSet\Difficulty;
use App\TcgCardMatching\Evaluation\SampleSet\DistortionProfile;
use App\TcgCardMatching\Evaluation\SampleSet\GlarePainter;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(CardPhotoSimulator::class)]
#[CoversClass(BackgroundPainter::class)]
#[CoversClass(GlarePainter::class)]
#[CoversClass(Difficulty::class)]
#[UsesClass(DistortionProfile::class)]
#[UsesClass(Gd::class)]
final class CardPhotoSimulatorTest extends TestCase
{
    public function testMakesAPortraitJpegWithTheProportionsOfTheScanFrame(): void
    {
        $info = getimagesizefromstring($this->simulate(Difficulty::Medium, 1));

        self::assertIsArray($info);
        self::assertSame(\IMAGETYPE_JPEG, $info[2]);
        self::assertSame([CardPhotoSimulator::WIDTH, CardPhotoSimulator::HEIGHT], [$info[0], $info[1]]);
    }

    public function testTheSameSeedGivesTheSamePhotoAndAnotherSeedAnotherOne(): void
    {
        self::assertSame($this->simulate(Difficulty::Hard, 7), $this->simulate(Difficulty::Hard, 7));
        self::assertNotSame($this->simulate(Difficulty::Hard, 7), $this->simulate(Difficulty::Hard, 8));
    }

    /**
     * @return iterable<string, array{Difficulty}>
     */
    public static function difficulties(): iterable
    {
        foreach (Difficulty::cases() as $difficulty) {
            yield $difficulty->value => [$difficulty];
        }
    }

    #[DataProvider('difficulties')]
    public function testTheCardIsSmallerThanThePhotoAndTheBackgroundShowsAtTheEdges(Difficulty $difficulty): void
    {
        $photo = $this->simulate($difficulty, 3);

        // The red marker of the test card is in its top left corner; nothing red in the picture corners of the photo
        $corner = TestImages::pixel($photo, 3, 3);
        self::assertFalse($corner[0] > 200 && $corner[1] < 80 && $corner[2] < 80, 'the card must not fill the whole picture');
    }

    public function testTheProfilesGrowWithTheDifficulty(): void
    {
        $easy = Difficulty::Easy->profile();
        $medium = Difficulty::Medium->profile();
        $hard = Difficulty::Hard->profile();

        self::assertLessThan($medium->maxRotation, $easy->maxRotation);
        self::assertLessThan($hard->maxRotation, $medium->maxRotation);
        self::assertGreaterThan($medium->minCardWidth, $easy->minCardWidth);
        self::assertGreaterThan($hard->minCardWidth, $medium->minCardWidth);
        self::assertLessThan($medium->maxTilt, $easy->maxTilt);
        self::assertLessThan($hard->maxTilt, $medium->maxTilt);
        self::assertGreaterThan($medium->minJpegQuality, $easy->minJpegQuality);
        self::assertGreaterThan($hard->minJpegQuality, $medium->minJpegQuality);
        self::assertSame(0.0, $easy->glareChance);
        self::assertGreaterThan($medium->glareChance, $hard->glareChance);
    }

    public function testDifficultyIsReadByItsName(): void
    {
        self::assertSame(Difficulty::Hard, Difficulty::tryFrom('hard'));
        self::assertNull(Difficulty::tryFrom('impossible'));
    }

    public function testAGlareSpotBrightensThePhoto(): void
    {
        $withGlare = new DistortionProfile(0.0, 0.9, 0.9, 0.0, 0, 0, 0, 0, 1.0, 1.0, 95, 95);
        $withoutGlare = new DistortionProfile(0.0, 0.9, 0.9, 0.0, 0, 0, 0, 0, 0.0, 1.0, 95, 95);
        $card = TestImages::image(500, 700);

        $bright = $this->simulator()->simulate($card, $withGlare, new Randomizer(new Mt19937(11)));
        $plain = $this->simulator()->simulate($card, $withoutGlare, new Randomizer(new Mt19937(11)));

        self::assertGreaterThan($this->meanBrightness($plain), $this->meanBrightness($bright));
    }

    public function testBlurSoftensTheEdges(): void
    {
        $sharp = new DistortionProfile(0.0, 0.9, 0.9, 0.0, 0, 0, 0, 0, 0.0, 0.0, 95, 95);
        $blurred = new DistortionProfile(0.0, 0.9, 0.9, 0.0, 0, 0, 0, 3, 0.0, 0.0, 95, 95);
        $card = TestImages::image(500, 700);

        $sharpness = [0.0, 0.0];
        foreach (range(1, 6) as $seed) {
            $sharpness[0] += $this->sharpness($this->simulator()->simulate($card, $sharp, new Randomizer(new Mt19937($seed))));
            $sharpness[1] += $this->sharpness($this->simulator()->simulate($card, $blurred, new Randomizer(new Mt19937($seed))));
        }

        self::assertLessThan($sharpness[0], $sharpness[1], 'the blurred photos have softer edges');
    }

    private function simulator(): CardPhotoSimulator
    {
        return new CardPhotoSimulator(new BackgroundPainter(), new GlarePainter());
    }

    private function simulate(Difficulty $difficulty, int $seed): string
    {
        return $this->simulator()->simulate(TestImages::image(500, 700), $difficulty->profile(), new Randomizer(new Mt19937($seed)));
    }

    /**
     * Mean difference of the red channel between neighbouring pixels (every fourth row): high for crisp edges.
     */
    private function sharpness(string $jpeg): float
    {
        $image = Gd::fromBytes($jpeg);
        $sum = 0;
        $count = 0;
        for ($y = 0; $y < imagesy($image); $y += 4) {
            for ($x = 1; $x < imagesx($image); ++$x) {
                $sum += abs((((int) imagecolorat($image, $x, $y)) >> 16 & 0xFF) - (((int) imagecolorat($image, $x - 1, $y)) >> 16 & 0xFF));
                ++$count;
            }
        }

        return $sum / $count;
    }

    private function meanBrightness(string $jpeg): float
    {
        $image = Gd::fromBytes($jpeg);
        $small = Gd::scaled($image, 20, 28);
        $sum = 0;
        for ($y = 0; $y < 28; ++$y) {
            for ($x = 0; $x < 20; ++$x) {
                $rgb = (int) imagecolorat($small, $x, $y);
                $sum += (($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF);
            }
        }

        return $sum / (20 * 28 * 3);
    }
}
