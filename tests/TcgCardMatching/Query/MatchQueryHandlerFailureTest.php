<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Query;

use App\TcgCardMatching\Exception\ImageNotRecognisedExceptionInterface;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\Tests\Stub\FixedVectorizer;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Store\Document\VectorizerInterface;

#[CoversClass(MatchQueryHandler::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(FixedVectorizer::class)]
final class MatchQueryHandlerFailureTest extends TestCase
{
    public function testVectorizerFailureIsLoggedAndThrown(): void
    {
        $cause = new \RuntimeException('Voyage rejected the key');
        $vectorizer = self::createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willThrowException($cause);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $handler = new MatchQueryHandler($vectorizer, self::createStub(DocumentManager::class), $logger);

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

        $result = new MatchQueryHandler($vectorizer, self::createStub(DocumentManager::class), $logger)(new MatchQuery(null, null));

        self::assertTrue($result->rawMatches->isEmpty());
    }

    public function testVectorSearchFailureIsLoggedAndThrown(): void
    {
        $cause = new \RuntimeException('MongoDB is down');
        $dm = self::createStub(DocumentManager::class);
        $dm->method('getRepository')->willThrowException($cause);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $handler = new MatchQueryHandler(new FixedVectorizer(), $dm, $logger);

        try {
            $handler(new MatchQuery(null, null));
            self::fail('The handler must not swallow the failure');
        } catch (VectorSearchFailedException $e) {
            self::assertSame($cause, $e->getPrevious());
        }
    }
}
