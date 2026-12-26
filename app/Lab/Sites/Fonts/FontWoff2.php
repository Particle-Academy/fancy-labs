<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Bounded header inspection, not a font sanitizer or a claim of successful browser decoding. */
final class FontWoff2
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public static function inspect(string $bytes): array
    {
        $size = strlen($bytes);
        if ($size < 48 || $size > self::MAX_BYTES || substr($bytes, 0, 4) !== 'wOF2'
            || ! in_array(substr($bytes, 4, 4), ["\x00\x01\x00\x00", 'OTTO'], true)) {
            throw new FontImportRefused('font_file_refused');
        }
        $h = unpack('Nlength/ntables/nreserved/Nsfnt/Ncompressed/nmajor/nminor/NmetaOffset/NmetaLength/NmetaOriginal/NprivOffset/NprivLength', substr($bytes, 8, 40));
        if ($h['length'] !== $size || $h['tables'] < 1 || $h['tables'] > 256 || $h['reserved'] !== 0
            || $h['sfnt'] < 12 + 16 * $h['tables'] || $h['sfnt'] > 64 * 1024 * 1024
            || $h['compressed'] < 1 || $h['compressed'] > $size - 48) {
            throw new FontImportRefused('font_file_refused');
        }
        foreach ([['metaOffset', 'metaLength'], ['privOffset', 'privLength']] as [$offset, $length]) {
            if (($h[$offset] === 0) !== ($h[$length] === 0)
                || ($h[$offset] !== 0 && ($h[$offset] < 48 || $size < $h[$offset] + $h[$length]))) {
                throw new FontImportRefused('font_file_refused');
            }
        }
        if (($h['metaOffset'] === 0) !== ($h['metaOriginal'] === 0) || $h['metaOriginal'] > 64 * 1024 * 1024
            || ($h['metaOffset'] && $h['privOffset'] && $h['metaOffset'] < $h['privOffset'] + $h['privLength'] && $h['privOffset'] < $h['metaOffset'] + $h['metaLength'])) {
            throw new FontImportRefused('font_file_refused');
        }

        return ['bytes' => $size, 'totalSfntSize' => $h['sfnt'], 'tables' => $h['tables']];
    }
}
