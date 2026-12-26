<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Tests\LabTest;
use Charlotte\Brief\Brief;

/** Approved prose stays verbatim; required content keeps the original lab rubric. */
final class SiteCharlotteBrief
{
    public static function from(LabTest $test): Brief
    {
        $facts = [];
        foreach (mb_str_split($test->brief, 1000) as $i => $text) {
            $facts[] = ['id' => 'source-'.$i, 'kind' => 'other', 'value' => $text, 'required' => false];
        }

        return Brief::fromArray(['summary' => mb_strlen($test->brief) <= 4000 ? $test->brief : $test->title, 'facts' => $facts]);
    }

    public static function origins(LabTest $test): array
    {
        preg_match_all('~https?://[^\s<>"\x27]+~u', $test->brief, $matches);
        $origins = [];
        foreach ($matches[0] as $url) {
            $parts = parse_url($url);
            if (isset($parts['scheme'], $parts['host'])) {
                $origins[] = strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
            }
        }

        return array_values(array_unique($origins));
    }
}
