<?php

declare(strict_types=1);

namespace App\User\Collection\Exception;

/**
 * The file as a whole cannot be imported (too large, not UTF-8 text, no usable header, too many rows). The message is
 * written for the user and never contains anything taken from the file.
 */
final class InvalidCollectionCsvException extends \RuntimeException
{
}
