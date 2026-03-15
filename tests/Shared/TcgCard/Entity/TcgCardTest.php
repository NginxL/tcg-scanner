<?php

declare(strict_types=1);

namespace App\Tests\Shared\TcgCard\Entity;

use App\Shared\TcgCard\Entity\TcgCard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TcgCard::class)]
final class TcgCardTest extends TestCase
{
    public function testGetFindIdDerivedFromCardNumberAndRarity(): void
    {
        $card = (new TcgCard())
            ->setCardNumber('SFN/S108-E001')
            ->setRarity('RR');

        $this->assertSame('SFN/S108-E001 RR', $card->getFindId());
    }

    public function testGetFindIdReturnsCachedValueOnSecondCall(): void
    {
        $card = (new TcgCard())
            ->setCardNumber('SFN/S108-E001')
            ->setRarity('C');

        $first = $card->getFindId();
        $card->setCardNumber('CHANGED');

        // findId is cached after first call
        $this->assertSame($first, $card->getFindId());
    }

    public function testSetFindIdOverridesComputed(): void
    {
        $card = (new TcgCard())
            ->setCardNumber('SFN/S108-E001')
            ->setRarity('R')
            ->setFindId('custom-find-id');

        $this->assertSame('custom-find-id', $card->getFindId());
    }

    public function testGetSetCode(): void
    {
        $card = new TcgCard();

        $this->assertNull($card->getSetCode());

        $card->setSetCode('SFN');

        $this->assertSame('SFN', $card->getSetCode());
    }

    public function testGetLanguage(): void
    {
        $card = new TcgCard();

        $this->assertNull($card->getLanguage());

        $card->setLanguage('ja');

        $this->assertSame('ja', $card->getLanguage());
    }

    public function testSetCodeAndLanguageReturnStaticForChaining(): void
    {
        $card = new TcgCard();

        $result = $card->setSetCode('SFN');
        $this->assertSame($card, $result);

        $result = $card->setLanguage('ja');
        $this->assertSame($card, $result);
    }
}
