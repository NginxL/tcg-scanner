<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

/**
 * Reads the orientation tag of a JPEG. Phones store a portrait photo as landscape pixels plus this tag; the browser
 * shows (and the scan page captures) the upright picture, GD does not look at the tag, and the php image has no exif
 * extension, so the one tag that matters is read by hand.
 */
final class ExifOrientation
{
    public const int NORMAL = 1;

    private const int TAG = 0x0112;

    /**
     * @return int<1, 8> 1 (upright) when the file has no usable tag
     */
    public static function fromJpeg(string $bytes): int
    {
        $tiff = self::tiffBlock($bytes);
        $value = $tiff === null ? null : self::orientationTag($tiff);

        return $value !== null && $value >= 1 && $value <= 8 ? $value : self::NORMAL;
    }

    /**
     * The value of the orientation tag in the first directory of a TIFF block, null when it is not there.
     */
    private static function orientationTag(string $tiff): ?int
    {
        $little = str_starts_with($tiff, 'II');
        $short = $little ? 'v' : 'n';
        $directory = self::unpack($little ? 'V' : 'N', substr($tiff, 4, 4));
        $entries = self::unpack($short, substr($tiff, $directory, 2));
        for ($i = 0; $i < $entries; ++$i) {
            $entry = substr($tiff, $directory + 2 + $i * 12, 12);
            if (\strlen($entry) === 12 && self::unpack($short, $entry) === self::TAG) {
                return self::unpack($short, substr($entry, 8, 2));
            }
        }

        return null;
    }

    /**
     * The TIFF block of the first Exif segment, null when there is none before the image data.
     */
    private static function tiffBlock(string $bytes): ?string
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return null;
        }
        for ($position = 2; $position + 4 <= \strlen($bytes); $position += 2 + $size) {
            $marker = $bytes[$position + 1];
            $size = self::unpack('n', substr($bytes, $position + 2, 2));
            if ($bytes[$position] !== "\xFF" || $marker === "\xDA" || $size < 2) {
                return null;
            }
            if ($marker === "\xE1" && substr($bytes, $position + 4, 6) === "Exif\0\0") {
                return self::validTiff(substr($bytes, $position + 10, $size - 8));
            }
        }

        return null;
    }

    private static function validTiff(string $tiff): ?string
    {
        return str_starts_with($tiff, 'II') || str_starts_with($tiff, 'MM') ? $tiff : null;
    }

    private static function unpack(string $format, string $data): int
    {
        $values = @unpack($format . 'value', $data);

        return \is_array($values) && \is_int($values['value'] ?? null) ? $values['value'] : 0;
    }
}
