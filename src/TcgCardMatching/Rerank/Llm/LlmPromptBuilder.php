<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\RerankCandidate;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * The request for one photo: the photo, then every candidate with its findId, its name and, when the provider fetches
 * URLs, its picture. The vector scores are left out on purpose so that they do not sway the model.
 */
final readonly class LlmPromptBuilder
{
    private const string INSTRUCTION = <<<'TEXT'
        You compare the photo of a trading card with a list of candidate cards and name the candidate that shows the
        same card as the photo. Compare name, card number, artwork and layout. Pick a candidate only when you are
        sure; if two candidates look alike or the photo is unreadable, answer with null.
        Reply with one JSON object and nothing else: {"findId": "<findId of one candidate or null>", "reason":
        "<one short sentence>"}.
        TEXT;

    /**
     * @param list<RerankCandidate> $candidates
     */
    public function build(string $jpeg, array $candidates, LlmPlatform $platform, bool $withPictureUrls = true): MessageBag
    {
        $parts = ['The photo to identify:', new Image($jpeg, 'image/jpeg'), 'The candidates:'];
        foreach ($candidates as $candidate) {
            array_push($parts, ...$this->describe($candidate, $platform, $withPictureUrls));
        }

        return new MessageBag(Message::forSystem(self::INSTRUCTION), Message::ofUser(...$parts));
    }

    /**
     * @return list<ContentInterface|string>
     */
    private function describe(RerankCandidate $candidate, LlmPlatform $platform, bool $withPictureUrls): array
    {
        $parts = [\sprintf('findId: %s, name: %s', $candidate->findId, $candidate->name)];
        if ($withPictureUrls && $platform->fetchesImageUrls() && $candidate->imageUrl !== null) {
            $parts[] = new ImageUrl($candidate->imageUrl);
        }

        return $parts;
    }
}
