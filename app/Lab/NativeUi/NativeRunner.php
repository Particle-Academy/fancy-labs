<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class NativeRunner
{
    public const KIND = 'react-native';

    public const REFERENCE = 'react-native-expo-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => [], 'not_tested' => ['real phone', 'TalkBack', 'VoiceOver']];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The native consumer runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid native consumer reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $selected = NativeFixture::selected();
            $device = NativeDeviceProof::fetch($selected['commit']);
            File::ensureDirectoryExists($directory);
            if (file_exists($directory.'/native-device.json')) {
                throw new RuntimeException('Existing native device evidence is preserved.');
            }
            File::put($directory.'/native-device.json', json_encode($device, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $detail += ['run_dir' => $directory, 'device' => $device];
            if ($device['outcome'] !== 'pass') {
                $verdict = $device['outcome'] === 'unknown' ? Verdict::unknown($device['reason']) : Verdict::fail($device['reason']);
            } else {
                $fixture = (new NativeFixture)->prepare($directory.'/fixture');
                $summary = $this->execute($fixture, $directory, $device);
                $judged = NativeChecks::evaluate($summary['capture'], $summary['exits'], $selected['commit']);
                $summary['structural'] = ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail'];
                $used = NativeUsage::collect($summary);
                $verdict = $judged['failures'] === [] ? Verdict::pass('The packed native consumer and both exact-commit device jobs passed.')
                    : Verdict::fail('Native consumer controls failed.', array_column($judged['failures'], 'detail'));
                $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
                unset($detail['structural']);
            }
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The native consumer did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory, array $device): array
    {
        $path = $fixture['dir'];
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/native-result.json') || file_exists($path.'/native-jest.json')) {
            throw new RuntimeException('Existing native execution evidence is preserved.');
        }
        File::put($directory.'/native-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $node = (string) config('lab.lanes.node');
        $exits = ['install' => 0];
        $commands = ['typecheck' => [$node, base_path('node_modules/typescript/bin/tsc'), '--noEmit', '-p', $path.'/tsconfig.json'],
            'android' => [$node, $path.'/node_modules/expo/bin/cli', 'export', '--platform', 'android', '--source-maps', '--max-workers', '1', '--output-dir', 'out-android'],
            'ios' => [$node, $path.'/node_modules/expo/bin/cli', 'export', '--platform', 'ios', '--source-maps', '--max-workers', '1', '--output-dir', 'out-ios'],
            'jest' => [$node, $path.'/node_modules/jest/bin/jest.js', '--runInBand', '--json', '--outputFile', $path.'/native-jest.json']];
        foreach ($commands as $phase => $command) {
            $exits[$phase] = NativeFixture::command($path, $phase, $command);
            if ($exits[$phase] !== 0) {
                throw new RuntimeException('The native consumer '.$phase.' failed; see fixture/'.$phase.'.log.');
            }
        }
        $bundles = [];
        foreach (['android', 'ios'] as $platform) {
            $bundles[$platform] = NativeFixture::bundle($path, $platform, $fixture['modules']);
        }
        $capture = ['device' => $device, 'jest' => self::readJson($path.'/native-jest.json'), 'loaded' => NativeFixture::loaded($path, $fixture['modules'])];
        $summary = ['native_fixture' => $fixture, 'run_dir' => $directory, 'capture' => $capture, 'bundles' => $bundles, 'exits' => $exits];
        File::put($directory.'/native-result.json', json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $summary;
    }

    public static function readJson(string $path): array
    {
        if (! is_file($path) || filesize($path) > NativeFixture::bound('receipt_bytes')) {
            throw new RuntimeException('Native evidence is missing or exceeds its configured receipt bound.');
        }

        return json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
