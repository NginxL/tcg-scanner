<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\CandidateCache;
use App\TcgCardMatching\Evaluation\Exception\CacheFailedException;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CandidateCache::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(CacheFailedException::class)]
final class CandidateCacheTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/candidate-cache-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testKeepsTheCandidatesOfAPhotoWithTheirScoresAndOrder(): void
    {
        $cache = new CandidateCache($this->directory);

        $cache->put('photo bytes', [new ScoredCard('SAMPLE/001 SR', 0.95), new ScoredCard('SAMPLE/002 R', 1.0), new ScoredCard('SAMPLE/003 R', 0.5)]);

        $cached = $cache->get('photo bytes');
        self::assertEquals([new ScoredCard('SAMPLE/001 SR', 0.95), new ScoredCard('SAMPLE/002 R', 1.0), new ScoredCard('SAMPLE/003 R', 0.5)], $cached);
        self::assertTrue($cache->has('photo bytes'));
        self::assertSame(1.0, $cached[1]->score ?? null, 'a whole number stays a float');
    }

    public function testAnotherPhotoIsNotInTheCache(): void
    {
        $cache = new CandidateCache($this->directory);
        $cache->put('photo bytes', [new ScoredCard('SAMPLE/001 SR', 0.95)]);

        self::assertNull($cache->get('other photo bytes'));
        self::assertFalse($cache->has('other photo bytes'));
    }

    public function testTheFileIsNamedAfterTheSha256OfThePhotoAndHoldsOnlyKeysAndScores(): void
    {
        $cache = new CandidateCache($this->directory . '/');
        $cache->put('photo bytes', [new ScoredCard('SAMPLE/001 SR', 0.95)]);

        $file = $this->directory . '/' . hash('sha256', 'photo bytes') . '.json';
        self::assertFileExists($file);
        self::assertJsonStringEqualsJsonString('{"candidates":[{"findId":"SAMPLE/001 SR","score":0.95}]}', (string) file_get_contents($file));
    }

    public function testAnAnswerWithoutCandidatesIsNotKept(): void
    {
        $cache = new CandidateCache($this->directory);

        $cache->put('photo bytes', []);

        self::assertFalse($cache->has('photo bytes'));
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testACorruptFileIsTakenForAMiss(): void
    {
        $cache = new CandidateCache($this->directory);
        mkdir($this->directory);
        $file = $this->directory . '/' . hash('sha256', 'photo bytes') . '.json';

        foreach (['', 'not json', '{"candidates":"x"}', '{"candidates":[{"findId":1,"score":0.5}]}', '{"candidates":[{"findId":"A"}]}', '{"candidates":[]}'] as $content) {
            file_put_contents($file, $content);
            self::assertNull($cache->get('photo bytes'), $content);
        }
    }

    public function testAFolderThatCannotBeWrittenIsReported(): void
    {
        file_put_contents($this->directory, 'a file where the folder should be');
        $cache = new CandidateCache($this->directory . '/sub');

        $this->expectException(CacheFailedException::class);

        $cache->put('photo bytes', [new ScoredCard('A', 0.9)]);
    }

    public function testKnowsItsFolder(): void
    {
        self::assertSame('/some/folder', new CandidateCache('/some/folder')->directory());
    }
}
