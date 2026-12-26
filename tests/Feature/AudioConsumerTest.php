<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Audio\AudioChecks;
use App\Lab\Audio\AudioPackages;
use App\Lab\Audio\AudioRunner;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CertifiedPackages;
use App\Lab\Certify\LabCertification;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AudioConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_audio_candidate_has_a_script_free_isolated_install_path(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-audio', 'target' => 'fixture', 'runtime' => 'node'], AudioPackages::find('fancy-audio'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-audio', 'repo' => 'fancy-audio'], (new CandidateInstaller)->resolve('fancy-audio'));
        $this->assertSame('writer', CertifiedPackages::find('fancy-audio')['role']);
        $tests = new LabTests;
        $test = $tests->findBySlug(AudioRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, AudioRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(AudioRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'consumer-review', 'Zero-paid generated-audio browser consumer');
        $plan = (new LabCertification)->plan('fancy-audio');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_only_the_named_no_model_wrapper_is_allowed(): void
    {
        $definition = ['lab' => 'sites', 'kind' => AudioRunner::KIND, 'slug' => AudioRunner::REFERENCE];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AudioRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($lane, $definition));
        foreach ([['runtime' => 'node'], ['builder' => 'model'], ['model' => 'provider-model'], ['reference' => 'other']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $definition));
        }
    }

    public function test_loading_the_driver_does_not_require_an_ambient_playwright_dependency(): void
    {
        $file = str_replace('\\', '/', base_path('lanes/audio-consumer/driver.mjs'));
        $file = 'file:///'.ltrim($file, '/');
        $process = new Process([(string) config('lab.lanes.node'), '--input-type=module', '-e', 'await import('.json_encode($file, JSON_THROW_ON_ERROR).');'], base_path());
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    public function test_a_disabled_deadline_refuses_before_starting_a_browser(): void
    {
        $directory = storage_path('framework/testing/audio-deadline-'.bin2hex(random_bytes(5)));
        config(['lab.audio.total_timeout_ms' => 0]);
        try {
            $caught = null;
            try {
                (new AudioRunner)->execute([], $directory);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('bound', $caught->getMessage());
            $this->assertFileDoesNotExist($directory.'/audio-job.json');
        } finally {
            (new SafePaths(dirname($directory)))->delete($directory);
        }
    }

    public function test_an_original_partial_capture_is_preserved(): void
    {
        $directory = storage_path('framework/testing/audio-preserved-'.bin2hex(random_bytes(5)));
        mkdir($directory, recursive: true);
        file_put_contents($directory.'/audio-job.json', 'original');
        try {
            $caught = null;
            try {
                (new AudioRunner)->execute([], $directory);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('preserved', $caught->getMessage());
            $this->assertSame('original', file_get_contents($directory.'/audio-job.json'));
        } finally {
            (new SafePaths(dirname($directory)))->delete($directory);
        }
    }

    public function test_the_original_browser_observations_are_required(): void
    {
        $this->assertSame([], AudioChecks::evaluate(self::good(), 0)['failures']);
        $this->assertNotEmpty(AudioChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(AudioChecks::evaluate(self::good(), 1)['failures']);
    }

    public static function defects(): array
    {
        return [
            'SSR needs window' => [['ssr', 'browser_globals'], ['window']],
            'fallback instead of worklet' => [['worklet', 'mode'], 'main-thread'],
            'worklet never processes' => [['worklet', 'frames'], 0],
            'wrong measured frequency' => [['worklet', 'centroid'], 200],
            'capture never stopped' => [['tracks', 0, 'capturing_after'], true],
            'audio track still live' => [['tracks', 0, 'after', 0, 'state'], 'live'],
            'video track still live' => [['tracks', 0, 'after', 1, 'state'], 'live'],
            'late track still live' => [['tracks', 1, 'after', 0, 'state'], 'live'],
            'wrong tempo' => [['tempo', 0, 'measured'], 120],
            'cycles accepted' => [['graphs', 0, 'constructor_threw'], false],
            'replacement accepted' => [['graphs', 0, 'replacement', 'ok'], true],
            'replacement changes graph' => [['graphs', 0, 'after'], ['version' => 99]],
            'flashing never measured' => [['flash', 'series'], []],
            'wrong band edge' => [['bands', 0, 'frequencies', 0, 'lower'], 80],
            'wrong pitch centre' => [['bands', 0, 'frequencies', 0, 'centre'], 999],
            'frequency readout persists after stop' => [['worklet', 'bands_after'], []],
            'kick onsets dropped' => [['groups', 0, 'low'], []],
            'hat onsets dropped' => [['groups', 1, 'high'], []],
            'diagnostic error' => [['errors'], ['console error']],
            'owned browser remains' => [['cleanup', 'browser_closed'], false],
        ];
    }

    #[DataProvider('defects')]
    public function test_missing_or_wrong_observations_refuse(array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertNotEmpty(AudioChecks::evaluate($capture, 0)['failures']);
    }

    public function test_a_graph_author_cannot_hide_rapid_flashing(): void
    {
        $capture = self::good();
        $capture['flash']['series'] = array_map(static fn ($i) => [$i / 20, $i % 2], range(0, 60));
        $this->assertNotEmpty(AudioChecks::evaluate($capture, 0)['failures']);
    }

    public function test_the_live_frequency_readout_must_contain_the_actual_strongest_tone(): void
    {
        $capture = self::good();
        $capture['worklet']['frequencies'][4]['lower'] = 1200;
        $this->assertNotEmpty(AudioChecks::evaluate($capture, 0)['failures']);
    }

    public static function good(): array
    {
        $graph = ['version' => 1, 'nodes' => [['id' => 'one', 'type' => 'constant', 'value' => 0.5]], 'outputs' => [['name' => 'level', 'from' => 'one']]];
        $times = [0.5, 1.4, 2.5, 3.3, 4.4, 5.5, 6.3, 7.3];
        $tracks = [['id' => 'audio', 'kind' => 'audio', 'state' => 'live'], ['id' => 'video', 'kind' => 'video', 'state' => 'live']];
        $ended = array_map(static fn ($track) => array_replace($track, ['state' => 'ended']), $tracks);
        $bands = [];
        foreach ([3, 8, 16, 32] as $count) {
            foreach ([16000, 48000] as $rate) {
                $top = min(16000, $rate / 2);
                $edges = $count === 3 ? [40, 250, 4000, $top] : array_map(static fn ($i) => 40 * ($top / 40) ** ($i / $count), range(0, $count));
                $frequencies = [];
                for ($i = 0; $i < $count; $i++) {
                    $frequencies[] = ['lower' => $edges[$i], 'upper' => $edges[$i + 1], 'centre' => sqrt($edges[$i] * $edges[$i + 1])];
                }
                $index = intdiv($count, 2);
                $bands[] = ['count' => $count, 'sample_rate' => $rate, 'frequencies' => $frequencies, 'tone' => $frequencies[$index]['centre'], 'dominant' => $index, 'centroid' => 1000, 'brightness' => log(1000 / 20) / log(1000)];
            }
        }

        return ['schema' => 'flabs.audio-consumer.v1', 'errors' => [],
            'ssr' => ['browser_globals' => [], 'imports' => ['core', 'analysis', 'modulate']],
            'worklet' => ['mode' => 'worklet', 'frames' => 40, 'centroid' => 1000, 'rms' => 0.35, 'bands_before' => null, 'bands_after' => null, 'module' => '/dist/worklet.js', 'frequencies' => $bands[3]['frequencies'], 'levels' => [0.01, 0.01, 0.01, 0.01, 0.6, 0.01, 0.01, 0.01]],
            'tracks' => [
                ['case' => 'active', 'before' => $tracks, 'after' => $ended, 'capturing_after' => false],
                ['case' => 'late', 'before' => $tracks, 'after' => $ended, 'capturing_after' => false],
            ],
            'tempo' => array_map(static fn ($bpm) => ['truth' => $bpm, 'measured' => $bpm, 'confidence' => 0.99, 'frames' => 1875, 'options' => []], [60, 90, 120, 128, 140, 174]),
            'graphs' => array_map(static fn ($label) => ['case' => $label, 'constructor_threw' => true, 'replacement' => ['ok' => false, 'errors' => [['path' => 'nodes', 'message' => 'invalid']]], 'before' => $graph, 'after' => $graph], ['cycle', 'nodes', 'outputs', 'inputs', 'lfo', 'unknown']),
            'flash' => ['forced' => ['brightness'], 'graph_flashing' => false, 'series' => array_map(static fn ($i) => [$i / 2.5, $i % 2], range(0, 16))],
            'bands' => $bands,
            'groups' => [
                ['kind' => 'kick', 'truth' => $times, 'low' => $times, 'mid' => $times, 'high' => []],
                ['kind' => 'hat', 'truth' => $times, 'low' => [], 'mid' => $times, 'high' => $times],
            ],
            'cleanup' => ['browser_closed' => true, 'server_closed' => true],
        ];
    }
}
