<?php

declare(strict_types=1);

namespace LabChartMail;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** A bounded reader for the MIME sent by the real local transport, not Mail::fake(). */
final class Mime
{
    public static function inspect(string $raw, ?string $png, ?string $alt, array $settings): array
    {
        if (isset($settings['nonce'])) {
            foreach (['X-Chart-Run' => $settings['nonce'], 'X-Chart-Case' => $settings['case_id']] as $header => $value) {
                if (preg_match_all('/^'.preg_quote($header, '/').':\s*([^\r\n]+)\r?$/mi', $raw, $matches) !== 1 || trim($matches[1][0]) !== $value) {
                    throw new RuntimeException('Sent MIME is missing its exact queued case/run identity.');
                }
            }
        }
        $parts = [];
        self::parts($raw, $parts, $settings);
        $html = array_values(array_filter($parts, static fn (array $p): bool => $p['type'] === 'text/html'));
        $images = array_values(array_filter($parts, static fn (array $p): bool => str_starts_with($p['type'], 'image/')));
        if (count($html) !== 1 || count($images) !== ($png === null ? 0 : 1)) {
            throw new RuntimeException('Sent mail lacks its single HTML body or expected inline PNG part.');
        }
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            $ok = $document->loadHTML('<?xml encoding="UTF-8">'.$html[0]['body'], LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        if (! $ok) {
            throw new RuntimeException('Sent mail HTML cannot be read.');
        }
        $xpath = new DOMXPath($document);
        $rows = [];
        foreach ($xpath->query('//table/tr|//table/tbody/tr|//table/thead/tr') as $row) {
            $cells = [];
            foreach ($xpath->query('./th|./td', $row) as $cell) {
                $cells[] = trim($cell->textContent);
            }
            $rows[] = $cells;
        }
        $expected = [['Period', 'Harvest', 'Target'], ...array_map(static fn (array $row): array => array_map(static fn ($v): string => $v === null ? 'Missing' : (string) $v, $row), Cases::ROWS)];
        if ($rows !== $expected) {
            throw new RuntimeException('Sent mail table differs from the original numbers, including the missing values.');
        }
        $tags = $xpath->query('//img');
        if ($tags->length !== ($png === null ? 0 : 1)) {
            throw new RuntimeException('Fallback mail contains an image or drawn mail lost its image.');
        }
        if ($png !== null) {
            $image = $images[0];
            $tag = $tags->item(0);
            if ($image['type'] !== 'image/png' || $image['body'] !== $png || ! str_starts_with(strtolower($image['headers']['content-disposition'] ?? ''), 'inline')
                || trim($image['headers']['content-id'] ?? '', '<> ') === ''
                || $tag->getAttribute('src') !== 'cid:'.trim($image['headers']['content-id'], '<> ')
                || $tag->getAttribute('alt') !== $alt || $tag->getAttribute('width') !== (string) $settings['width']
                || $tag->getAttribute('height') !== (string) $settings['height']) {
                throw new RuntimeException('Inline PNG bytes, disposition, CID, alt or CSS size differ in the actual sent mail.');
            }
        }

        return ['parts' => count($parts), 'inline_pngs' => count($images), 'table_rows' => count($rows)];
    }

    private static function parts(string $raw, array &$parts, array $settings, int $depth = 0): void
    {
        if ($depth > $settings['mime_depth'] || count($parts) >= $settings['mime_parts'] || strlen($raw) > $settings['max_artifact_bytes']) {
            throw new RuntimeException('MIME exceeds its configured bounds.');
        }
        $sections = preg_split('/\r?\n\r?\n/', $raw, 2);
        if (count($sections) !== 2 || strlen($sections[0]) > $settings['max_header_bytes']) {
            throw new RuntimeException('MIME is missing bounded headers.');
        }
        $headers = [];
        foreach (explode("\n", preg_replace('/\r?\n[ \t]+/', ' ', $sections[0])) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
        }
        $type = strtolower(explode(';', $headers['content-type'] ?? '')[0]);
        if (str_starts_with($type, 'multipart/')) {
            if (preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $headers['content-type'], $match) !== 1) {
                throw new RuntimeException('MIME multipart boundary is missing.');
            }
            $boundary = $match[1] !== '' ? $match[1] : $match[2];
            $chunks = preg_split('/(?:^|\r?\n)--'.preg_quote($boundary, '/').'(--)?\r?\n/', $sections[1]);
            foreach (array_slice($chunks, 1, -1) as $chunk) {
                self::parts($chunk, $parts, $settings, $depth + 1);
            }

            return;
        }
        $body = match (strtolower($headers['content-transfer-encoding'] ?? '')) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $sections[1]), true),
            'quoted-printable' => quoted_printable_decode($sections[1]),
            default => $sections[1],
        };
        if ($body === false) {
            throw new RuntimeException('Invalid base64 MIME body.');
        }
        $parts[] = ['type' => $type, 'headers' => $headers, 'body' => $body];
    }
}
