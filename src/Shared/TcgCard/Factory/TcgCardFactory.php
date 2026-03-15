<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Factory;

use App\Shared\TcgCard\Dto\CardRecognitionDto;
use App\Shared\TcgCard\Entity\TcgCard;

final class TcgCardFactory
{
    public function createTcgCardFromCardRecognitionDto(CardRecognitionDto $cardRecognitionDto): TcgCard
    {
        $cardNumber = $cardRecognitionDto->cardInfo->cardNumber;
        $rarity = $cardRecognitionDto->cardInfo->rarity;

        return (new TcgCard())
            ->setCardNumber($cardNumber)
            ->setRarity($rarity)
            ->setFindId($cardNumber . ' ' . $rarity)
            ->setSetCode($cardRecognitionDto->cardInfo->setCode)
            ->setName($cardRecognitionDto->cardInfo->name)
            ->setLanguage($cardRecognitionDto->cardInfo->language)
            ->setPotentialErrors($cardRecognitionDto->metadata->potentialErrors)
            ->setConfidenceCardNumber($cardRecognitionDto->metadata->confidenceCardNumber)
            ->setConfidenceOverall($cardRecognitionDto->metadata->confidenceOverall)
            ->setLlmData(json_decode(json_encode($cardRecognitionDto), true))
        ;
    }
}
