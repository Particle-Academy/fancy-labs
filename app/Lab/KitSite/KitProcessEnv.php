<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

/**
 * The environment every kit host process runs with: a short whitelist of the
 * machine's own variables, everything else UNSET, then the run's values.
 *
 * Why a whitelist and not the lab's environment: Laravel never lets .env
 * override a variable the process already has, so a host started with the
 * lab's (or Genie's) environment would run on THEIR database, mail and keys.
 * Measured 2026-11-10: a scaffold's `php artisan migrate` started from this
 * machine's shell reached Genie's shared Postgres, stopped only because the
 * database name did not exist. The database is therefore forced to the run's
 * own sqlite file in every process, never left to .env.
 */
final class KitProcessEnv
{
    private const KEEP = [
        'PATH', 'PATHEXT', 'SYSTEMROOT', 'SYSTEMDRIVE', 'WINDIR', 'COMSPEC', 'TEMP', 'TMP', 'TMPDIR', 'HOME',
        'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'HOMEDRIVE', 'HOMEPATH', 'PROGRAMDATA', 'PROGRAMFILES',
        'PROGRAMFILES(X86)', 'PROGRAMW6432', 'COMMONPROGRAMFILES', 'NUMBER_OF_PROCESSORS', 'PROCESSOR_ARCHITECTURE',
        'COMPOSER_HOME', 'COMPOSER_CACHE_DIR', 'NPM_CONFIG_CACHE', 'NVM_HOME', 'NVM_SYMLINK', 'LANG', 'TZ',
        // Where Genie keeps the browsers the lab's Playwright launches. A
        // path, not a secret; without it a browser driver started here (pixel,
        // sign) looks in the default cache and finds no Chromium (run 1081).
        'PLAYWRIGHT_BROWSERS_PATH',
    ];

    /**
     * @param  array<string,string>  $values
     * @return array<string,string|false>
     */
    public static function make(string $database, array $values = []): array
    {
        $env = [];
        foreach (array_keys(getenv()) as $name) {
            $env[$name] = in_array(strtoupper((string) $name), self::KEEP, true) ? (string) getenv($name) : false;
        }
        foreach (array_keys($_ENV + $_SERVER) as $name) {
            if (is_string($name) && ! array_key_exists($name, $env) && preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1 && ! in_array($name, self::KEEP, true)) {
                $env[$name] = false;
            }
        }

        return [
            ...$env,
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'LOG_CHANNEL' => 'single',
            'SESSION_DRIVER' => 'file',
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BROADCAST_CONNECTION' => 'null',
            'CAPTCHA_DRIVER' => 'builtin',
            'CAPTCHA_POW' => 'false',
            ...$values,
            // Forced LAST, so nothing above can move them.
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'DB_URL' => '',
            'DB_HOST' => '',
            'DB_PORT' => '',
            'DB_USERNAME' => '',
            'DB_PASSWORD' => '',
        ];
    }
}
