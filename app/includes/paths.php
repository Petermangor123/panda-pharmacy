<?php

declare(strict_types=1);

/**
 * Resolve the private application root and the public web root.
 * Local XAMPP keeps app/ next to public/. Ashesi hosting keeps app/ as a
 * sibling of public_html, with a locator file inside public_html.
 *
 * @return array{app: string, public: string, env: string}
 */
function panda_layout_paths(): array
{
    static $resolved = null;
    if (is_array($resolved)) {
        return $resolved;
    }

    $appRoot = dirname(__DIR__);
    $publicRoot = dirname($appRoot) . DIRECTORY_SEPARATOR . 'public';
    $envFile = dirname($appRoot) . DIRECTORY_SEPARATOR . '.env';

    if (defined('PANDA_APP_ROOT') && is_string(PANDA_APP_ROOT) && PANDA_APP_ROOT !== '') {
        $appRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, PANDA_APP_ROOT), DIRECTORY_SEPARATOR);
    }
    if (defined('PANDA_PUBLIC_ROOT') && is_string(PANDA_PUBLIC_ROOT) && PANDA_PUBLIC_ROOT !== '') {
        $publicRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, PANDA_PUBLIC_ROOT), DIRECTORY_SEPARATOR);
    } elseif (!is_dir($publicRoot)) {
        foreach (['public_html', 'htdocs', 'www'] as $webName) {
            $candidate = dirname($appRoot) . DIRECTORY_SEPARATOR . $webName;
            if (is_dir($candidate)) {
                $publicRoot = $candidate;
                break;
            }
        }
    }
    if (defined('PANDA_ENV_FILE') && is_string(PANDA_ENV_FILE) && PANDA_ENV_FILE !== '') {
        $envFile = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, PANDA_ENV_FILE);
    } else {
        $envFile = $appRoot . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envFile)) {
            $envFile = dirname($appRoot) . DIRECTORY_SEPARATOR . '.env';
        }
    }

    $resolved = [
        'app' => $appRoot,
        'public' => $publicRoot,
        'env' => $envFile,
    ];

    return $resolved;
}

function panda_project_root(): string
{
    return dirname(panda_layout_paths()['app']);
}

function panda_app_directory(): string
{
    return panda_layout_paths()['app'];
}

function panda_public_directory(): string
{
    return panda_layout_paths()['public'];
}

function panda_env_file(): string
{
    return panda_layout_paths()['env'];
}

function panda_public_asset_path(string $relative): string
{
    return panda_public_directory()
        . DIRECTORY_SEPARATOR
        . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relative, '/\\'));
}
