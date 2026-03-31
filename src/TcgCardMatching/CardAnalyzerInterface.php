<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\TcgCardMatching\Dto\AnalysisResult;
use Symfony\AI\Platform\Message\Content\Image;

interface CardAnalyzerInterface
{
    public function analyzeImage(Image $image): AnalysisResult;
}
