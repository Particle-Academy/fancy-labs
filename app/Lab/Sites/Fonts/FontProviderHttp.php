<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use Illuminate\Http\Client\Factory;
use Throwable;

/** Host-only, closed provider endpoints. No redirects, retries, auth keys or caller-defined hosts. */
final class FontProviderHttp
{
    public const PROFILE = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/133.0.0.0 Safari/537.36';

    private readonly int $deadline;

    public function __construct(private readonly Factory $http, ?int $deadline = null)
    {
        $this->deadline = $deadline ?? hrtime(true) + 120_000_000_000;
    }

    private static function refuse(string $reason = 'font_provider_refused'): never
    {
        throw new FontImportRefused($reason);
    }

    private function remaining(): float
    {
        $seconds = ($this->deadline - hrtime(true)) / 1_000_000_000;
        if ($seconds <= 0) {
            self::refuse('font_import_limit');
        }

        return $seconds;
    }

    public function css(string $family, array $weights, array $styles): string
    {
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._+-]{0,99}\z/D', $family) || trim($family) !== $family
            || ! array_is_list($weights) || count($weights) < 1 || count($weights) > 16
            || ! array_is_list($styles) || count($styles) < 1 || count($styles) > 2) {
            self::refuse();
        }
        foreach ($weights as $weight) {
            if (! is_int($weight) || $weight < 1 || $weight > 1000) {
                self::refuse();
            }
        }
        foreach ($styles as $style) {
            if (! in_array($style, ['normal', 'italic'], true)) {
                self::refuse();
            }
        }
        if (count(array_unique($weights)) !== count($weights) || count(array_unique($styles)) !== count($styles)) {
            self::refuse();
        }
        sort($weights, SORT_NUMERIC);
        $variants = [];
        $italic = in_array('italic', $styles, true);
        if ($italic) {
            foreach (['normal' => 0, 'italic' => 1] as $style => $axis) {
                if (in_array($style, $styles, true)) {
                    foreach ($weights as $weight) {
                        $variants[] = $axis.','.$weight;
                    }
                }
            }
        } else {
            $variants = array_map(strval(...), $weights);
        }
        $query = http_build_query(['family' => $family.($italic ? ':ital,wght@' : ':wght@').implode(';', $variants), 'display' => 'swap'], '', '&', PHP_QUERY_RFC3986);

        return $this->get('https://fonts.googleapis.com/css2?'.$query, GoogleFontCss::MAX_BYTES, ['text/css']);
    }

    public function font(string $url): string
    {
        if (strlen($url) > 2048 || ! preg_match('~\Ahttps://fonts\.gstatic\.com/s/[a-z0-9]+/v[0-9]+/[A-Za-z0-9_-]+\.woff2\z~D', $url)) {
            self::refuse();
        }
        $bytes = $this->get($url, FontWoff2::MAX_BYTES, ['font/woff2', 'application/octet-stream']);
        FontWoff2::inspect($bytes);

        return $bytes;
    }

    private static function revision(string $revision): void
    {
        if (! preg_match('/\A[a-f0-9]{40}\z/D', $revision)) {
            self::refuse();
        }
    }

    private static function directory(string $directory): void
    {
        if (! preg_match('/\Aofl\/[a-z0-9][a-z0-9_-]{0,79}\z/D', $directory)) {
            self::refuse();
        }
    }

    public function metadata(string $revision, string $directory): string
    {
        self::revision($revision);
        self::directory($directory);

        return $this->get('https://raw.githubusercontent.com/google/fonts/'.$revision.'/'.$directory.'/METADATA.pb', 65536, ['text/plain']);
    }

    public function licence(string $revision, string $directory): string
    {
        self::revision($revision);
        self::directory($directory);

        return $this->get('https://raw.githubusercontent.com/google/fonts/'.$revision.'/'.$directory.'/OFL.txt', 65536, ['text/plain']);
    }

    public function reference(): string
    {
        return $this->get('https://api.github.com/repos/google/fonts/git/ref/heads/main', 262144, ['application/json', 'application/vnd.github+json']);
    }

    public function commit(string $revision): string
    {
        self::revision($revision);

        return $this->get('https://api.github.com/repos/google/fonts/git/commits/'.$revision, 262144, ['application/json', 'application/vnd.github+json']);
    }

    public function tree(string $tree): string
    {
        self::revision($tree);

        return $this->get('https://api.github.com/repos/google/fonts/git/trees/'.$tree.'?recursive=1', 16 * 1024 * 1024, ['application/json', 'application/vnd.github+json']);
    }

    private function get(string $url, int $maxBytes, array $mimes): string
    {
        $seconds = min(30.0, $this->remaining());
        try {
            $response = $this->http->withOptions([
                'allow_redirects' => false, 'decode_content' => false, 'stream' => true,
                'read_timeout' => $seconds, 'auth' => null, 'cookies' => false,
            ])->connectTimeout(min(10.0, $seconds))->timeout($seconds)
                ->withHeaders(['User-Agent' => self::PROFILE, 'Accept' => $mimes[0], 'Accept-Encoding' => 'identity'])
                ->get($url);
        } catch (Throwable) {
            self::refuse();
        }
        $body = $response->toPsrResponse()->getBody();
        try {
            $type = strtolower(trim(explode(';', $response->header('Content-Type') ?? '')[0]));
            $encoding = strtolower(trim($response->header('Content-Encoding') ?? ''));
            if ($response->status() !== 200 || ! in_array($type, $mimes, true) || ! in_array($encoding, ['', 'identity'], true)) {
                self::refuse();
            }
            $declared = $response->header('Content-Length');
            if ($declared === '') {
                $declared = null;
            }
            if ($declared !== null && (! preg_match('/\A[0-9]{1,10}\z/D', $declared))) {
                self::refuse();
            }
            if ($declared !== null && (int) $declared > $maxBytes) {
                self::refuse('font_import_limit');
            }
            $bytes = '';
            while (! $body->eof()) {
                $this->remaining();
                $chunk = $body->read(min(65536, $maxBytes + 1 - strlen($bytes)));
                if ($chunk === '' && ! $body->eof()) {
                    self::refuse();
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $maxBytes) {
                    self::refuse('font_import_limit');
                }
            }
            $this->remaining();
            if ($declared !== null && (int) $declared !== strlen($bytes)) {
                self::refuse();
            }

            return $bytes;
        } catch (FontImportRefused $error) {
            throw $error;
        } catch (Throwable) {
            self::refuse();
        } finally {
            $body->close();
        }
    }
}
