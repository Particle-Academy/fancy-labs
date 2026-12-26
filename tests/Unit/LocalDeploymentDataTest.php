<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\LocalDeploymentData;
use App\Support\TrackedPrivacyScan;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LocalDeploymentDataTest extends TestCase
{
    public function test_missing_local_data_is_an_empty_map(): void
    {
        self::assertSame([], LocalDeploymentData::read(sys_get_temp_dir().'/absent-'.bin2hex(random_bytes(8)).'.json'));
    }

    public function test_local_lists_and_invented_addresses_round_trip_without_defaults(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'local-data');
        $data = ['council' => ['agent_addresses' => ['demo-agent' => 'clerk@northstar.example']], 'denylist' => ['private-marker']];
        try {
            file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
            self::assertSame($data, LocalDeploymentData::read($file));
        } finally {
            unlink($file);
        }
    }

    public function test_malformed_or_non_object_local_files_are_refused(): void
    {
        foreach (['{', 'null', '[]', '"text"'] as $raw) {
            $file = tempnam(sys_get_temp_dir(), 'local-data');
            try {
                file_put_contents($file, $raw);
                $error = null;
                try {
                    LocalDeploymentData::read($file);
                } catch (RuntimeException $caught) {
                    $error = $caught;
                }
                self::assertInstanceOf(RuntimeException::class, $error);
                self::assertStringNotContainsString($raw, $error->getMessage());
            } finally {
                unlink($file);
            }
        }
    }

    public function test_privacy_scan_checks_tracked_paths_and_reports_no_private_value(): void
    {
        $dir = sys_get_temp_dir().'/privacy-'.bin2hex(random_bytes(8));
        mkdir($dir);
        try {
            file_put_contents($dir.'/tracked.txt', "safe\nprivate-marker\n");
            file_put_contents($dir.'/local.txt', 'private-marker');
            self::assertSame(['tracked.txt:2'], TrackedPrivacyScan::inspect($dir, ['tracked.txt'], ['private-marker']));
            self::assertSame([], TrackedPrivacyScan::inspect($dir, ['tracked.txt'], ['another-marker']));
        } finally {
            unlink($dir.'/tracked.txt');
            unlink($dir.'/local.txt');
            rmdir($dir);
        }
    }
}
