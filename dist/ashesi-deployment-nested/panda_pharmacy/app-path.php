<?php

declare(strict_types=1);

/**
 * Ashesi FileZilla layout — nested under /public_html/panda_pharmacy/.
 * public_html/panda_pharmacy/ is the application web root.
 * The private application lives two levels above this file, then into panda-private/app/.
 * dirname(__DIR__, 2) from inside panda_pharmacy/ resolves to the account home (~/).
 * Edit only the sibling directory name if IT uses a different name.
 */
$pandaAppRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app';
$pandaPublicRoot = __DIR__;
$pandaEnvFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . '.env';
