<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Exception\ImageDownloadFailedException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches the picture of one card. Only https, at most three redirects (each of them must stay on https as well),
 * short timeouts, a size limit that is enforced while the body arrives, and the answer must be a JPEG, PNG or WebP
 * image. The client it is given should refuse private network addresses (see the constructor).
 */
final readonly class CardImageDownloader
{
    public const int MAX_BYTES = 8 * 1024 * 1024;

    private const int TIMEOUT_SECONDS = 10;

    private const int MAX_DURATION_SECONDS = 30;

    /**
     * @param HttpClientInterface $client the app.evaluation_image_client service (services.yaml): NoPrivateNetworkHttpClient
     *                                    around the application's client, so that no address of a private network is reached
     */
    public function __construct(
        private HttpClientInterface $client,
    ) {
    }

    /**
     * @return string the image bytes
     */
    public function download(string $url): string
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new ImageDownloadFailedException('only https image URLs are downloaded.');
        }

        try {
            $content = $this->client->request('GET', $url, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::MAX_DURATION_SECONDS,
                'max_redirects' => 3,
                'on_progress' => $this->guard(...),
            ])->getContent();
        } catch (ExceptionInterface $e) {
            throw ImageDownloadFailedException::fromPrevious('the request failed: ' . $e->getMessage(), $e);
        }

        $info = @getimagesizefromstring($content);
        if ($info === false || ! \in_array($info[2], [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP], true)) {
            throw new ImageDownloadFailedException('the answer is not a JPEG, PNG or WebP image.');
        }

        return $content;
    }

    /**
     * Cancels the transfer when it is too large or has been sent to a URL that is not https (a redirect).
     *
     * @param array<string, mixed> $info
     */
    private function guard(int $downloaded, int $expected, array $info): void
    {
        if ($downloaded > self::MAX_BYTES || $expected > self::MAX_BYTES) {
            throw new ImageDownloadFailedException(\sprintf('the image is larger than %d MB.', self::MAX_BYTES / 1024 / 1024));
        }
        $url = $info['url'] ?? null;
        if (\is_string($url) && ! str_starts_with(strtolower($url), 'https://')) {
            throw new ImageDownloadFailedException('the request was redirected to a URL that is not https.');
        }
    }
}
