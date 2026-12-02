<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use Random\Randomizer;

/**
 * A soft white highlight like the reflection of a lamp on a sleeve: stacked translucent ellipses that get smaller and
 * more opaque towards the middle.
 */
final class GlarePainter
{
    private const int STEPS = 24;

    /**
     * Opacity of one ellipse at full strength; the 24 layers add up to a clearly visible, soft spot.
     */
    private const float LAYER_OPACITY = 0.08;

    public function paint(\GdImage $image, float $strength, Randomizer $random): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $centreX = (int) round($width * $random->getFloat(0.25, 0.75));
        $centreY = (int) round($height * $random->getFloat(0.2, 0.8));
        $radius = $width * $random->getFloat(0.15, 0.3);
        imagealphablending($image, true);
        for ($step = 0; $step < self::STEPS; ++$step) {
            $share = 1 - $step / self::STEPS;
            $colour = (int) imagecolorallocatealpha($image, 255, 255, 255, max(0, min(127, 127 - (int) round(127 * $strength * self::LAYER_OPACITY))));
            imagefilledellipse($image, $centreX, $centreY, (int) round($radius * 2 * $share), (int) round($radius * 1.4 * $share), $colour);
        }
    }
}
