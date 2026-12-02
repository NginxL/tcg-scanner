<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\CandidateCache;
use App\TcgCardMatching\Evaluation\EvaluationOptions;
use App\TcgCardMatching\Evaluation\EvaluationOptionsFactory;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\ChainRerankerFactory;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use App\Tests\Stub\ScriptedReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(EvaluationOptionsFactory::class)]
#[CoversClass(EvaluationOptions::class)]
#[UsesClass(CandidateCache::class)]
#[UsesClass(PhotoOutcome::class)]
#[UsesClass(ChainRerankerFactory::class)]
#[UsesClass(ChainReranker::class)]
#[UsesClass(RerankSettings::class)]
#[UsesClass(SecondOpinion::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(RerankCandidate::class)]
#[UsesClass(InvalidMatchSettingsException::class)]
final class EvaluationOptionsFactoryTest extends TestCase
{
    private string $projectDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/options-factory-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDir);
    }

    public function testTheDefaultIsNoSecondOpinionAndTheCacheFolderInsideTheProject(): void
    {
        $options = $this->factory()->create('none', null);

        self::assertNull($options->secondOpinion);
        self::assertSame($this->projectDir . '/var/evaluation-cache', $options->cache?->directory());
        self::assertDirectoryExists($this->projectDir . '/var/evaluation-cache');
    }

    public function testTheOptionNamesTheSecondOpinionsWhateverTheEnvironmentSays(): void
    {
        $ocr = new ScriptedReranker(['A'], 'ocr');

        $options = $this->factory($ocr, new RerankSettings('none', false))->create('ocr', $this->projectDir . '/cache');

        $verdict = $options->secondOpinion?->ask('jpeg', [new RerankCandidate('A', 'Sample Card', null, 0.9)], false);
        self::assertSame('A', $verdict?->pickedFindId);
        self::assertFalse($options->secondOpinion->savesPick(), 'MATCH_RERANK_AUTO_SAVE stays that of the environment');
        self::assertSame($this->projectDir . '/cache', $options->cache?->directory());
    }

    public function testPassesTheHookOn(): void
    {
        $called = false;

        $options = $this->factory()->create('none', null, static function () use (&$called): void {
            $called = true;
        });

        self::assertInstanceOf(\Closure::class, $options->onOutcome);
        ($options->onOutcome)(new PhotoOutcome('p1.jpg', 'A', []));
        self::assertTrue($called);
    }

    public function testAnUnknownOrMissingSecondOpinionIsRefusedWithTheOptionName(): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage('--reranker');

        $this->factory()->create('vision', null);
    }

    public function testASecondOpinionThatIsNotInstalledIsRefused(): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage('--reranker names "llm"');

        $this->factory()->create('llm', null);
    }

    public function testACacheFolderThatCannotBeMadeIsRefusedWithTheOptionName(): void
    {
        mkdir($this->projectDir);
        file_put_contents($this->projectDir . '/file', 'x');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--embedding-cache');

        $this->factory()->create('none', $this->projectDir . '/file/cache');
    }

    private function factory(?ScriptedReranker $ocr = null, RerankSettings $settings = new RerankSettings()): EvaluationOptionsFactory
    {
        $available = $ocr instanceof ScriptedReranker ? [
            'ocr' => static fn (): ScriptedReranker => $ocr,
        ] : [];

        return new EvaluationOptionsFactory(new ChainRerankerFactory($settings, new ServiceLocator($available), new NullLogger()), $settings, $this->projectDir);
    }
}
