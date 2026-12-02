<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Query;

use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;
use App\TcgCardMatching\Exception\ImageNotRecognisedExceptionInterface;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\Tests\Stub\FixedVectorizer;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\VectorizerInterface;

#[CoversClass(MatchQueryHandler::class)]
#[UsesClass(MatchQuery::class)]
final class MatchQueryHandlerFailureTest extends TestCase
{
    public function testVectorizerFailureIsLoggedAndThrown(): void
    {
        $cause = new \RuntimeException('Voyage rejected the key');
        $vectorizer = self::createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willThrowException($cause);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $handler = new MatchQueryHandler($vectorizer, self::createStub(DocumentManager::class), $logger, self::createStub(RecognitionBudgetInterface::class), new MatchPolicy());

        try {
            $handler(new MatchQuery(null, null));
            self::fail('The handler must not swallow the failure');
        } catch (VectorizationFailedException $e) {
            self::assertSame($cause, $e->getPrevious());
        }
    }

    public function testUnrecognisedImageGivesAnEmptyResultWithoutError(): void
    {
        $vectorizer = self::createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willThrowException(new class('unknown') extends \RuntimeException implements ImageNotRecognisedExceptionInterface {
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $result = new MatchQueryHandler($vectorizer, self::createStub(DocumentManager::class), $logger, self::createStub(RecognitionBudgetInterface::class), new MatchPolicy())(new MatchQuery(null, null));

        self::assertSame([], $result);
    }

    public function testVectorSearchFailureIsLoggedAndThrown(): void
    {
        $cause = new \RuntimeException('MongoDB is down');
        $dm = self::createStub(DocumentManager::class);
        $dm->method('getRepository')->willThrowException($cause);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $handler = new MatchQueryHandler(new FixedVectorizer(), $dm, $logger, self::createStub(RecognitionBudgetInterface::class), new MatchPolicy());

        try {
            $handler(new MatchQuery(null, null));
            self::fail('The handler must not swallow the failure');
        } catch (VectorSearchFailedException $e) {
            self::assertSame($cause, $e->getPrevious());
        }
    }

    public function testOneUnitOfTheBudgetIsTakenBeforeTheVectorizerIsCalled(): void
    {
        $calls = [];
        $budget = self::createStub(RecognitionBudgetInterface::class);
        $budget->method('consume')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'budget';
        });
        $vectorizer = self::createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willReturnCallback(static function () use (&$calls): Vector {
            $calls[] = 'vectorizer';

            return new Vector([1.0]);
        });
        $dm = self::createStub(DocumentManager::class);
        $dm->method('getRepository')->willThrowException(new \RuntimeException('stop after the embedding'));

        try {
            new MatchQueryHandler($vectorizer, $dm, self::createStub(LoggerInterface::class), $budget, new MatchPolicy())(new MatchQuery(null, null));
        } catch (VectorSearchFailedException) {
        }

        self::assertSame(['budget', 'vectorizer'], $calls);
    }

    public function testAUsedUpBudgetStopsTheRequestBeforeAnyPaidCall(): void
    {
        $budget = self::createStub(RecognitionBudgetInterface::class);
        $budget->method('consume')->willThrowException(new DailyRecognitionLimitReachedException(new \DateTimeImmutable('+1 hour')));
        $vectorizer = $this->createMock(VectorizerInterface::class);
        $vectorizer->expects(self::never())->method('vectorize');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $handler = new MatchQueryHandler($vectorizer, self::createStub(DocumentManager::class), $logger, $budget, new MatchPolicy());

        $this->expectException(DailyRecognitionLimitReachedException::class);
        $handler(new MatchQuery(null, null));
    }
}
