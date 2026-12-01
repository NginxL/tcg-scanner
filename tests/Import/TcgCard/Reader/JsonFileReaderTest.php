<?php

declare(strict_types=1);

namespace App\Tests\Import\TcgCard\Reader;

use App\Import\Exception\ImportFailedException;
use App\Import\Exception\InvalidCardDataException;
use App\Import\TcgCard\Reader\JsonFileReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonFileReader::class)]
#[UsesClass(ImportFailedException::class)]
#[UsesClass(InvalidCardDataException::class)]
final class JsonFileReaderTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/json-reader-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testReadsAJsonListIntoAnArray(): void
    {
        $path = $this->write('cards.json', '[{"name":"Sample Card A","code":"TS1/001"},{"name":"Sample Card B"}]');

        self::assertSame([
            [
                'name' => 'Sample Card A',
                'code' => 'TS1/001',
            ],
            [
                'name' => 'Sample Card B',
            ],
        ], new JsonFileReader()->read($path));
    }

    public function testAnEmptyJsonListIsValid(): void
    {
        self::assertSame([], new JsonFileReader()->read($this->write('empty.json', '[]')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidContentProvider(): iterable
    {
        yield 'syntax error' => ['[{"name": '];
        yield 'empty file' => [''];
        yield 'plain text' => ['not json'];
        yield 'a string' => ['"Sample Card A"'];
        yield 'a number' => ['42'];
        yield 'null' => ['null'];
    }

    #[DataProvider('invalidContentProvider')]
    public function testContentThatIsNoJsonContainerIsRejected(string $content): void
    {
        $path = $this->write('broken.json', $content);

        $this->expectException(InvalidCardDataException::class);
        $this->expectExceptionMessage('Failed to load data from source: ' . $path);

        new JsonFileReader()->read($path);
    }

    public function testAMissingFileIsReportedAsFailedImport(): void
    {
        $path = $this->directory . '/missing.json';
        // file_get_contents() also raises a PHP warning; keep it away from PHPUnit so the exception is what is asserted
        set_error_handler(static fn (): bool => true);

        try {
            $this->expectException(ImportFailedException::class);
            $this->expectExceptionMessage('Failed to read file: ' . $path);

            new JsonFileReader()->read($path);
        } finally {
            restore_error_handler();
        }
    }

    private function write(string $name, string $content): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }
}
