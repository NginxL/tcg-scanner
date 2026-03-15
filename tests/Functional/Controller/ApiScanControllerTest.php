<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiScanController;
use App\Shared\TcgCard\Dto\CardInfoDto;
use App\Shared\TcgCard\Dto\CardRecognitionDto;
use App\Shared\TcgCard\Dto\MarketContextDto;
use App\Shared\TcgCard\Dto\MetadataDto;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\TcgCardMatching\CardAnalyzerService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[CoversClass(ApiScanController::class)]
final class ApiScanControllerTest extends WebTestCase
{
    private const SCAN_CARD_NUMBER = 'SCAN-001';
    private const SCAN_RARITY = 'C';
    private const UPLOADS_DIR = __DIR__ . '/../../../public/uploads';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Ensure the uploads directory exists (controller writes uploaded files here)
        if (!is_dir(self::UPLOADS_DIR)) {
            mkdir(self::UPLOADS_DIR, 0777, true);
        }
    }

    /**
     * When no image file is included in the POST body, the controller must return 400
     * before touching any external service.
     */
    public function testMissingImageReturnsBadRequest(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/scan');

        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * When CardAnalyzerService returns a DTO whose confidenceCardNumber is below the
     * 0.9 threshold, the controller must return 400 and not persist any card.
     */
    public function testLowConfidenceCardRecognitionReturnsBadRequest(): void
    {
        $dto = $this->makeDto(confidenceCardNumber: 0.5);

        $stub = $this->createStub(CardAnalyzerService::class);
        $stub->method('analyzeImage')->willReturn($dto);

        $client = static::createClient();
        static::getContainer()->set(CardAnalyzerService::class, $stub);

        $client->request('POST', '/api/scan', [], ['image' => $this->createTestJpeg()]);

        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * When TcgCardRepository::create() throws UniqueConstraintViolationException (same card
     * submitted twice), the controller must catch it and return a non-500 response.
     *
     * The repository is mocked to throw the exception directly, isolating the controller's
     * duplicate-guard catch block from unrelated DB constraints in the TcgCard entity.
     */
    public function testDuplicateCardReturnsNoError(): void
    {
        $dto = $this->makeDto(confidenceCardNumber: 0.95);

        $analyzerStub = $this->createStub(CardAnalyzerService::class);
        $analyzerStub->method('analyzeImage')->willReturn($dto);

        // Stub the repository to throw UniqueConstraintViolationException on create(),
        // simulating the DB rejecting a duplicate (card_number, rarity) pair.
        $repoMock = $this->createStub(TcgCardRepository::class);
        $repoMock->method('create')->willThrowException(
            $this->createUniqueConstraintException()
        );

        $client = static::createClient();
        static::getContainer()->set(CardAnalyzerService::class, $analyzerStub);
        static::getContainer()->set(TcgCardRepository::class, $repoMock);

        $client->request('POST', '/api/scan', [], ['image' => $this->createTestJpeg()]);

        $response = $client->getResponse();
        $this->assertNotSame(500, $response->getStatusCode(), 'Duplicate card submission must not return a 500');
    }

    private function makeDto(float $confidenceCardNumber = 0.95): CardRecognitionDto
    {
        return new CardRecognitionDto(
            cardInfo: new CardInfoDto(
                name: 'Scan Test Card',
                setCode: 'SCAN',
                cardNumber: self::SCAN_CARD_NUMBER,
                rarity: self::SCAN_RARITY,
                language: 'de',
            ),
            marketContext: new MarketContextDto(),
            metadata: new MetadataDto(
                confidenceOverall: 0.95,
                confidenceCardNumber: $confidenceCardNumber,
            ),
        );
    }

    private function createTestJpeg(): UploadedFile
    {
        $path = sys_get_temp_dir() . '/tcg_scan_' . uniqid() . '.jpg';
        $img = imagecreatetruecolor(1, 1);
        imagejpeg($img, $path);
        imagedestroy($img);

        return new UploadedFile($path, 'card.jpg', 'image/jpeg', null, true);
    }

    /**
     * Build a UniqueConstraintViolationException without needing a live DB connection.
     * The controller catches it by class — the message content does not matter.
     */
    private function createUniqueConstraintException(): UniqueConstraintViolationException
    {
        $driverException = $this->createStub(\Doctrine\DBAL\Driver\Exception::class);
        return new UniqueConstraintViolationException($driverException, null);
    }
}
