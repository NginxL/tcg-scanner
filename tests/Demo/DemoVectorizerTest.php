<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\Demo\DemoCard;
use App\Demo\DemoCatalog;
use App\Demo\Exception\UnknownSampleImageException;
use App\Demo\Vectorizer\DemoVectorizer;
use App\TcgCardMatching\ValueObject\RequestedObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Store\Document\VectorDocumentInterface;

#[CoversClass(DemoVectorizer::class)]
#[UsesClass(DemoCatalog::class)]
#[UsesClass(DemoCard::class)]
#[UsesClass(RequestedObject::class)]
#[UsesClass(UnknownSampleImageException::class)]
final class DemoVectorizerTest extends TestCase
{
    private DemoCatalog $catalog;

    private DemoVectorizer $vectorizer;

    protected function setUp(): void
    {
        $this->catalog = new DemoCatalog(__DIR__ . '/../../demo', 'demo');
        $this->vectorizer = new DemoVectorizer($this->catalog);
    }

    public function testReturnsTheStoredVectorOfASampleImage(): void
    {
        foreach ($this->catalog->cards() as $card) {
            $path = $this->catalog->imagePath($card->imageFile);
            self::assertNotNull($path);

            $result = $this->vectorizer->vectorize(RequestedObject::new('', Image::fromFile($path)));

            self::assertInstanceOf(VectorDocumentInterface::class, $result);
            self::assertSame($card->queryVector(), $result->getVector()->getData());
        }
    }

    public function testVectorizesAListOfSampleImages(): void
    {
        $card = $this->catalog->cards()[1] ?? self::fail('The demo catalog has fewer than two cards.');
        $path = $this->catalog->imagePath($card->imageFile);
        self::assertNotNull($path);

        $result = $this->vectorizer->vectorize([RequestedObject::new('', Image::fromFile($path))]);

        self::assertIsArray($result);
        self::assertCount(1, $result);
        self::assertSame([$card->queryVector()], array_map(static fn (VectorDocumentInterface $document): array => $document->getVector()->getData(), $result));
    }

    public function testAnyOtherImageIsNotRecognised(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', true);
        self::assertIsString($png);

        $this->expectException(UnknownSampleImageException::class);

        $this->vectorizer->vectorize(RequestedObject::new('', Image::fromDataUrl('data:image/png;base64,' . base64_encode($png))));
    }

    public function testATextOnlyQueryIsNotRecognised(): void
    {
        $this->expectException(UnknownSampleImageException::class);

        $this->vectorizer->vectorize(RequestedObject::new('Cinder Fox', null));
    }

    public function testPlainTextIsNotVectorized(): void
    {
        $this->expectException(UnknownSampleImageException::class);

        $this->vectorizer->vectorize('Cinder Fox');
    }

    public function testAListOfPlainTextIsNotVectorized(): void
    {
        $this->expectException(UnknownSampleImageException::class);

        $this->vectorizer->vectorize(['Cinder Fox']);
    }
}
