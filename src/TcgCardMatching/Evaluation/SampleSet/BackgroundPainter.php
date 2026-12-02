<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Gd;
use Random\Randomizer;

/**
 * The surface the card lies on: a plain colour, a vertical gradient or blotchy noise (a table, a cloth, a playmat).
 */
final class BackgroundPainter
{
    private const int NOISE_SCALE = 8;

    public function paint(int $width, int $height, Randomizer $random): \GdImage
    {
        return match ($random->getInt(0, 2)) {
            0 => $this->solid($width, $height, $random),
            1 => $this->gradient($width, $height, $random),
            default => $this->noise($width, $height, $random),
        };
    }

    private function solid(int $width, int $height, Randomizer $random): \GdImage
    {
        $image = Gd::create($width, $height);
        imagefill($image, 0, 0, $this->colour($image, ...$this->tone($random)));

        return $image;
    }

    private function gradient(int $width, int $height, Randomizer $random): \GdImage
    {
        $image = Gd::create($width, $height);
        [$r1, $g1, $b1] = $this->tone($random);
        [$r2, $g2, $b2] = $this->tone($random);
        for ($y = 0; $y < $height; ++$y) {
            $mix = $y / max(1, $height - 1);
            $colour = $this->colour(
                $image,
                (int) round($r1 + ($r2 - $r1) * $mix),
                (int) round($g1 + ($g2 - $g1) * $mix),
                (int) round($b1 + ($b2 - $b1) * $mix),
            );
            imageline($image, 0, $y, $width, $y, $colour);
        }

        return $image;
    }

    private function noise(int $width, int $height, Randomizer $random): \GdImage
    {
        $small = Gd::create(intdiv($width, self::NOISE_SCALE), intdiv($height, self::NOISE_SCALE));
        [$red, $green, $blue] = $this->tone($random);
        for ($y = 0; $y < imagesy($small); ++$y) {
            for ($x = 0; $x < imagesx($small); ++$x) {
                $jitter = $random->getInt(-35, 35);
                imagesetpixel($small, $x, $y, $this->colour($small, $red + $jitter, $green + $jitter, $blue + $jitter));
            }
        }

        return Gd::scaled($small, $width, $height);
    }

    /**
     * @return array{int, int, int}
     */
    private function tone(Randomizer $random): array
    {
        return [$random->getInt(40, 210), $random->getInt(40, 210), $random->getInt(40, 210)];
    }

    private function colour(\GdImage $image, int $red, int $green, int $blue): int
    {
        return (int) imagecolorallocate($image, max(0, min(255, $red)), max(0, min(255, $green)), max(0, min(255, $blue)));
    }
}
