<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\ApiScanController;
use App\Shared\TcgCard\Dto\CardInfoDto;
use App\Shared\TcgCard\Dto\CardRecognitionDto;
use App\Shared\TcgCard\Dto\MarketContextDto;
use App\Shared\TcgCard\Dto\MetadataDto;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\TcgCardMatching\CardAnalyzerInterface;
use App\TcgCardMatching\CardAnalyzerService;
use App\TcgCardMatching\Dto\AnalysisResult;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[CoversClass(ApiScanController::class)]
final class ApiScanControllerTest extends WebTestCase
{
    private const string SCAN_CARD_NUMBER = 'SCAN-001';

    private const string SCAN_RARITY = 'C';

    private const string TEST_EMAIL = 'scan-test@example.com';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Ensure uploads directory exists inside the container
        $containerUploadsDir = \dirname(__DIR__, 3) . '/public/uploads';
        if (! is_dir($containerUploadsDir)) {
            mkdir($containerUploadsDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->createQuery('DELETE FROM App\User\Entity\User u WHERE u.email = :email')
            ->execute([
                'email' => self::TEST_EMAIL,
            ]);

        parent::tearDown();
    }

    public function testMissingImageReturnsBadRequest(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/scan');

        self::assertResponseStatusCodeSame(400);
    }

    public function testLowConfidenceCardRecognitionReturnsBadRequest(): void
    {
        $dto = $this->makeDto(confidenceCardNumber: 0.5);
        $analysisResult = AnalysisResult::success($dto);

        $stub = self::createStub(CardAnalyzerService::class); // @phpstan-ignore staticMethod.unresolvableReturnType
        $stub->method('analyzeImage')->willReturn($analysisResult); // @phpstan-ignore method.nonObject

        $client = $this->createAuthenticatedClient();
        self::getContainer()->set(CardAnalyzerInterface::class, $stub);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/scan', [], [
            'image' => $this->createTestJpeg(),
        ]);

        self::assertResponseStatusCodeSame(400);
    }

    public function testDuplicateCardReturnsNoError(): void
    {
        $dto = $this->makeDto(confidenceCardNumber: 0.95);
        $analysisResult = AnalysisResult::success($dto);

        $analyzerStub = self::createStub(CardAnalyzerService::class); // @phpstan-ignore staticMethod.unresolvableReturnType
        $analyzerStub->method('analyzeImage')->willReturn($analysisResult); // @phpstan-ignore method.nonObject

        $repoMock = self::createStub(TcgCardRepository::class);
        $repoMock->method('create')->willThrowException(
            $this->createUniqueConstraintException()
        );

        $client = $this->createAuthenticatedClient();
        self::getContainer()->set(CardAnalyzerInterface::class, $analyzerStub);
        self::getContainer()->set(TcgCardRepository::class, $repoMock);

        $client->request(\Symfony\Component\HttpFoundation\Request::METHOD_POST, '/api/scan', [], [
            'image' => $this->createTestJpeg(),
        ]);

        $response = $client->getResponse();
        self::assertNotSame(500, $response->getStatusCode(), 'Duplicate card submission must not return a 500');
    }

    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => self::TEST_EMAIL,
        ]);

        if ($user === null) {
            $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
            \assert($hasher instanceof UserPasswordHasherInterface);
            $user = new User();
            $user->setEmail(new Email(self::TEST_EMAIL));
            $user->setPassword($hasher->hashPassword($user, 'testpassword'));
            $em->persist($user);
            $em->flush();
        }

        $client->loginUser($user);

        return $client;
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
        \assert($img instanceof \GdImage);
        imagejpeg($img, $path);
        imagedestroy($img);

        return new UploadedFile($path, 'card.jpg', 'image/jpeg', null, true);
    }

    private function createUniqueConstraintException(): UniqueConstraintViolationException
    {
        /** @var \Doctrine\DBAL\Driver\Exception&\PHPUnit\Framework\MockObject\Stub */
        $driverException = self::createStub(\Doctrine\DBAL\Driver\Exception::class);

        return new UniqueConstraintViolationException($driverException, null);
    }
}
