<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\RealSigningFiles;
use Tests\TestCase;

/**
 * No test may write the lab's real `.env` (LAB_CERT_SECRET_KEY) or its committed
 * key files. 2026-11-17: a keygen test run against the old command, which
 * defaulted to base_path, overwrote the real public key with a throwaway one.
 *
 * Two layers: `lab:certify-keygen` refuses, under tests, any path outside
 * storage/framework/testing; and TestCase fails whichever test changes one of
 * the real files (RealSigningFiles), by name and never by content.
 */
final class RealSigningFilesGuardTest extends TestCase
{
    public function test_keygen_under_tests_refuses_the_real_env_and_key_list(): void
    {
        $before = RealSigningFiles::snapshot(base_path());

        // No useEnvironmentPath, the real key list: exactly what bit.
        config(['lab.certify.keys_path' => base_path('lab-cert-keys.json')]);
        $this->assertSame(1, Artisan::call('lab:certify-keygen', ['--force' => true]));
        $this->assertStringContainsString('storage/framework/testing', Artisan::output());

        // A testing .env but the real key list: still refused.
        $dir = storage_path('framework/testing/guard-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        File::put($dir.'/.env', "LAB_CERT_SECRET_KEY=\n");
        $this->app->useEnvironmentPath($dir);
        try {
            $this->assertSame(1, Artisan::call('lab:certify-keygen'));
            $this->assertSame("LAB_CERT_SECRET_KEY=\n", File::get($dir.'/.env'), 'Nothing is written when either path is refused.');
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame([], RealSigningFiles::changed($before, base_path()));
    }

    public function test_the_guard_names_a_changed_file_and_never_its_content(): void
    {
        $root = storage_path('framework/testing/guard-root-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($root);
        try {
            File::put($root.'/.env', "LAB_CERT_SECRET_KEY=c2VjcmV0\n");
            File::put($root.'/lab-cert-keys.json', "{}\n");
            $before = RealSigningFiles::snapshot($root);

            $this->assertSame([], RealSigningFiles::changed($before, $root));
            $this->assertSame('absent', $before['public-key.ed25519']);

            File::put($root.'/.env', "LAB_CERT_SECRET_KEY=b3RoZXI=\n");
            File::put($root.'/public-key.ed25519', "x\n");
            $changed = RealSigningFiles::changed($before, $root);

            $this->assertSame(['.env', 'public-key.ed25519'], $changed);
            $this->assertStringNotContainsString('c2VjcmV0', implode(' ', $changed).json_encode($before));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_real_signing_files_are_watched_from_the_lab_root(): void
    {
        // The instrument points at the files it claims to: the committed key
        // list exists where the snapshot looks, so 'absent' cannot mean "looked
        // in the wrong place".
        $this->assertNotSame('absent', RealSigningFiles::snapshot(base_path())['lab-cert-keys.json']);
        $this->assertSame(realpath(base_path()), realpath(dirname(__DIR__, 2)));
    }
}
