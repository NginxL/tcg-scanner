<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Factory\TcgCardFactory;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardAnalyzerInterface;
use App\TcgCardMatching\Exception\DegradedServiceException;
use App\TcgCardMatching\Exception\LowConfidenceException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class ScanCardUseCase
{
    private const float CONFIDENCE_THRESHOLD = 0.9;

    public function __construct(
        private CardAnalyzerInterface $cardAnalyzer,
        private TcgCardFactory $tcgCardFactory,
        private TcgCardRepositoryInterface $tcgCardRepository,
        private EntityManagerInterface $entityManager,
        private string $uploadsDir,
    ) {
    }

    /**
     * @throws DegradedServiceException When AI service is unavailable
     * @throws LowConfidenceException When card number confidence is below threshold
     */
    public function __invoke(UploadedFile $image): ScanResult
    {
        $movedImage = $this->moveUploadedFile($image);

        $analysisResult = $this->cardAnalyzer->analyzeImage(Image::fromFile($movedImage));

        if ($analysisResult->isDegraded()) {
            unlink($movedImage);

            throw new DegradedServiceException($analysisResult->getReason());
        }

        $cardRecognitionDto = $analysisResult->getDto();

        if (! $cardRecognitionDto instanceof \App\Shared\TcgCard\Dto\CardRecognitionDto || $cardRecognitionDto->metadata->confidenceCardNumber < self::CONFIDENCE_THRESHOLD) {
            unlink($movedImage);

            throw new LowConfidenceException('Card number confidence too low');
        }

        try {
            $this->tcgCardRepository->create(
                $this->tcgCardFactory->createTcgCardFromCardRecognitionDto($cardRecognitionDto),
            );
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Card already exists, which is fine
        }

        return new ScanResult(basename($movedImage));
    }

    private function moveUploadedFile(UploadedFile $image): string
    {
        $extension = $image->getClientOriginalExtension();
        $baseName = str_replace('.' . $extension, '', $image->getClientOriginalName());
        $timestamp = new \DateTimeImmutable()->getTimestamp();
        $fileName = $baseName . '_' . $timestamp . '.' . $extension;

        $moved = $image->move($this->uploadsDir, $fileName);

        return $moved->getPathname();
    }
}
