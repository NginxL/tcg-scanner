<?php

declare(strict_types=1);

namespace App\Demo\Exception;

use App\TcgCardMatching\Exception\ImageNotRecognisedExceptionInterface;

final class UnknownSampleImageException extends \RuntimeException implements ImageNotRecognisedExceptionInterface
{
}
