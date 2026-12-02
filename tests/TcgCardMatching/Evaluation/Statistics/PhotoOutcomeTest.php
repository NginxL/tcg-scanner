<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Statistics;

use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Rerank\RerankVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhotoOutcome::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(RerankVerdict::class)]
final class PhotoOutcomeTest extends TestCase
{
    public function testAPickMovesToTheFrontAndTheOthersKeepTheirOrder(): void
    {
        $outcome = $this->outcome(new RerankVerdict('C', 'ocr'));

        $moved = $outcome->withPickedFirst();

        self::assertSame(['C', 'A', 'B', 'D'], array_map(static fn (ScoredCard $c): string => $c->findId, $moved->candidates));
        self::assertSame([0.88, 0.95, 0.93, 0.80], array_map(static fn (ScoredCard $c): float => $c->score, $moved->candidates));
        self::assertSame('C', $moved->pickedFindId());
        self::assertSame($outcome->secondOpinion, $moved->secondOpinion);
        self::assertSame('p1.jpg', $moved->file);
    }

    public function testAnotherWiseUnchangedOutcomeComesBackWithoutAPickOrWithAPickThatIsNotThere(): void
    {
        foreach ([null, RerankVerdict::undecided('ocr'), new RerankVerdict('Z', 'ocr')] as $verdict) {
            $outcome = $this->outcome($verdict);

            self::assertSame($outcome, $outcome->withPickedFirst());
        }
    }

    public function testAPickChangesWhetherTheBestCandidateIsRight(): void
    {
        $outcome = $this->outcome(new RerankVerdict('C', 'ocr'));

        self::assertFalse($outcome->isHit());
        self::assertTrue($outcome->withPickedFirst()->isHit());
    }

    public function testPickedFindIdIsNullWithoutAPick(): void
    {
        self::assertNull($this->outcome(null)->pickedFindId());
        self::assertNull($this->outcome(RerankVerdict::undecided('ocr'))->pickedFindId());
    }

    private function outcome(?RerankVerdict $verdict): PhotoOutcome
    {
        return new PhotoOutcome('p1.jpg', 'C', [new ScoredCard('A', 0.95), new ScoredCard('B', 0.93), new ScoredCard('C', 0.88), new ScoredCard('D', 0.80)], null, $verdict);
    }
}
