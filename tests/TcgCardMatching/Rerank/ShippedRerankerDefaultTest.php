<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank;

use App\TcgCardMatching\Rerank\RerankSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

/**
 * The default that ships (.env, and compose.prod.yaml for a production start) is the card-number second opinion.
 */
#[CoversClass(RerankSettings::class)]
final class ShippedRerankerDefaultTest extends TestCase
{
    public function testTheShippedEnvironmentAsksTheOcrSecondOpinion(): void
    {
        $values = new Dotenv()->parse((string) file_get_contents(__DIR__ . '/../../../.env'));

        $value = $values['MATCH_RERANKER'] ?? null;
        self::assertIsString($value);
        $settings = new RerankSettings($value);

        self::assertSame([RerankSettings::OCR], $settings->rerankers);
        self::assertTrue($settings->enabled());
    }

    public function testTheProductionComposeFileFallsBackToOcr(): void
    {
        $compose = (string) file_get_contents(__DIR__ . '/../../../compose.prod.yaml');

        self::assertStringContainsString('MATCH_RERANKER: ${MATCH_RERANKER:-ocr}', $compose);
    }
}
