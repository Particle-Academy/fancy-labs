<?php

declare(strict_types=1);

namespace Tests\Support;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class LabModelCallAudit
{
    public static function providerHosts(string $config): array
    {
        $hosts = [];
        foreach (PhpToken::tokenize(file_get_contents($config)) as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $url = substr($token->text, 1, -1);
                if (preg_match('~^https?://~', $url) === 1 && ($host = parse_url($url, PHP_URL_HOST))) {
                    $hosts[] = self::host($url);
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    public static function providerEnvironment(string $config): array
    {
        $names = [];
        foreach (PhpToken::tokenize(file_get_contents($config)) as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $name = self::literal($token->text);
                if (preg_match('/\A[A-Z][A-Z0-9_]*_(?:URL|API_KEY|ACCESS_TOKEN|CREDENTIALS_PATH)\z/', $name) === 1) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    public static function workspace(string $root): array
    {
        $sources = [];
        foreach (['app', 'routes', 'database', 'config'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1))] = file_get_contents($file->getPathname());
                }
            }
        }
        $sources['bootstrap/app.php'] = file_get_contents($root.'/bootstrap/app.php');

        return self::sources($sources, self::providerHosts($root.'/config/prism.php'), self::providerEnvironment($root.'/config/prism.php'));
    }

    public static function sources(array $sources, array $hosts, array $environment = []): array
    {
        $found = [];
        foreach ($sources as $path => $source) {
            if (! str_starts_with($path, 'app/') && ! str_starts_with($path, 'routes/')
                && ! str_starts_with($path, 'database/') && ! str_starts_with($path, 'config/') && $path !== 'bootstrap/app.php') {
                continue;
            }
            foreach (self::source($source, $hosts, $environment, $path === 'config/prism.php',
                $path === 'app/Lab/Advisor/AdvisorProviderEnvironment.php') as $failure) {
                $found[] = $path.':'.$failure;
            }
        }
        sort($found);

        return $found;
    }

    public static function source(string $source, array $hosts = [], array $environment = [], bool $configuration = false, bool $advisorTransport = false): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source),
            static fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $declaration = $configuration && self::declaresOnlyData($tokens);
        $section = $depth = $namespaceDepth = 0;
        $contexts = $imports = [];
        // Import maps are per namespace block, so one alias cannot conceal an
        // earlier use in another namespace. No PHP source is evaluated.
        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                $section++;
                $end = $i + 1;
                while (isset($tokens[$end]) && ! in_array($tokens[$end]->text, ['{', ';'], true)) {
                    $end++;
                }
                $namespaceDepth = $depth + (($tokens[$end]->text ?? '') === '{' ? 1 : 0);
            }
            $contexts[$i] = $section;
            if ($token->is(T_USE) && $depth === $namespaceDepth && ($tokens[$i + 1]->text ?? '') !== '(') {
                $end = $i + 1;
                while (isset($tokens[$end]) && $tokens[$end]->text !== ';') {
                    $end++;
                }
                foreach (self::imports(array_slice($tokens, $i + 1, $end - $i - 1)) as [$kind, $name, $alias]) {
                    $imports[$section][$kind][strtolower($alias)] = $name;
                }
            }
            if ($token->text === '{') {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            }
        }
        $found = [];
        $strings = [];
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1]->text ?? '';
            $next = $tokens[$i + 1]->text ?? '';
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $value = self::literal($token->text, $token->is(T_CONSTANT_ENCAPSED_STRING));
                $strings[] = [$value, $token->line, $next];
                if (self::sdkAuthority($value)) {
                    $found[] = $token->line.':SDK class string';
                }
            }
            if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                continue;
            }
            $aliases = $imports[$contexts[$i]] ?? [];
            $name = self::resolve($token->text, $aliases['class'] ?? []);
            if (self::sdkAuthority($name)) {
                $found[] = $token->line.':SDK authority '.$name;
            }
            $function = self::resolve($token->text, $aliases['function'] ?? []);
            $freeCall = $next === '(' && ! in_array($previous, ['->', '?->', '::', 'function', 'new'], true);
            if ($freeCall && strcasecmp($function, 'prism') === 0) {
                $found[] = $token->line.':prism helper';
            }
        }
        $transportReads = 0;
        foreach ($strings as [$value, $line, $next]) {
            // Stack metadata legitimately has a "prism" key. A binding value
            // as a value is a binding regardless of the container access path.
            if ($next !== '=>' && in_array(strtolower($value), ['prism', 'prism-manager'], true)) {
                $found[] = $line.':Prism container binding';
            }
            if (! $declaration && in_array(self::host($value), $hosts, true)) {
                $found[] = $line.':HTTP provider origin';
            }
            if (preg_match('/\Aprism\.providers(?:\.|\z)/i', $value) === 1) {
                // Coordinator-approved credential transport: exactly one key,
                // in exactly one file. All SDK/URL/env authority remains forbidden.
                if (! $advisorTransport || $value !== 'prism.providers.anthropic.api_key' || ++$transportReads > 1) {
                    $found[] = $line.':provider configuration';
                }
            }
            if (! $declaration && in_array($value, $environment, true)) {
                $found[] = $line.':provider environment';
            }
        }

        return array_values(array_unique($found));
    }

    private static function sdkAuthority(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));

        return in_array($name, ['prism\\prism\\facades\\prism', 'prism\\prism\\prism', 'prism\\prism\\prismmanager'], true)
            || preg_match('/\Aprism\\\\prism\\\\.+\\\\pendingrequest\z/', $name) === 1
            || $name === 'prism\\prism\\providers' || str_starts_with($name, 'prism\\prism\\providers\\');
    }

    /**
     * Only the canonical provider configuration may declare these defaults.
     * Recognise only literal arrays/scalars and env defaults: executable PHP,
     * including other function calls, is still audited in every config path.
     */
    private static function declaresOnlyData(array $tokens): bool
    {
        if (($tokens[1]->id ?? null) !== T_RETURN) {
            return false;
        }
        foreach ($tokens as $i => $token) {
            if ($token->is([T_OPEN_TAG, T_RETURN, T_ARRAY, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER,
                T_DOUBLE_ARROW, T_INT_CAST, T_BOOL_CAST, T_STRING_CAST, T_DOUBLE_CAST])) {
                continue;
            }
            if ($token->is(T_STRING) && in_array(strtolower($token->text), ['env', 'true', 'false', 'null'], true)) {
                continue;
            }
            if ($token->text === '(' && ! in_array(strtolower($tokens[$i - 1]->text ?? ''), ['env', 'array'], true)) {
                return false;
            }
            if (! in_array($token->text, ['[', ']', '(', ')', ',', ';', '-', '+'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function resolve(string $name, array $aliases): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $parts = explode('\\', $name);
        $prefix = $aliases[strtolower($parts[0])] ?? null;
        if ($prefix !== null) {
            array_shift($parts);

            return $prefix.($parts === [] ? '' : '\\'.implode('\\', $parts));
        }

        return $name;
    }

    /** @return list<array{string,string,string}> */
    private static function imports(array $tokens): array
    {
        $out = [];
        $kind = 'class';
        if (($tokens[0]->id ?? null) === T_FUNCTION) {
            $kind = 'function';
            array_shift($tokens);
        } elseif (($tokens[0]->id ?? null) === T_CONST) {
            return [];
        }
        $prefix = $name = $alias = '';
        $as = false;
        $commit = static function () use (&$out, &$prefix, &$name, &$alias, &$as, &$kind): void {
            if ($name !== '') {
                $full = ltrim($prefix.$name, '\\');
                $parts = explode('\\', $full);
                $out[] = [$kind, $full, $alias !== '' ? $alias : end($parts)];
            }
            $name = $alias = '';
            $as = false;
        };
        foreach ($tokens as $token) {
            if ($token->text === '{') {
                $prefix = $name;
                $name = '';
            } elseif ($token->is(T_AS)) {
                $as = true;
            } elseif (in_array($token->text, [',', '}'], true)) {
                $commit();
                if ($token->text === '}') {
                    $prefix = '';
                }
            } elseif ($as) {
                $alias .= $token->text;
            } else {
                $name .= $token->text;
            }
        }
        $commit();

        return $out;
    }

    private static function literal(string $source, bool $quoted = true): string
    {
        $slash = chr(92);

        return str_replace([$slash.$slash, $slash."'", $slash.'"'], [$slash, "'", '"'], $quoted ? substr($source, 1, -1) : $source);
    }

    private static function host(string $value): ?string
    {
        if (! str_contains($value, '://')) {
            $value = 'https://'.$value;
        }
        $host = parse_url($value, PHP_URL_HOST);
        $port = parse_url($value, PHP_URL_PORT);
        if (! is_string($host)) {
            return null;
        }

        return strtolower($host).($port !== null && ! in_array($port, [80, 443], true) ? ':'.$port : '');
    }
}
