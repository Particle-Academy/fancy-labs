<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\SourceGit;
use App\Support\LocalDeploymentData;
use App\Support\TrackedPrivacyScan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class TrackedDeploymentPrivacyTest extends TestCase
{
    public function test_tracked_files_do_not_contain_locally_denied_values(): void
    {
        $path = (string) config('local_deployment.path');
        if (! is_file($path)) {
            $this->markTestSkipped('Local deployment privacy file is absent; no private denylist was checked.');
        }
        $data = LocalDeploymentData::read($path);
        if (($data['denylist'] ?? []) === []) {
            $this->markTestSkipped('Local deployment denylist is empty; no private values were checked.');
        }
        $source = new SourceGit(base_path());
        $process = new Process($source->command(['ls-files', '-z']), base_path(), $source->environment());
        $process->mustRun();
        $files = array_values(array_filter(explode("\0", $process->getOutput()), static fn (string $p): bool => $p !== ''));
        $this->assertNotEmpty($files);
        $local = str_replace('\\', '/', realpath($path));
        $base = rtrim(str_replace('\\', '/', realpath(base_path())), '/').'/';
        if (str_starts_with(strtolower($local), strtolower($base))) {
            $this->assertNotContains(substr($local, strlen($base)), $files, 'The private local deployment file must never be tracked.');
        }
        $this->assertSame([], TrackedPrivacyScan::inspect(base_path(), $files, $data['denylist']));
    }
}
