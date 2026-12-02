<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Exception\ImageDownloadFailedException;
use App\TcgCardMatching\Evaluation\SampleSet\CardImageDownloader;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(CardImageDownloader::class)]
final class CardImageDownloaderTest extends TestCase
{
    public function testDownloadsAnHttpsImage(): void
    {
        $png = TestImages::png(40, 56);
        $client = new MockHttpClient(new MockResponse($png, [
            'response_headers' => ['content-type: image/png'],
        ]));

        self::assertSame($png, new CardImageDownloader($client)->download('https://images.example.com/card-a.png'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notHttps(): iterable
    {
        yield 'http' => ['http://images.example.com/card-a.png'];
        yield 'ftp' => ['ftp://images.example.com/card-a.png'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'relative path of the demo' => ['/demo/images/sample.png'];
        yield 'scheme in capitals is still checked' => ['HTTP://images.example.com/card-a.png'];
    }

    #[DataProvider('notHttps')]
    public function testRefusesAnUrlThatIsNotHttpsWithoutARequest(string $url): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('x');
        });

        try {
            new CardImageDownloader($client)->download($url);
            self::fail('The URL must be refused');
        } catch (ImageDownloadFailedException $e) {
            self::assertSame('only https image URLs are downloaded.', $e->getMessage());
        }
        self::assertSame(0, $requests);
    }

    public function testRefusesARedirectToHttp(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(TestImages::png(8, 8), [
            'url' => 'http://images.example.com/moved.png',
        ]));

        $this->expectException(ImageDownloadFailedException::class);
        $this->expectExceptionMessage('redirected to a URL that is not https');

        new CardImageDownloader($client)->download('https://images.example.com/card-a.png');
    }

    public function testRefusesAnImageAboveTheSizeLimit(): void
    {
        $client = new MockHttpClient(new MockResponse(str_repeat('x', CardImageDownloader::MAX_BYTES + 1)));

        $this->expectException(ImageDownloadFailedException::class);
        $this->expectExceptionMessage('larger than 8 MB');

        new CardImageDownloader($client)->download('https://images.example.com/huge.png');
    }

    public function testRefusesAnAnswerThatIsNotAnImage(): void
    {
        $client = new MockHttpClient(new MockResponse('<html>not found</html>'));

        $this->expectException(ImageDownloadFailedException::class);
        $this->expectExceptionMessage('not a JPEG, PNG or WebP image');

        new CardImageDownloader($client)->download('https://images.example.com/card-a.png');
    }

    public function testRefusesAnImageTypeThatIsNotJpegPngOrWebp(): void
    {
        ob_start();
        imagegif(TestImages::image(8, 8));
        $client = new MockHttpClient(new MockResponse((string) ob_get_clean()));

        $this->expectException(ImageDownloadFailedException::class);

        new CardImageDownloader($client)->download('https://images.example.com/card-a.gif');
    }

    public function testTranslatesHttpErrorsAndTransportErrors(): void
    {
        $notFound = new CardImageDownloader(new MockHttpClient(new MockResponse('', [
            'http_code' => 404,
        ])));
        try {
            $notFound->download('https://images.example.com/gone.png');
            self::fail('A 404 must fail');
        } catch (ImageDownloadFailedException $e) {
            self::assertStringContainsString('the request failed', $e->getMessage());
            self::assertInstanceOf(\Throwable::class, $e->getPrevious());
        }

        $broken = new CardImageDownloader(new MockHttpClient(new MockResponse('', [
            'error' => 'connection refused',
        ])));
        $this->expectException(ImageDownloadFailedException::class);
        $broken->download('https://images.example.com/card-a.png');
    }

    public function testDoesNotReachAPrivateNetworkAddress(): void
    {
        // The client the service container gives the downloader (config/services.yaml, app.evaluation_image_client)
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse(TestImages::png(8, 8))));

        $this->expectException(ImageDownloadFailedException::class);

        new CardImageDownloader($client)->download('https://127.0.0.1/card-a.png');
    }

    public function testSendsTimeoutsAndARedirectLimit(): void
    {
        $options = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $given) use (&$options): MockResponse {
            $options = $given;

            return new MockResponse(TestImages::png(8, 8));
        });

        new CardImageDownloader($client)->download('https://images.example.com/card-a.png');

        self::assertSame(10.0, At::of($options, 'timeout'));
        self::assertSame(30.0, At::of($options, 'max_duration'));
        self::assertSame(3, At::of($options, 'max_redirects'));
    }
}
