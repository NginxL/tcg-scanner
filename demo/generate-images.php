<?php

declare(strict_types=1);

/**
 * Generates the abstract artwork of the invented demo cards (demo/images/*.png and the game logo).
 *
 * Run it inside the php container (GD is installed there): make demo-images
 * The images are committed; regenerating them is only needed after changing cards.json or this script.
 * The seeder hashes the files at runtime, so regenerated files need no further bookkeeping.
 */

if (! \extension_loaded('gd')) {
    fwrite(\STDERR, "The GD extension is required.\n");
    exit(1);
}

const CARD_WIDTH = 252;
const CARD_HEIGHT = 352;

/**
 * @return array{0: int, 1: int, 2: int}
 */
function hsv(float $hue, float $saturation, float $value): array
{
    $c = $value * $saturation;
    $x = $c * (1 - abs(fmod($hue / 60, 2) - 1));
    $m = $value - $c;
    [$r, $g, $b] = match ((int) floor($hue / 60) % 6) {
        0 => [$c, $x, 0.0],
        1 => [$x, $c, 0.0],
        2 => [0.0, $c, $x],
        3 => [0.0, $x, $c],
        4 => [$x, 0.0, $c],
        default => [$c, 0.0, $x],
    };

    return [(int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255)];
}

function allocate(GdImage $image, array $rgb, int $alpha = 0): int
{
    $color = imagecolorallocatealpha($image, $rgb[0], $rgb[1], $rgb[2], $alpha);
    assert($color !== false);

    return $color;
}

function gradient(GdImage $image, int $width, int $height, array $top, array $bottom): void
{
    for ($y = 0; $y < $height; ++$y) {
        $t = $y / ($height - 1);
        $rgb = [
            (int) round($top[0] + ($bottom[0] - $top[0]) * $t),
            (int) round($top[1] + ($bottom[1] - $top[1]) * $t),
            (int) round($top[2] + ($bottom[2] - $top[2]) * $t),
        ];
        imageline($image, 0, $y, $width, $y, allocate($image, $rgb));
    }
}

/**
 * Built-in GD fonts are tiny: render the text small and enlarge it.
 */
function scaledText(GdImage $image, string $text, int $x, int $y, int $scale): void
{
    $font = 5;
    $width = imagefontwidth($font) * strlen($text);
    $height = imagefontheight($font);
    $small = imagecreatetruecolor($width, $height);
    assert($small instanceof GdImage);
    imagesavealpha($small, true);
    imagealphablending($small, false);
    imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
    imagestring($small, $font, 0, 0, $text, imagecolorallocate($small, 255, 255, 255));
    imagealphablending($image, true);
    imagecopyresized($image, $small, $x, $y, 0, 0, $width * $scale, $height * $scale, $width, $height);
    unset($small);
}

function save(GdImage $image, string $path): void
{
    imagetruecolortopalette($image, false, 96);
    imagepng($image, $path, 9);
    printf("%s (%d bytes)\n", $path, filesize($path));
}

$spec = json_decode((string) file_get_contents(__DIR__ . '/cards.json'), true, 512, \JSON_THROW_ON_ERROR);
$cards = $spec['cards'];

foreach ($cards as $index => $card) {
    mt_srand(7000 + $index);
    $hue = fmod($index * 31.0 + 12.0, 360.0);

    $image = imagecreatetruecolor(CARD_WIDTH, CARD_HEIGHT);
    assert($image instanceof GdImage);
    gradient($image, CARD_WIDTH, CARD_HEIGHT, hsv($hue, 0.55, 0.95), hsv(fmod($hue + 50.0, 360.0), 0.8, 0.35));
    imagealphablending($image, true);

    // Artwork window with abstract shapes.
    $windowTop = 44;
    $windowBottom = 250;
    imagefilledrectangle($image, 18, $windowTop, CARD_WIDTH - 19, $windowBottom, allocate($image, hsv($hue, 0.3, 0.2), 20));
    for ($shape = 0; $shape < 7; ++$shape) {
        $color = allocate($image, hsv(fmod($hue + mt_rand(0, 140), 360.0), mt_rand(40, 90) / 100, mt_rand(55, 100) / 100), mt_rand(25, 70));
        $cx = mt_rand(40, CARD_WIDTH - 40);
        $cy = mt_rand($windowTop + 25, $windowBottom - 25);
        $size = mt_rand(24, 80);
        match ($shape % 3) {
            0 => imagefilledellipse($image, $cx, $cy, $size * 2, $size * 2, $color),
            1 => imagefilledpolygon($image, [$cx, $cy - $size, $cx + $size, $cy + $size, $cx - $size, $cy + $size], $color),
            default => imagefilledrectangle($image, $cx - $size, $cy - (int) ($size / 2), $cx + $size, $cy + (int) ($size / 2), $color),
        };
    }

    // Frame, title plate and number plate.
    $white = allocate($image, [255, 255, 255]);
    imagesetthickness($image, 3);
    imagerectangle($image, 4, 4, CARD_WIDTH - 5, CARD_HEIGHT - 5, $white);
    imagesetthickness($image, 1);
    imagerectangle($image, 18, $windowTop, CARD_WIDTH - 19, $windowBottom, $white);

    $plate = allocate($image, [10, 10, 20], 40);
    imagefilledrectangle($image, 18, 12, CARD_WIDTH - 19, 36, $plate);
    imagefilledrectangle($image, 18, 266, CARD_WIDTH - 19, 330, $plate);
    scaledText($image, strtoupper($card['name']), 24, 16, 1);
    scaledText($image, $card['code'], 28, 280, 3);
    scaledText($image, $card['rarity'], CARD_WIDTH - 24 - 9 * strlen($card['rarity']), 16, 1);

    save($image, __DIR__ . '/images/' . $card['image']);
}

// Game logo: concentric rings on a dark background.
$logo = imagecreatetruecolor(240, 120);
assert($logo instanceof GdImage);
gradient($logo, 240, 120, [20, 24, 48], [60, 36, 90]);
for ($ring = 5; $ring >= 1; --$ring) {
    imagefilledellipse($logo, 120, 60, $ring * 22, $ring * 22, allocate($logo, hsv($ring * 50.0, 0.6, 0.9), $ring * 12));
}
imagefilledellipse($logo, 120, 60, 18, 18, allocate($logo, [255, 255, 255]));
save($logo, __DIR__ . '/images/' . $spec['game']['logo']);
