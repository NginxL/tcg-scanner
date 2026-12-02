<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\LlmConfiguration;
use App\TcgCardMatching\Rerank\Llm\LlmModel;
use App\TcgCardMatching\Rerank\Llm\LlmPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(LlmConfiguration::class)]
#[CoversClass(LlmModel::class)]
final class LlmConfigurationTest extends TestCase
{
    public function testTheModelsKeepTheirOrderAndTheFreeSuffix(): void
    {
        $configuration = $this->configuration('openrouter:vendor/model-a:free, gemini:flash-x ,openrouter:vendor/model-b', 'k1', 'k2');

        self::assertEquals([
            new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-a:free'),
            new LlmModel(LlmPlatform::Gemini, 'flash-x'),
            new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-b'),
        ], $configuration->models());
    }

    public function testEntriesWithoutKeyOfTheirPlatformOrMalformedOnesAreDropped(): void
    {
        $configuration = $this->configuration('openrouter:model-a,gemini:flash-x,other:model-c,openrouter,openrouter:', '', 'k2');

        self::assertEquals([new LlmModel(LlmPlatform::Gemini, 'flash-x')], $configuration->models());
    }

    public function testNothingUsableWarnsOnlyOnce(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $configuration = new LlmConfiguration('', '', '', 8.0, $logger);

        self::assertSame([], $configuration->models());
        self::assertSame([], $configuration->models());
    }

    public function testAWorkingConfigurationDoesNotWarn(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        new LlmConfiguration('gemini:flash-x', '', 'k2', 8.0, $logger)->models();
    }

    public function testKeysAreRemovedFromTexts(): void
    {
        $configuration = $this->configuration('gemini:flash-x', 'or-secret-1', 'gm-secret-2');

        self::assertSame(
            'Bearer *** and *** failed',
            $configuration->redact('Bearer or-secret-1 and gm-secret-2 failed'),
        );
    }

    public function testAnEmptyKeyDoesNotMangleTexts(): void
    {
        self::assertSame('plain text', $this->configuration('', '', '')->redact('plain text'));
    }

    private function configuration(string $models, string $openRouterKey, string $geminiKey): LlmConfiguration
    {
        return new LlmConfiguration($models, $openRouterKey, $geminiKey, 8.0, self::createStub(LoggerInterface::class));
    }
}
