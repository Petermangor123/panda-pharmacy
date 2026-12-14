<?php

declare(strict_types=1);

/**
 * Local XAMPP keeps application files next to public/.
 * Ashesi hosting overwrites this file so public_html can load a sibling private directory.
 */
$pandaAppRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app';
$pandaPublicRoot = __DIR__;
$pandaEnvFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
