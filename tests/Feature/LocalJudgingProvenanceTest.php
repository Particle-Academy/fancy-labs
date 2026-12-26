<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class LocalJudgingProvenanceTest extends TestCase
{
    public function test_local_judging_provenance_survives_configuration_serialization(): void
    {
        $path = storage_path('framework/testing/local-judging-'.bin2hex(random_bytes(4)).'.json');
        $expected = 'Owner ruling with private reply provenance supplied by the fixture';
        File::put($path, json_encode(['judging' => ['family_rule_decided' => $expected]], JSON_THROW_ON_ERROR));
        $old = [getenv('FLABS_LOCAL_CONFIG'), $_ENV['FLABS_LOCAL_CONFIG'] ?? null, $_SERVER['FLABS_LOCAL_CONFIG'] ?? null];
        putenv('FLABS_LOCAL_CONFIG='.$path);
        $_ENV['FLABS_LOCAL_CONFIG'] = $_SERVER['FLABS_LOCAL_CONFIG'] = $path;
        try {
            $config = require config_path('judging.php');
            $cached = unserialize(serialize($config));
            File::delete($path);
            $this->assertSame($expected, $cached['family_rule']['decided']);
            $this->assertSame(config('judging.family_rule.granularity'), $cached['family_rule']['granularity']);
            $this->assertSame(config('judging.panel_rules'), $cached['panel_rules']);
        } finally {
            $old[0] === false ? putenv('FLABS_LOCAL_CONFIG') : putenv('FLABS_LOCAL_CONFIG='.$old[0]);
            foreach (['_ENV' => $old[1], '_SERVER' => $old[2]] as $name => $value) {
                if ($value === null) {
                    unset($GLOBALS[$name]['FLABS_LOCAL_CONFIG']);
                } else {
                    $GLOBALS[$name]['FLABS_LOCAL_CONFIG'] = $value;
                }
            }
            File::delete($path);
        }
    }
}
