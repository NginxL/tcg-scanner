<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\Ocr\OcrView;
use App\TcgCardMatching\Rerank\Ocr\PhotoViews;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhotoViews::class)]
#[UsesClass(OcrView::class)]
final class PhotoViewsTest extends TestCase
{
    public function testGivesTheWholePhotoFirstAndThenEnlargedCropsOfTheLowerPart(): void
    {
        $views = iterator_to_array(new PhotoViews()->of(TestImages::jpeg(400, 600)), false);

        self::assertSame(['whole photo', 'lower half, enlarged', 'lower left, enlarged', 'bottom strip, enlarged'], array_map(static fn (OcrView $v): string => $v->name, $views));
        self::assertSame([[400, 600], [800, 600], [840, 810], [960, 357]], array_map($this->dimensions(...), $views));
        self::assertSame([11, 11, 11, 6], array_map(static fn (OcrView $v): int => $v->pageSegmentationMode, $views));
    }

    public function testViewsArePngsOfTheLowerPartOfThePhoto(): void
    {
        $views = iterator_to_array(new PhotoViews()->of(TestImages::jpeg(400, 600)), false);

        // The marker of the test image is in the top left corner: no crop of the lower part shows it
        $wholePhoto = $views[0] ?? self::fail('no view');
        $lowerHalf = $views[1] ?? self::fail('no second view');
        self::assertSame([75, 75, 75], TestImages::pixel($wholePhoto->png, 10, 10), 'the red marker, as grey');
        self::assertSame([240, 240, 240], TestImages::pixel($lowerHalf->png, 10, 10));
    }

    public function testViewsAreMadeOnDemand(): void
    {
        $generator = new PhotoViews()->of(TestImages::jpeg(400, 600));

        self::assertSame('whole photo', $generator->current()->name);
    }

    public function testAWidePhotoIsScaledDownFirst(): void
    {
        $views = iterator_to_array(new PhotoViews()->of(TestImages::jpeg(3200, 400)), false);

        self::assertSame([1600, 200], $this->dimensions($views[0] ?? self::fail('no view')));
    }

    public function testSomethingThatIsNotAnImageGivesNoView(): void
    {
        self::assertSame([], iterator_to_array(new PhotoViews()->of('not an image'), false));
        self::assertSame([], iterator_to_array(new PhotoViews()->of(''), false));
    }

    /**
     * @return array{int, int}
     */
    private function dimensions(OcrView $view): array
    {
        $info = getimagesizefromstring($view->png);
        self::assertIsArray($info);

        return [$info[0], $info[1]];
    }
}
