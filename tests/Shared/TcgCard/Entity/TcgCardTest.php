<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\Entity;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TcgCard::class)]
#[UsesClass(CardNumber::class)]
#[UsesClass(Rarity::class)]
#[UsesClass(FindId::class)]
final class TcgCardTest extends TestCase
{
    public function testGetFindIdDerivedFromCardNumberAndRarity(): void
    {
        $card = (new TcgCard())
            ->setCardNumber(new CardNumber('SFN/S108-E001'))
            ->setRarity(new Rarity('RR'));

        self::assertNotNull($card->getFindId());
        self::assertSame('SFN/S108-E001 RR', $card->getFindId()->value());
    }

    public function testGetFindIdRecomputesWhenCardNumberChanges(): void
    {
        $card = (new TcgCard())
            ->setCardNumber(new CardNumber('SFN/S108-E001'))
            ->setRarity(new Rarity('C'));

        $findId = $card->getFindId();
        self::assertNotNull($findId);
        self::assertSame('SFN/S108-E001 C', $findId->value());

        $card->setCardNumber(new CardNumber('CHANGED'));

        $recomputed = $card->getFindId();
        self::assertNotNull($recomputed);
        self::assertSame('CHANGED C', $recomputed->value());
    }

    public function testGetFindIdRecomputesWhenRarityChanges(): void
    {
        $card = (new TcgCard())
            ->setCardNumber(new CardNumber('SFN/S108-E001'))
            ->setRarity(new Rarity('R'));

        $findId = $card->getFindId();
        self::assertNotNull($findId);
        self::assertSame('SFN/S108-E001 R', $findId->value());

        $card->setRarity(new Rarity('SR'));

        $recomputed = $card->getFindId();
        self::assertNotNull($recomputed);
        self::assertSame('SFN/S108-E001 SR', $recomputed->value());
    }

    public function testGetFindIdIsNullWhenOnlyCardNumberSet(): void
    {
        $card = (new TcgCard())
            ->setCardNumber(new CardNumber('SFN/S108-E001'));

        self::assertNull($card->getFindId());
    }

    public function testGetFindIdIsNullWhenOnlyRaritySet(): void
    {
        $card = (new TcgCard())
            ->setRarity(new Rarity('RR'));

        self::assertNull($card->getFindId());
    }

    public function testGetSetCode(): void
    {
        $card = new TcgCard();

        self::assertNull($card->getSetCode());

        $card->setSetCode('SFN');

        self::assertSame('SFN', $card->getSetCode());
    }

    public function testGetLanguage(): void
    {
        $card = new TcgCard();

        self::assertNull($card->getLanguage());

        $card->setLanguage('ja');

        self::assertSame('ja', $card->getLanguage());
    }

    public function testSetCodeAndLanguageReturnStaticForChaining(): void
    {
        $card = new TcgCard();

        $result = $card->setSetCode('SFN');
        self::assertSame($card, $result);

        $result = $card->setLanguage('ja');
        self::assertSame($card, $result);
    }

    public function testGetCardNumberReturnsValueObject(): void
    {
        $card = (new TcgCard())
            ->setCardNumber(new CardNumber('SFN/S108-E001'));

        self::assertInstanceOf(CardNumber::class, $card->getCardNumber());
        self::assertSame('SFN/S108-E001', $card->getCardNumber()->value());
    }

    public function testGetRarityReturnsValueObject(): void
    {
        $card = (new TcgCard())
            ->setRarity(new Rarity('SR'));

        self::assertInstanceOf(Rarity::class, $card->getRarity());
        self::assertSame('SR', $card->getRarity()->value());
    }
}
