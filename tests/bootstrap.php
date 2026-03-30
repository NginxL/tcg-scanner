<?php

declare(strict_types=1);

use DG\BypassFinals;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

// Enable mocking of final classes globally for the entire test suite.
// Must be called before any final class is loaded so BypassFinals can patch it.
BypassFinals::enable();

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

if (($_SERVER['APP_DEBUG'] ?? false) !== false) {
    umask(0000);
}
