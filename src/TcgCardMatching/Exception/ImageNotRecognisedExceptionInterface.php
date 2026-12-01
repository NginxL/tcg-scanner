<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Exception;

/**
 * Marks a vectorizer failure that only means "this image cannot be recognised" (the demo vectorizer knows just the
 * sample cards). It is an expected outcome, not a service failure: the match is empty instead of an error.
 */
interface ImageNotRecognisedExceptionInterface extends \Throwable
{
}
