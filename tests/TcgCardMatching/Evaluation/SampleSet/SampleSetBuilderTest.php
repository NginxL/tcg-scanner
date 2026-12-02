<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\SampleSet;

use App\TcgCardMatching\Evaluation\Exception\SampleSetException;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\Manifest\ManifestReader;
use App\TcgCardMatching\Evaluation\Manifest\PhotoInspector;
use App\TcgCardMatching\Evaluation\SampleSet\BackgroundPainter;
use App\TcgCardMatching\Evaluation\SampleSet\CardImageDownloader;
use App\TcgCardMatching\Evaluation\SampleSet\CardPhotoSimulator;
use App\TcgCardMatching\Evaluation\SampleSet\Difficulty;
use App\TcgCardMatching\Evaluation\SampleSet\GlarePainter;
use App\TcgCardMatching\Evaluation\SampleSet\SampleFailure;
use App\TcgCardMatching\Evaluation\SampleSet\SampleManifestWriter;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetBuilder;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetOptions;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetResult;
use App\Tests\Stub\ArrayCardCatalog;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use App\User\Collection\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

#[CoversClass(SampleSetBuilder::class)]
#[CoversClass(SampleManifestWriter::class)]
#[CoversClass(SampleSetOptions::class)]
#[UsesClass(SampleSetResult::class)]
#[UsesClass(SampleFailure::class)]
#[UsesClass(CardImageDownloader::class)]
#[UsesClass(CardPhotoSimulator::class)]
#[UsesClass(BackgroundPainter::class)]
#[UsesClass(GlarePainter::class)]
#[UsesClass(Difficulty::class)]
#[UsesClass(ManifestReader::class)]
#[UsesClass(PhotoInspector::class)]
#[UsesClass(SpreadsheetFormula::class)]
final class SampleSetBuilderTest extends TestCase
{
    private string $directory;

    /**
     * @var list<string> the URLs that were requested
     */
    private array $requested = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/sample-set-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testWritesTheRequestedNumberOfCardsAndPhotosAndAManifest(): void
    {
        $result = $this->builder($this->cards(10))->build($this->directory, new SampleSetOptions(4, 2, 1, Difficulty::Medium));

        self::assertSame(4, $result->cards);
        self::assertSame(8, $result->photos);
        self::assertSame([], $result->failures);
        $manifest = $this->manifest();
        self::assertCount(8, $manifest);
        foreach ($manifest as [$file]) {
            self::assertFileExists($this->directory . '/' . $file);
            $info = getimagesize($this->directory . '/' . $file);
            self::assertIsArray($info);
            self::assertSame(\IMAGETYPE_JPEG, $info[2]);
        }
        self::assertSame(['sample-0001-v1.jpg', 'sample-0001-v2.jpg'], [At::of($manifest, 0)[0], At::of($manifest, 1)[0]]);
        self::assertSame(At::of($manifest, 0)[1], At::of($manifest, 1)[1], 'the variants of one card share the card');
        self::assertCount(4, array_unique(array_column($manifest, 1)), 'four different cards');
        self::assertCount(8 + 1, new \FilesystemIterator($this->directory), 'eight photos and the manifest, nothing else (no downloaded card picture)');
    }

    public function testTheVariantsOfACardAndTheCardsDiffer(): void
    {
        $this->builder($this->cards(3))->build($this->directory, new SampleSetOptions(2, 2, 5, Difficulty::Hard));

        $bytes = array_map(fn (array $row): string => (string) file_get_contents($this->directory . '/' . $row[0]), $this->manifest());
        self::assertCount(4, array_unique($bytes), 'every photo is different');
    }

    public function testTheSameSeedGivesTheSameSetAndAnotherSeedAnotherOne(): void
    {
        $first = $this->directory . '/first';
        $second = $this->directory . '/second';
        $other = $this->directory . '/other';
        $builder = $this->builder($this->cards(30));
        $builder->build($first, new SampleSetOptions(5, 1, 42, Difficulty::Medium));
        $builder->build($second, new SampleSetOptions(5, 1, 42, Difficulty::Medium));
        $builder->build($other, new SampleSetOptions(5, 1, 43, Difficulty::Medium));

        self::assertSame(file_get_contents($first . '/manifest.csv'), file_get_contents($second . '/manifest.csv'));
        self::assertSame(file_get_contents($first . '/sample-0001-v1.jpg'), file_get_contents($second . '/sample-0001-v1.jpg'));
        self::assertNotSame(file_get_contents($first . '/manifest.csv'), file_get_contents($other . '/manifest.csv'));
    }

    public function testPicksRandomCardsNotTheFirstOnes(): void
    {
        $this->builder($this->cards(40))->build($this->directory, new SampleSetOptions(5, 1, 9, Difficulty::Easy));

        $picked = array_column($this->manifest(), 1);
        self::assertNotSame(['SAMPLE/001 SR', 'SAMPLE/002 SR', 'SAMPLE/003 SR', 'SAMPLE/004 SR', 'SAMPLE/005 SR'], $picked);
    }

    /**
     * @return iterable<string, array{MockResponse|null, string|null, string}>
     */
    public static function failures(): iterable
    {
        yield 'not found' => [new MockResponse('', [
            'http_code' => 404,
        ]), null, 'the request failed'];
        yield 'not an image' => [new MockResponse('<html>no image</html>'), null, 'not a JPEG, PNG or WebP image'];
        yield 'timeout' => [new MockResponse('', [
            'error' => 'timeout',
        ]), null, 'the request failed'];
        yield 'plain http' => [null, 'http://images.example.com/plain-http.png', 'only https'];
        yield 'file url' => [null, 'file:///etc/passwd', 'only https'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testSkipsAndReportsACardWhosePictureFailsAndKeepsTheOthers(?MockResponse $answer, ?string $url, string $reason): void
    {
        $cards = [
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 SR' => true,
        ];
        $bad = 'SAMPLE/001 SR';

        $result = $this->builder(
            $cards,
            $answer instanceof MockResponse ? [
                'https://images.example.com/SAMPLE%2F001%20SR.png' => $answer,
            ] : [],
            $url === null ? [] : [
                $bad => $url,
            ],
        )->build($this->directory, new SampleSetOptions(2, 1, 1, Difficulty::Easy));

        self::assertSame(1, $result->cards);
        self::assertSame(1, $result->photos);
        self::assertCount(1, $result->failures);
        self::assertSame($bad, At::of($result->failures, 0)->findId);
        self::assertStringContainsString($reason, At::of($result->failures, 0)->reason);
        self::assertSame(['SAMPLE/002 SR'], array_column($this->manifest(), 1));
    }

    public function testTheNextCardTakesThePlaceOfAFailedOneUntilTheCountIsReached(): void
    {
        $cards = $this->cards(6);
        $answers = [
            'https://images.example.com/SAMPLE%2F001%20SR.png' => new MockResponse('', [
                'http_code' => 404,
            ]),
        ];

        $result = $this->builder($cards, $answers)->build($this->directory, new SampleSetOptions(5, 1, 1, Difficulty::Easy));

        self::assertSame(5, $result->cards, 'five of the six cards work, whichever order they are drawn in');
        self::assertNotContains('SAMPLE/001 SR', array_column($this->manifest(), 1));
    }

    public function testDoesNotRequestNonHttpsUrls(): void
    {
        $cards = [
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 SR' => true,
        ];
        $imageUrls = [
            'SAMPLE/001 SR' => 'http://images.example.com/plain-http.png',
            'SAMPLE/002 SR' => 'https://images.example.com/ok.png',
        ];

        $result = $this->builder($cards, [], $imageUrls)->build($this->directory, new SampleSetOptions(2, 1, 1, Difficulty::Easy));

        self::assertSame(['https://images.example.com/ok.png'], $this->requested);
        self::assertSame(1, $result->cards);
        self::assertSame('SAMPLE/001 SR', At::of($result->failures, 0)->findId);
        self::assertSame('only https image URLs are downloaded.', At::of($result->failures, 0)->reason);
    }

    public function testReportsACardWithoutAnImageUrl(): void
    {
        $result = $this->builder([
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 SR' => true,
        ], [], [
            'SAMPLE/001 SR' => 'https://images.example.com/a.png',
        ], defaultUrls: false)->build($this->directory, new SampleSetOptions(2, 1, 1, Difficulty::Easy));

        self::assertSame(1, $result->cards);
        self::assertSame('SAMPLE/002 SR', At::of($result->failures, 0)->findId);
        self::assertSame('the card has no image URL.', At::of($result->failures, 0)->reason);
    }

    public function testFewerCardsThanAskedGivesAShorterSetWithoutAnError(): void
    {
        $result = $this->builder($this->cards(3))->build($this->directory, new SampleSetOptions(10, 1, 1, Difficulty::Easy));

        self::assertSame(3, $result->cards);
        self::assertCount(3, $this->manifest());
    }

    public function testFailsWhenNoPictureCanBeUsed(): void
    {
        $builder = $this->builder($this->cards(3), [
            'https://images.example.com/SAMPLE%2F001%20SR.png' => new MockResponse('', [
                'http_code' => 500,
            ]),
            'https://images.example.com/SAMPLE%2F002%20SR.png' => new MockResponse('', [
                'http_code' => 500,
            ]),
            'https://images.example.com/SAMPLE%2F003%20SR.png' => new MockResponse('', [
                'http_code' => 500,
            ]),
        ]);

        $this->expectException(SampleSetException::class);
        $this->expectExceptionMessage('No card picture could be turned into a photo (3 failures)');

        $builder->build($this->directory, new SampleSetOptions(2, 1, 1, Difficulty::Easy));
    }

    public function testGivesUpAfterTwentyFailuresInARow(): void
    {
        $cards = $this->cards(60);
        $answers = [];
        foreach (array_keys($cards) as $findId) {
            $answers['https://images.example.com/' . rawurlencode($findId) . '.png'] = new MockResponse('', [
                'http_code' => 503,
            ]);
        }

        try {
            $this->builder($cards, $answers)->build($this->directory, new SampleSetOptions(5, 1, 1, Difficulty::Easy));
            self::fail('Nothing could be downloaded');
        } catch (SampleSetException) {
            self::assertCount(20, $this->requested, 'the image host is taken to be unreachable after twenty cards');
        }
    }

    public function testRefusesAnEmptyCardStoreAndAnUnknownGame(): void
    {
        $empty = $this->builder([
            'SAMPLE/001 SR' => false,
        ]);
        try {
            $empty->build($this->directory, new SampleSetOptions(1, 1, 1, Difficulty::Easy));
            self::fail('No card has an embedding');
        } catch (SampleSetException $e) {
            self::assertStringContainsString('No card with an embedding was found', $e->getMessage());
        }

        $unknownGame = $this->builder($this->cards(2));
        $this->expectException(SampleSetException::class);
        $this->expectExceptionMessage('in the game "No Such Game"');
        $unknownGame->build($this->directory, new SampleSetOptions(1, 1, 1, Difficulty::Easy, 'No Such Game'));
    }

    public function testLimitsTheChoiceToOneGame(): void
    {
        $games = [
            'Game One' => ['SAMPLE/001 SR', 'SAMPLE/002 SR'],
            'Game Two' => ['SAMPLE/003 SR', 'SAMPLE/004 SR'],
        ];

        $this->builder($this->cards(4), [], [], $games)->build($this->directory, new SampleSetOptions(4, 1, 1, Difficulty::Easy, 'Game Two'));

        $picked = array_column($this->manifest(), 1);
        sort($picked);
        self::assertSame(['SAMPLE/003 SR', 'SAMPLE/004 SR'], $picked);
    }

    public function testOnlyCardsWithAnEmbeddingAreChosen(): void
    {
        $cards = $this->cards(3) + [
            'SAMPLE/900 SR' => false,
        ];

        $this->builder($cards)->build($this->directory, new SampleSetOptions(10, 1, 1, Difficulty::Easy));

        self::assertNotContains('SAMPLE/900 SR', array_column($this->manifest(), 1));
    }

    public function testDoesNotReplaceAnExistingSetWithoutForce(): void
    {
        $builder = $this->builder($this->cards(3));
        $builder->build($this->directory, new SampleSetOptions(1, 1, 1, Difficulty::Easy));
        $before = file_get_contents($this->directory . '/manifest.csv');

        try {
            $builder->build($this->directory, new SampleSetOptions(2, 1, 2, Difficulty::Easy));
            self::fail('The existing manifest must be protected');
        } catch (SampleSetException $e) {
            self::assertStringContainsString('already exists; use --force', $e->getMessage());
        }
        self::assertSame($before, file_get_contents($this->directory . '/manifest.csv'));

        $builder->build($this->directory, new SampleSetOptions(2, 1, 2, Difficulty::Easy, null, true));
        self::assertCount(2, $this->manifest());
    }

    public function testTheManifestIsReadBackByTheEvaluationManifestReader(): void
    {
        $cards = [
            'SAMPLE/001 SR' => true,
            '=SAMPLE/002 R' => true,
            'SAMPLE/003 "Q", X' => true,
        ];
        $this->builder($cards)->build($this->directory, new SampleSetOptions(3, 2, 1, Difficulty::Medium));

        $manifest = new ManifestReader(new ArrayCardCatalog($cards), new PhotoInspector())->read($this->directory);

        self::assertSame([], $manifest->problems);
        self::assertCount(6, $manifest->entries);
        $expected = array_keys($cards);
        $found = array_values(array_unique(array_map(static fn (ManifestEntry $e): string => $e->findId, $manifest->entries)));
        sort($expected);
        sort($found);
        self::assertSame($expected, $found);
    }

    public function testReportsProgressForEveryCardThatWasTried(): void
    {
        $seen = [];

        $this->builder([
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 SR' => true,
        ], [
            'https://images.example.com/SAMPLE%2F001%20SR.png' => new MockResponse('', [
                'http_code' => 404,
            ]),
        ])->build(
            $this->directory,
            new SampleSetOptions(2, 1, 1, Difficulty::Easy),
            static function (string $findId, bool $worked) use (&$seen): void {
                $seen[$findId] = $worked;
            },
        );

        self::assertSame([
            'SAMPLE/001 SR' => false,
            'SAMPLE/002 SR' => true,
        ], $seen);
    }

    /**
     * @param array<string, bool> $cards
     * @param array<string, MockResponse|null> $answers URL => answer; a URL that is not listed is served as a picture
     * @param array<string, string> $imageUrls
     * @param array<string, list<string>> $games
     * @param bool $defaultUrls give every card without a listed URL a picture URL of its own
     */
    private function builder(array $cards, array $answers = [], array $imageUrls = [], array $games = [], bool $defaultUrls = true): SampleSetBuilder
    {
        foreach ($defaultUrls ? array_keys($cards) : [] as $findId) {
            $imageUrls[$findId] ??= 'https://images.example.com/' . rawurlencode($findId) . '.png';
        }
        $client = new MockHttpClient(function (string $method, string $url) use ($answers): MockResponse {
            $this->requested[] = $url;

            return $answers[$url] ?? new MockResponse(TestImages::png(500, 700));
        });
        $filesystem = new Filesystem();

        return new SampleSetBuilder(
            new ArrayCardCatalog($cards, $imageUrls, true, $games),
            new CardImageDownloader($client),
            new CardPhotoSimulator(new BackgroundPainter(), new GlarePainter()),
            new SampleManifestWriter(new CsvEncoder(), $filesystem),
            $filesystem,
        );
    }

    /**
     * @return array<string, bool>
     */
    private function cards(int $number): array
    {
        $cards = [];
        for ($i = 1; $i <= $number; ++$i) {
            $cards[\sprintf('SAMPLE/%03d SR', $i)] = true;
        }

        return $cards;
    }

    /**
     * @return list<array{string, string}> [file, find id] of the manifest
     */
    private function manifest(): array
    {
        $rows = [];
        $lines = explode("\r\n", rtrim((string) file_get_contents($this->directory . '/manifest.csv'), "\r\n"));
        self::assertSame('file,find_id', array_shift($lines));
        foreach ($lines as $line) {
            $cells = array_values(array_map(strval(...), str_getcsv($line, ',', '"', '')));
            $rows[] = [At::of($cells, 0), At::of($cells, 1)];
        }

        return $rows;
    }
}
