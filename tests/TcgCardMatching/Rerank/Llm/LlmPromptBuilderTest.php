<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\LlmPlatform;
use App\TcgCardMatching\Rerank\Llm\LlmPromptBuilder;
use App\TcgCardMatching\Rerank\RerankCandidate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;

#[CoversClass(LlmPromptBuilder::class)]
#[CoversClass(LlmPlatform::class)]
final class LlmPromptBuilderTest extends TestCase
{
    private const string JPEG = "\xFF\xD8\xFFsample-photo";

    public function testTheRequestHoldsThePhotoAsGivenAndEveryCandidateWithItsName(): void
    {
        $content = $this->content(LlmPlatform::OpenRouter);

        $images = array_values(array_filter($content, static fn (object $part): bool => $part instanceof Image));
        self::assertCount(1, $images);
        self::assertSame(self::JPEG, $images[0]->asBinary());
        self::assertSame('image/jpeg', $images[0]->getFormat());
        $texts = $this->texts($content);
        self::assertStringContainsString('findId: card-a, name: Sample Card A', $texts);
        self::assertStringContainsString('findId: card-b, name: Sample Card B', $texts);
    }

    public function testOpenRouterGetsThePicturesAsUrlsOfTheCandidatesThatHaveOne(): void
    {
        $urls = array_values(array_filter(
            $this->content(LlmPlatform::OpenRouter),
            static fn (object $part): bool => $part instanceof ImageUrl,
        ));

        self::assertCount(1, $urls);
        self::assertSame('https://images.example.com/a.png', $urls[0]->getUrl());
    }

    public function testGeminiGetsNamesOnly(): void
    {
        $content = $this->content(LlmPlatform::Gemini);

        self::assertSame([], array_filter($content, static fn (object|string $part): bool => $part instanceof ImageUrl));
        self::assertStringContainsString('Sample Card A', $this->texts($content));
    }

    public function testTheVectorScoresDoNotReachTheModel(): void
    {
        self::assertStringNotContainsString('0.9', $this->texts($this->content(LlmPlatform::OpenRouter)));
    }

    /**
     * @return list<object>
     */
    private function content(LlmPlatform $platform): array
    {
        $bag = new LlmPromptBuilder()->build(self::JPEG, [
            new RerankCandidate('card-a', 'Sample Card A', 'https://images.example.com/a.png', 0.95),
            new RerankCandidate('card-b', 'Sample Card B', null, 0.93),
        ], $platform);
        $user = $bag->getUserMessage();
        self::assertNotNull($user);

        return array_values($user->getContent());
    }

    /**
     * @param list<object> $content
     */
    private function texts(array $content): string
    {
        return implode("\n", array_map(
            static fn (object $part): string => $part instanceof Text ? $part->getText() : '',
            $content,
        ));
    }
}
