<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Exception;

/**
 * The sample set cannot be built at all (no card with an embedding, the target directory is taken, nothing could be
 * downloaded). Single cards that fail are reported, they do not throw this.
 */
final class SampleSetException extends \RuntimeException
{
}
