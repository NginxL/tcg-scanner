<?php

declare(strict_types=1);

namespace App\User\Collection\Exception;

/**
 * The file as a whole cannot be imported (too large, not UTF-8 text, no usable header, too many rows). The message is
 * English and for logs and tests; the user reads the translation of the key (domain "messages", see translations/),
 * which is written for the user and never contains anything taken from the file.
 */
final class InvalidCollectionCsvException extends \RuntimeException
{
    /**
     * @param array<string, string> $translationParameters
     */
    public function __construct(
        string $message,
        public readonly string $translationKey,
        public readonly array $translationParameters = [],
    ) {
        parent::__construct($message);
    }
}
