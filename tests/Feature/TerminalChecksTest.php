<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Terminal\TerminalChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\TerminalParserSamples;

final class TerminalChecksTest extends TestCase
{
    public function test_php_recomputes_parser_growth_and_refuses_a_spawn_despite_a_claimed_pass(): void
    {
        foreach (['quadratic', 'spawn', 'no-canary', 'changed-limit'] as $kind) {
            [$report, $selected, $run] = self::good();
            $report['parser']['claimed_pass'] = true;
            $check = 'parser-no-spawn';
            if ($kind === 'quadratic') {
                foreach ($report['parser']['series'] as $index => &$row) {
                    foreach ($row['samples'] as &$sample) {
                        $sample['user_us'] = [40000, 160000, 640000][$index];
                    }
                    unset($sample);
                }
                unset($row);
                $check = 'parser-growth';
            } elseif ($kind === 'spawn') {
                $report['parser']['no_spawn']['attempts'] = 1;
            } elseif ($kind === 'no-canary') {
                $report['parser']['no_spawn']['canary_denied'] = false;
            } else {
                $report['parser']['limits']['growth_max'] = 1000;
                $check = 'parser-measured';
            }
            $this->assertContains($check, array_column(TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures'], 'check'));
        }
    }

    public function test_a_complete_direct_pty_report_is_checked_independently_of_the_driver_flag(): void
    {
        [$report, $selected, $run] = self::good();
        $this->assertSame([], TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures']);
        $this->assertNotSame([], TerminalChecks::evaluate($report, $selected, 'pty', 3, $run)['failures']);
    }

    public function test_changed_identity_import_only_and_invalid_ranges_refuse_even_with_an_empty_failure_list(): void
    {
        foreach ([
            static function (&$r): void {
                $r['packages']['pty']['commit'] = str_repeat('c', 40);
            },
            static function (&$r): void {
                $r['functions']['pty'] = [];
                $r['executed']['pty'] = 0;
            },
            static function (&$r): void {
                $r['functions']['pty'][0]['sha256'] = str_repeat('0', 64);
            },
            static function (&$r): void {
                $r['functions']['pty'][0]['file'] = '../outside.cjs';
            },
            static function (&$r): void {
                $r['functions']['pty'][0]['end'] = 1;
            },
        ] as $change) {
            [$report, $selected, $run] = self::good();
            $change($report);
            $this->assertNotSame([], TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures']);
        }
    }

    public function test_missing_effect_resize_exit_positive_control_or_cleanup_each_fails(): void
    {
        foreach ([
            static function (&$r): void {
                $r['inprocess']['output'] = 'SUM';
            },
            static function (&$r): void {
                $r['inprocess']['resized']['cols'] = 90;
            },
            static function (&$r): void {
                $r['inprocess']['exit'] = 0;
            },
            static function (&$r): void {
                $r['batch']['ordinaryOutput'] = '';
            },
            static function (&$r): void {
                $r['batch']['refused'] = false;
            },
            static function (&$r): void {
                $r['cleanup']['remainingOwned'] = [2345];
            },
            static function (&$r): void {
                $r['external_model_calls'] = 1;
            },
        ] as $change) {
            [$report, $selected, $run] = self::good();
            $change($report);
            $this->assertNotSame([], TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures']);
        }
    }

    public function test_unknown_or_incomplete_payloads_fail_without_warnings(): void
    {
        [, $selected, $run] = self::good();
        foreach ([[], ['schema' => 'terminal-consumer-v1'], ['packages' => 'bad', 'functions' => 'bad']] as $report) {
            $this->assertNotSame([], TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures']);
        }
    }

    public function test_malformed_parser_rows_refuse_without_nested_type_errors(): void
    {
        foreach ([null, 'invalid', new \stdClass] as $invalid) {
            [$report, $selected, $run] = self::good();
            $report['parser']['series'][0] = $invalid;
            $this->assertContains('parser-measured', array_column(TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures'], 'check'));
        }
    }

    public function test_host_shell_requirements_include_real_cwd_private_startup_and_both_source_files(): void
    {
        [$report, $selected, $run] = self::goodHost();
        $this->assertSame([], TerminalChecks::evaluate($report, $selected, 'host', 0, $run)['failures']);
        foreach ([
            static function (&$r): void {
                $r['shell']['status'] = 'not_run';
            },
            static function (&$r): void {
                $r['shell']['changed_cwd'] = $r['shell']['initial_cwd'];
            },
            static function (&$r): void {
                $r['shell']['startup_files'] = ['/foreign/osc7-profile.ps1'];
            },
            static function (&$r): void {
                $r['functions']['host'][2]['source'] = '../src/unrelated.ts';
            },
            static function (&$r): void {
                $r['shell']['changed_cwd'] = [];
            },
        ] as $change) {
            $bad = $report;
            $change($bad);
            $this->assertNotSame([], TerminalChecks::evaluate($bad, $selected, 'host', 0, $run)['failures']);
        }
    }

    public function test_malformed_nested_output_is_a_failed_check_without_an_array_conversion_warning(): void
    {
        [$report, $selected, $run] = self::good();
        $report['inprocess']['output'] = [];
        $report['batch']['ordinaryOutput'] = [];
        $this->assertNotSame([], TerminalChecks::evaluate($report, $selected, 'pty', 0, $run)['failures']);
    }

    private static function goodHost(): array
    {
        [$report, $selected, $run] = self::good();
        $entry = $selected['pty'];
        $entry['name'] = '@particle-academy/fancy-term-host';
        $report['focus'] = 'host';
        $report['packages'] = ['host' => array_intersect_key($entry, array_flip(['name', 'commit', 'integrity']))];
        $report['executed'] = ['host' => 3];
        $base = $report['functions']['pty'][0];
        $report['functions'] = ['host' => [
            array_replace($base, ['name' => 'cwdHookSpawn', 'source' => '../src/shells.ts']),
            array_replace($base, ['name' => 'writeShim', 'source' => '../src/shells.ts']),
            array_replace($base, ['name' => 'privateTempDir', 'source' => '../src/private-dir.ts']),
        ]];
        $report['reattach'] = ['existing' => true, 'differentClient' => true, 'beforePid' => 1234, 'afterPid' => 1234, 'scrollback' => '7006652', 'exit' => 7];
        $report['shell'] = ['status' => 'passed', 'shell' => 'powershell', 'command_pid' => 9876,
            'temp_root' => $run."/owner's temp", 'initial_cwd' => $run, 'changed_cwd' => $run."/changed directory's name",
            'startup_files' => [$run."/owner's temp/generated/osc7-profile.ps1"], 'exit' => 0];
        $report['cleanup']['pipeClosed'] = true;
        unset($report['batch']);

        return [$report, ['host' => $entry], $run];
    }

    public static function good(): array
    {
        $run = str_replace('\\', '/', sys_get_temp_dir()).'/owned-terminal-check';
        $identity = ['name' => '@particle-academy/fancy-pty', 'commit' => str_repeat('b', 40),
            'integrity' => 'sha512-packed', 'version' => '0.5.1', 'files' => ['dist/index.cjs' => str_repeat('a', 64)]];
        $selected = ['pty' => $identity];
        $report = ['schema' => 'terminal-consumer-v1', 'focus' => 'pty', 'external_model_calls' => 0, 'failures' => [],
            'packages' => ['pty' => array_intersect_key($identity, array_flip(['name', 'commit', 'integrity']))],
            'executed' => ['pty' => 1], 'functions' => ['pty' => [['name' => 'open', 'file' => 'dist/index.cjs',
                'sha256' => str_repeat('a', 64), 'count' => 1, 'start' => 10, 'end' => 40]]],
            'inprocess' => ['tty' => true, 'output' => '7006652', 'initial' => ['cols' => 90, 'rows' => 30],
                'resized' => ['cols' => 110, 'rows' => 40], 'exit' => 7],
            'parser' => TerminalParserSamples::good(),
            'batch' => ['refused' => true, 'ordinaryOutput' => 'ordinary:plain', 'ordinaryExit' => 0],
            'cleanup' => ['started' => [2345], 'remainingOwned' => [], 'pipeClosed' => null]];

        return [$report, $selected, $run];
    }
}
