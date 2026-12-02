<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Gd;
use Random\Randomizer;

/**
 * Draws a card picture as if it had been photographed with a phone: smaller than the picture on a background, turned
 * a few degrees and tilted (a keystone: one edge narrower), with a shift of brightness, contrast and colour, a slight
 * blur, sometimes a glare spot, and JPEG compression. All numbers come from the DistortionProfile and the Randomizer,
 * so one seed gives the same picture again. The picture has the proportions of the scan frame (5:7).
 */
final readonly class CardPhotoSimulator
{
    public const int WIDTH = 1000;

    public const int HEIGHT = 1400;

    public function __construct(
        private BackgroundPainter $background,
        private GlarePainter $glare,
    ) {
    }

    /**
     * @return string the JPEG bytes
     */
    public function simulate(\GdImage $card, DistortionProfile $profile, Randomizer $random): string
    {
        $photo = $this->background->paint(self::WIDTH, self::HEIGHT, $random);
        $this->place($photo, $card, $profile, $random);
        $this->shiftColour($photo, $profile, $random);
        for ($pass = $random->getInt(0, $profile->maxBlurPasses); $pass > 0; --$pass) {
            imagefilter($photo, \IMG_FILTER_GAUSSIAN_BLUR);
        }
        if ($random->getFloat(0, 1) < $profile->glareChance) {
            $this->glare->paint($photo, $profile->glareStrength, $random);
        }

        return Gd::jpeg($photo, $random->getInt($profile->minJpegQuality, $profile->maxJpegQuality));
    }

    private function place(\GdImage $photo, \GdImage $card, DistortionProfile $profile, Randomizer $random): void
    {
        $width = (int) round(self::WIDTH * $this->between($random, $profile->minCardWidth, $profile->maxCardWidth));
        $height = (int) round($width * imagesy($card) / imagesx($card));
        $tilted = $this->tilt(Gd::scaled($card, $width, $height), $this->between($random, -$profile->maxTilt, $profile->maxTilt));
        $angle = $this->between($random, -$profile->maxRotation, $profile->maxRotation);
        $rotated = Gd::rotate($tilted, $angle, (int) imagecolorallocatealpha($tilted, 0, 0, 0, 127));
        $x = intdiv(self::WIDTH - imagesx($rotated), 2) + (int) round(self::WIDTH * $random->getFloat(-0.03, 0.03));
        $y = intdiv(self::HEIGHT - imagesy($rotated), 2) + (int) round(self::HEIGHT * $random->getFloat(-0.03, 0.03));
        imagealphablending($photo, true);
        imagecopy($photo, $rotated, $x, $y, 0, 0, imagesx($rotated), imagesy($rotated));
    }

    private function between(Randomizer $random, float $min, float $max): float
    {
        return $max > $min ? $random->getFloat($min, $max) : $min;
    }

    /**
     * Perspective as seen from a phone held above one end of the card: row by row narrower towards one edge. A positive
     * tilt narrows the top edge by that share of the width, a negative one the bottom edge.
     */
    private function tilt(\GdImage $card, float $tilt): \GdImage
    {
        $width = imagesx($card);
        $height = imagesy($card);
        $tilted = Gd::transparent($width, $height);
        for ($y = 0; $y < $height; ++$y) {
            $towardsNarrow = $tilt > 0 ? 1 - $y / $height : $y / $height;
            $rowWidth = max(1, (int) round($width * (1 - abs($tilt) * $towardsNarrow)));
            imagecopyresampled($tilted, $card, intdiv($width - $rowWidth, 2), $y, 0, $y, $rowWidth, 1, $width, 1);
        }

        return $tilted;
    }

    private function shiftColour(\GdImage $photo, DistortionProfile $profile, Randomizer $random): void
    {
        imagefilter($photo, \IMG_FILTER_BRIGHTNESS, $random->getInt(-$profile->maxBrightness, $profile->maxBrightness));
        imagefilter($photo, \IMG_FILTER_CONTRAST, $random->getInt(-$profile->maxContrast, $profile->maxContrast));
        imagefilter(
            $photo,
            \IMG_FILTER_COLORIZE,
            $random->getInt(-$profile->maxColourShift, $profile->maxColourShift),
            $random->getInt(-$profile->maxColourShift, $profile->maxColourShift),
            $random->getInt(-$profile->maxColourShift, $profile->maxColourShift),
        );
    }
}
