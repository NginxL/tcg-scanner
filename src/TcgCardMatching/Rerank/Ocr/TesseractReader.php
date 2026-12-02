<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\Ocr\Exception\OcrFailedException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs the tesseract program on one view and returns the text it read. The image goes in through stdin and the text
 * comes out of stdout, so nothing is written to disk. One thread only: the views are read one after the other and a
 * photo has little to parallelise.
 */
final readonly class TesseractReader
{
    /**
     * Exit codes of the shell that starts the program: the program is not executable (126) or not found (127).
     */
    private const array SHELL_CANNOT_RUN = [126, 127];

    public function __construct(
        private string $binary = 'tesseract',
    ) {
    }

    /**
     * @throws OcrFailedException when the program is missing, fails or does not finish within $timeout seconds
     */
    public function read(OcrView $view, float $timeout): string
    {
        $process = new Process(
            [$this->binary, 'stdin', 'stdout', '--psm', (string) $view->pageSegmentationMode, '-l', 'eng'],
            null,
            [
                'OMP_THREAD_LIMIT' => '1',
            ],
            $view->png,
            $timeout,
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw OcrFailedException::timedOut($timeout, $e);
        } catch (ProcessStartFailedException $e) {
            throw OcrFailedException::binaryMissing($this->binary, $e);
        }
        if (\in_array($process->getExitCode(), self::SHELL_CANNOT_RUN, true)) {
            throw OcrFailedException::binaryMissing($this->binary, new \RuntimeException(trim($process->getErrorOutput())));
        }
        if (! $process->isSuccessful()) {
            throw OcrFailedException::exited((int) $process->getExitCode(), $process->getErrorOutput());
        }

        return $process->getOutput();
    }
}
