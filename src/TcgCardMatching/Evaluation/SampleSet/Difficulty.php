<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

/**
 * How badly the synthetic "phone photo" is made. Easy is a clean, almost straight shot; hard is a hurried one with a
 * small card, a visible tilt, uneven light, a blur, a glare spot and heavy compression.
 */
enum Difficulty: string
{
    case Easy = 'easy';
    case Medium = 'medium';
    case Hard = 'hard';

    public function profile(): DistortionProfile
    {
        return match ($this->value) {
            self::Easy->value => new DistortionProfile(2.0, 0.85, 0.95, 0.02, 15, 10, 8, 1, 0.0, 0.0, 85, 92),
            self::Medium->value => new DistortionProfile(5.0, 0.75, 0.90, 0.06, 30, 20, 20, 1, 0.4, 0.35, 72, 88),
            default => new DistortionProfile(10.0, 0.60, 0.85, 0.12, 50, 35, 35, 2, 0.8, 0.6, 55, 80),
        };
    }
}
