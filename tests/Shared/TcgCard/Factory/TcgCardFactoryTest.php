<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\Factory;

use App\Shared\TcgCard\Dto\CardInfoDto;
use App\Shared\TcgCard\Dto\CardRecognitionDto;
use App\Shared\TcgCard\Dto\MarketContextDto;
use App\Shared\TcgCard\Dto\MetadataDto;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Factory\TcgCardFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TcgCardFactory::class)]
#[UsesClass(TcgCard::class)]
#[UsesClass(CardRecognitionDto::class)]
#[UsesClass(CardInfoDto::class)]
#[UsesClass(MarketContextDto::class)]
#[UsesClass(MetadataDto::class)]
final class TcgCardFactoryTest extends TestCase
{
    private TcgCardFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new TcgCardFactory();
    }

    public function testCreateMapsAllFieldsFromDto(): void
    {
        $dto = new CardRecognitionDto(
            cardInfo: new CardInfoDto(
                name: 'Pikachu',
                setCode: 'SFN',
                cardNumber: 'SFN/S108-E001',
                rarity: 'RR',
                language: 'ja',
            ),
            marketContext: new MarketContextDto(isShiny: false, isFirstEdition: false),
            metadata: new MetadataDto(
                confidenceOverall: 0.95,
                confidenceCardNumber: 0.92,
                potentialErrors: [],
            ),
        );

        $card = $this->factory->createTcgCardFromCardRecognitionDto($dto);

        $this->assertSame('SFN/S108-E001', $card->getCardNumber());
        $this->assertSame('RR', $card->getRarity());
        $this->assertSame('Pikachu', $card->getName());
        $this->assertSame('SFN', $card->getSetCode());
        $this->assertSame('ja', $card->getLanguage());
        $this->assertSame(0.95, $card->getConfidenceOverall());
        $this->assertSame(0.92, $card->getConfidenceCardNumber());
        $this->assertSame([], $card->getPotentialErrors());
    }

    public function testCreateWithPotentialErrors(): void
    {
        $errors = ['Image too blurry', 'Card number partially obscured'];
        $dto = new CardRecognitionDto(
            cardInfo: new CardInfoDto(
                name: 'Eevee',
                setCode: 'SFN',
                cardNumber: 'SFN/S108-E010',
                rarity: 'C',
                language: 'en',
            ),
            marketContext: new MarketContextDto(),
            metadata: new MetadataDto(
                confidenceOverall: 0.4,
                confidenceCardNumber: 0.3,
                potentialErrors: $errors,
            ),
        );

        $card = $this->factory->createTcgCardFromCardRecognitionDto($dto);

        $this->assertSame($errors, $card->getPotentialErrors());
        $this->assertSame(0.4, $card->getConfidenceOverall());
    }

    public function testLlmDataIsPopulatedFromDto(): void
    {
        $dto = new CardRecognitionDto(
            cardInfo: new CardInfoDto('Mewtwo', 'SFN', 'SFN/S108-E099', 'SR', 'ja'),
            marketContext: new MarketContextDto(),
            metadata: new MetadataDto(0.99, 0.99),
        );

        $card = $this->factory->createTcgCardFromCardRecognitionDto($dto);

        $llmData = $card->getLlmData();
        $this->assertIsArray($llmData);
        $this->assertArrayHasKey('cardInfo', $llmData);
        $this->assertSame('Mewtwo', $llmData['cardInfo']['name']);
    }
}
