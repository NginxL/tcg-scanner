<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Exception;

/**
 * An image could not be read, drawn or encoded (GD refused, the file is not an image, it is too large to decode).
 */
final class ImageProcessingException extends \RuntimeException
{
}
