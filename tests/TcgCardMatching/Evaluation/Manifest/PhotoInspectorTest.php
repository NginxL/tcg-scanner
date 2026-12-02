<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation\Manifest;

use App\TcgCardMatching\Evaluation\Manifest\PhotoInspector;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PhotoInspector::class)]
final class PhotoInspectorTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inspector-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAcceptsJpegAndPng(): void
    {
        file_put_contents($this->directory . '/a.jpg', TestImages::jpeg(40, 30));
        file_put_contents($this->directory . '/b.png', TestImages::png(40, 30));

        self::assertNull(new PhotoInspector()->problem($this->directory . '/a.jpg'));
        self::assertNull(new PhotoInspector()->problem($this->directory . '/b.png'));
    }

    public function testRejectsTextAndOtherImageTypes(): void
    {
        file_put_contents($this->directory . '/a.txt', 'text');
        ob_start();
        imagegif(TestImages::image(10, 10));
        file_put_contents($this->directory . '/a.gif', (string) ob_get_clean());

        self::assertSame('is not an image file', new PhotoInspector()->problem($this->directory . '/a.txt'));
        self::assertSame('is not a JPEG, PNG or WebP image', new PhotoInspector()->problem($this->directory . '/a.gif'));
    }

    public function testRejectsAPhotoThatDoesNotFitIntoTheMemoryLimit(): void
    {
        file_put_contents($this->directory . '/big.png', TestImages::png(2000, 2000));

        $problem = new PhotoInspector(memory_get_usage() + 4 * 1024 * 1024)->problem($this->directory . '/big.png');

        self::assertNotNull($problem);
        self::assertStringContainsString('has 2000 x 2000 pixels', $problem);
        self::assertStringContainsString('memory_limit', $problem);
    }
}
