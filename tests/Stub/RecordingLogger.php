<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use Psr\Log\AbstractLogger;

/**
 * A logger that keeps the messages it was given.
 */
final class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<string>
     */
    private array $messages = [];

    /**
     * @return list<string>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->messages[] = (string) $message;
    }
}
