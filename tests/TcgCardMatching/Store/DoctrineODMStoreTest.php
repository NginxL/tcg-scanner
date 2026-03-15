<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Store;

use App\TcgCardMatching\Store\DoctrineODMStore;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Vector\Vector;

#[CoversClass(DoctrineODMStore::class)]
final class DoctrineODMStoreTest extends TestCase
{
    private DoctrineODMStore $store;

    protected function setUp(): void
    {
        $dm = $this->createStub(DocumentManager::class);
        $this->store = new DoctrineODMStore($dm, 'SomeDocumentClass');
    }

    public function testQueryThrowsRuntimeException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Not implemented');

        $this->store->query(new Vector([0.1, 0.2, 0.3]));
    }
}
