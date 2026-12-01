<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\Exception\OutboundRequestBlockedException;
use App\Demo\Http\OutboundRequestBlocker;
use App\Demo\Vectorizer\DemoVectorizer;
use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\TcgCardMatching\Budget\UnlimitedRecognitionBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Boots the kernel of the demo environment (no database is touched) and proves that nothing can leave the container.
 */
#[CoversClass(OutboundRequestBlocker::class)]
#[CoversClass(OutboundRequestBlockedException::class)]
final class DemoEnvironmentWiringTest extends KernelTestCase
{
    private KernelInterface $demoKernel;

    protected function setUp(): void
    {
        $this->demoKernel = self::bootKernel([
            'environment' => 'demo',
            'debug' => false,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Later tests boot the test environment again.
        self::ensureKernelShutdown();
    }

    public function testTheVoyageVectorizerIsTheDemoVectorizer(): void
    {
        self::assertInstanceOf(DemoVectorizer::class, $this->demoKernel->getContainer()->get('ai.vectorizer.voyage'));
    }

    public function testRecognitionsAreNotCountedAgainstTheDailyBudget(): void
    {
        self::assertInstanceOf(
            UnlimitedRecognitionBudget::class,
            $this->demoKernel->getContainer()->get(RecognitionBudgetInterface::class),
        );
    }

    #[DataProvider('httpClients')]
    public function testEveryOutboundRequestFailsLoudly(string $serviceId): void
    {
        $client = $this->demoKernel->getContainer()->get($serviceId);
        self::assertInstanceOf(HttpClientInterface::class, $client);

        $this->expectException(OutboundRequestBlockedException::class);
        $this->expectExceptionMessage('Outbound HTTP request blocked in demo mode: POST https://api.voyageai.com/v1/embeddings');

        $client->request('POST', 'https://api.voyageai.com/v1/embeddings')->getStatusCode();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function httpClients(): iterable
    {
        yield 'default client' => ['http_client'];
        yield 'voyage client' => ['ai.http_client.voyage'];
    }
}
