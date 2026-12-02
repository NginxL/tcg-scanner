<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

/**
 * The ranges the simulator draws from for one photo.
 */
final readonly class DistortionProfile
{
    /**
     * @param float $maxRotation degrees, either direction
     * @param float $minCardWidth smallest share of the picture width the card covers
     * @param float $maxCardWidth largest share
     * @param float $maxTilt perspective: how much narrower the top edge of the card gets (share of its width)
     * @param int $maxBrightness GD brightness shift, either direction (-255..255)
     * @param int $maxContrast GD contrast shift, either direction (-100..100)
     * @param int $maxColourShift shift per colour channel, either direction (-255..255)
     * @param int $maxBlurPasses number of Gaussian blur passes, 0 to this
     * @param float $glareChance chance (0..1) that a glare spot is drawn
     * @param float $glareStrength how opaque the middle of the glare spot is (0..1)
     */
    public function __construct(
        public float $maxRotation,
        public float $minCardWidth,
        public float $maxCardWidth,
        public float $maxTilt,
        public int $maxBrightness,
        public int $maxContrast,
        public int $maxColourShift,
        public int $maxBlurPasses,
        public float $glareChance,
        public float $glareStrength,
        public int $minJpegQuality,
        public int $maxJpegQuality,
    ) {
    }
}
