<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Per-file decode probes use the same CMS and native SDK, with no provider CSS or page scripts. */
final readonly class FontProbe
{
    public const BATCH_SIZE = 8;

    public function __construct(private SiteFontManifest $manifests) {}

    private function faces(string $sha): array
    {
        $unique = [];
        foreach ($this->manifests->asset($sha)['faces'] as $face) {
            $unique[$face['sha256']] ??= $face;
        }

        return array_values($unique);
    }

    public function batchCount(string $sha): int
    {
        return (int) ceil(count($this->faces($sha)) / self::BATCH_SIZE);
    }

    private static function sample(?string $ranges): string
    {
        if ($ranges === null) {
            return 'Font verification 0123456789';
        }
        $text = '';
        $count = 0;
        foreach (explode(',', $ranges) as $range) {
            $pair = explode('-', substr(trim($range), 2));
            $min = hexdec(str_replace('?', '0', $pair[0]));
            $max = hexdec($pair[1] ?? str_replace('?', 'F', $pair[0]));
            for ($code = $min; $code <= $max && $count < 128; $code++) {
                if ($code < 32 || $code > 0x10FFFF || $code >= 0xD800 && $code <= 0xDFFF) {
                    continue;
                }
                $char = mb_chr($code, 'UTF-8');
                if (preg_match('/[\p{Cc}\p{Cf}\p{Z}]/u', $char)) {
                    continue;
                }
                $text .= $char;
                $count++;
            }
            if ($count >= 128) {
                break;
            }
        }
        if ($text === '') {
            throw new FontImportRefused('font_probe_refused');
        }

        return $text;
    }

    public function page(string $sha, int $batch): array
    {
        $faces = $this->faces($sha);
        if ($batch < 0 || $batch >= (int) ceil(count($faces) / self::BATCH_SIZE)) {
            throw new FontImportRefused('font_probe_refused');
        }
        $doc = ['id' => 'font-probe', 'seq' => 0, 'meta' => ['title' => 'Font verification', 'slug' => '/', 'scrollMode' => 'smooth'],
            'theme' => ['font' => []], 'breakpoints' => ['base'], 'nodes' => []];
        $assets = [];
        $required = [];
        foreach (array_slice($faces, $batch * self::BATCH_SIZE, self::BATCH_SIZE) as $index => $face) {
            $family = 'Font probe '.$index;
            $range = $face['weight'];
            $weight = is_int($range) ? $range : min($range[1], max($range[0], 400));
            $text = self::sample($face['unicodeRange'] ?? null);
            unset($face['unicodeRange']);
            // Omit subset filtering in the probe: every supplied binary must actually decode.
            $probeSha = hash('sha256', json_encode(['parent' => $sha, 'family' => $family, 'face' => $face], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $face['src'] = FontProbeUrls::font($sha, $face['sha256']);
            $assets[$family] = ['family' => $family, 'source' => 'bundled', 'manifestSha256' => $probeSha, 'faces' => [$face]];
            $token = 'face'.$index;
            $doc['theme']['font'][$token] = ['family' => $family, 'source' => 'bundled', 'weights' => [$weight], 'styles' => [$face['style']]];
            $id = 'probe-'.$index;
            $doc['nodes'][$id] = ['id' => $id, 'type' => 'text', 'parent' => null, 'order' => chr(65 + $index),
                'props' => ['content' => $text],
                'style' => ['base' => ['fontFamily' => 'var(--cms-font-'.$token.')', 'fontWeight' => $weight, 'fontSize' => ['value' => 20, 'unit' => 'px'], 'lineHeight' => 1.4]]];
            if ($face['style'] === 'italic') {
                $doc['nodes'][$id]['className'] = 'font-probe-italic';
            }
            $required[] = ['family' => 'cms-font-'.$probeSha, 'weight' => $weight, 'style' => $face['style']];
        }

        return ['doc' => $doc, 'assets' => $assets, 'required' => $required];
    }
}
