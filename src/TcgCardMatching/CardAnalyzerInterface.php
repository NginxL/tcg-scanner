<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\Shared\TcgCard\Dto\CardRecognitionDto;
use Symfony\AI\Platform\Message\Content\Image;

interface CardAnalyzerInterface
{
    public function analyzeImage(Image $image): CardRecognitionDto;
}
