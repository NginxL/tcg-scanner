<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;

/**
 * A platform whose models answer from a script: the text to return, or an exception to throw, by model name. Records
 * the name of every model that was asked and the request it got. No request leaves the process.
 */
final class ScriptedLlmPlatform implements PlatformInterface
{
    /**
     * @var list<string>
     */
    private array $asked = [];

    /**
     * @var list<array<mixed>|object|string>
     */
    private array $inputs = [];

    /**
     * @param array<string, \Throwable|string> $script
     */
    public function __construct(
        private readonly array $script,
    ) {
    }

    /**
     * @return list<string> names of the models that were asked, in order
     */
    public function asked(): array
    {
        return $this->asked;
    }

    /**
     * @return list<array<mixed>|object|string> the input of every request
     */
    public function inputs(): array
    {
        return $this->inputs;
    }

    #[\Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $name = $model instanceof Model ? $model->getName() : $model;
        $this->asked[] = $name;
        $this->inputs[] = $input;
        $answer = $this->script[$name] ?? throw new \LogicException('Unexpected model ' . $name);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return MockPlatformFactory::createPlatform($answer)->invoke($model, $input, $options);
    }

    #[\Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        throw new \LogicException('The scripted platform has no model catalog');
    }
}
