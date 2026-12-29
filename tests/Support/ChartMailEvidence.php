<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;

/** Hand-authored geometry and MIME, independent of either package under test. */
final class ChartMailEvidence
{
    public static function write(string $dir): array
    {
        File::ensureDirectoryExists($dir.'/images');
        File::ensureDirectoryExists($dir.'/mail');
        $cases = [];
        foreach (['chart', 'echart', 'gauge', 'arabic', 'pixels', 'points'] as $id) {
            $drawn = in_array($id, ['chart', 'echart'], true);
            $reason = ['gauge' => 'unsupported', 'arabic' => 'text', 'pixels' => 'too_many_pixels', 'points' => 'too_many_points'][$id] ?? null;
            $alt = $id === 'echart' ? 'Orchard targets. Bars and a line. Some values are missing. They are left blank.' : 'Orchard harvest. Some values are missing. They are left blank.';
            $html = '<html><body>'.($drawn ? '<img src="cid:'.$id.'@example.invalid" width="420" height="280" alt="'.$alt.'">' : '')
                .'<table><tr><th>Period</th><th>Harvest</th><th>Target</th></tr>'
                .'<tr><td>Amber</td><td>10</td><td>15</td></tr><tr><td>Birch</td><td>20</td><td>Missing</td></tr>'
                .'<tr><td>Cedar</td><td>Missing</td><td>25</td></tr><tr><td>Dune</td><td>40</td><td>35</td></tr></table></body></html>';
            $mime = "From: sender@example.invalid\r\nTo: reader@example.invalid\r\nMIME-Version: 1.0\r\nContent-Type: multipart/related; boundary=\"chart-boundary\"\r\n\r\n--chart-boundary\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n".quoted_printable_encode($html)."\r\n";
            if ($drawn) {
                $png = self::png();
                File::put($dir.'/images/'.$id.'.png', $png);
                $mime .= "--chart-boundary\r\nContent-Type: image/png\r\nContent-Disposition: inline; filename=chart.png\r\nContent-ID: <{$id}@example.invalid>\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($png), 76, "\r\n");
            }
            $mime .= "--chart-boundary--\r\n";
            $mime = 'X-Chart-Run: '.str_repeat('c', 48)."\r\nX-Chart-Case: ".$id."\r\n".$mime;
            File::put($dir.'/mail/'.$id.'.eml', $mime);
            $cases[$id] = ['drawn' => $drawn, 'reason' => $reason, 'message' => match ($id) {
                'gauge' => 'Unsupported gauge series.', 'arabic' => 'The font cannot draw U+0645.', default => $reason === null ? null : 'Configured limit exceeded.',
            }, 'alt' => $drawn ? $alt : 'Fallback', 'width' => $drawn ? 420 : null, 'height' => $drawn ? 280 : null,
                'worker_pid' => 202, 'operations' => $drawn ? ['FancyCms\\Charts\\ChartImage::render', 'FinePrint\\Render\\Drawing::png'] : ['FancyCms\\Charts\\ChartImage::render']];
        }

        return ['nonce' => str_repeat('c', 48), 'producer_pid' => 101, 'worker_pid' => 202, 'queued' => 6, 'remaining' => 0, 'failed_jobs' => 0, 'cases' => $cases];
    }

    public static function replacePng(string $dir, string $id, string $png): void
    {
        $old = File::get($dir.'/images/'.$id.'.png');
        $mail = File::get($dir.'/mail/'.$id.'.eml');
        $encoded = chunk_split(base64_encode($old), 76, "\r\n");
        if (substr_count($mail, $encoded) !== 1) {
            throw new \LogicException('The authored MIME fixture must contain exactly one PNG body.');
        }
        File::put($dir.'/images/'.$id.'.png', $png);
        File::put($dir.'/mail/'.$id.'.eml', str_replace($encoded, chunk_split(base64_encode($png), 76, "\r\n"), $mail));
    }

    /** A declared fault changes one geometric fact; expected values remain hand-authored. */
    public static function png(?string $fault = null): string
    {
        $image = imagecreatetruecolor($fault === 'dimensions' ? 30 : 840, $fault === 'dimensions' ? 30 : 560);
        imagefill($image, 0, 0, 0xFFFFFF);
        $bars = [[180, $fault === 'bar-height' ? 80 : 40], [340, 80], [$fault === 'slot-position' ? 500 : 660, 160]];
        if ($fault === 'bar-count') {
            $bars[] = [500, 100];
        }
        foreach ($bars as $index => [$x, $height]) {
            $bottom = $fault === 'baseline' && $index === 1 ? 483 : 459;
            imagefilledrectangle($image, $x - 24, $bottom - $height, $x + 24, $bottom, 0xD12B8A);
        }
        // Only Cedar--Dune is connected. Birch is missing, Amber stands alone.
        if ($fault !== 'line-missing') {
            imagefilledellipse($image, 180, 400, 6, 6, 0x168F45);
            imageline($image, 500, $fault === 'line-wrong' ? 300 : 360, 660, 320, 0x168F45);
            imagefilledellipse($image, 660, 320, 14, 14, 0x168F45);
            if ($fault === 'line-gap') {
                imageline($image, 180, 400, 500, 360, 0x168F45);
            } elseif ($fault === 'line-zero') {
                imagesetpixel($image, 340, 459, 0x168F45);
            }
        }
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return $fault === 'decode' ? substr($png, 0, 33) : $png;
    }
}
