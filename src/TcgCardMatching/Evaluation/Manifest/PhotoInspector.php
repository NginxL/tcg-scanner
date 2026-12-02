<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Manifest;

/**
 * Looks at a photo file without decoding it: is it a JPEG, PNG or WebP image, and will GD be able to hold it in the
 * memory this process may use? Checked before the first paid call, so a photo that cannot be read does not abort a run
 * halfway.
 */
final readonly class PhotoInspector
{
    private const int BYTES_PER_PIXEL = 6; // 4 for the decoded image, the rest for the copy made while it is turned and scaled

    private const array TYPES = [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP];

    /**
     * @param int|null $memoryLimit bytes the decoded photo must fit into (default: the PHP memory_limit; for tests)
     */
    public function __construct(
        private ?int $memoryLimit = null,
    ) {
    }

    /**
     * @return string|null what is wrong with the photo, null when it is fine
     */
    public function problem(string $path): ?string
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return 'is not an image file';
        }
        if (! \in_array($info[2], self::TYPES, true)) {
            return 'is not a JPEG, PNG or WebP image';
        }
        $needed = $info[0] * $info[1] * self::BYTES_PER_PIXEL;
        $available = $this->availableMemory();
        if ($needed > $available) {
            return \sprintf('has %d x %d pixels, which needs about %d MB of memory (%d MB left); scale it down or run php with a higher memory_limit', $info[0], $info[1], intdiv($needed, 1024 * 1024), intdiv($available, 1024 * 1024));
        }

        return null;
    }

    private function availableMemory(): int
    {
        $limit = $this->memoryLimit ?? ini_parse_quantity(ini_get('memory_limit'));

        return $limit < 0 ? \PHP_INT_MAX : max(0, $limit - memory_get_usage());
    }
}
