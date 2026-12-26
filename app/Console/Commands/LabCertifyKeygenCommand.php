<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\LabKeys;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Generate the Ed25519 key `lab:certify` signs with, or ROTATE it.
 *
 * - The SECRET key is written into the lab's `.env` as LAB_CERT_SECRET_KEY,
 *   and nowhere else. It is never printed: a key that has been on a screen or
 *   in a transcript has to be treated as published.
 * - The PUBLIC key is added to `lab-cert-keys.json` (LabKeys), which is
 *   committed. Every verifier pins a copy of it.
 *
 * ## Rotation (--force, .ai/plans/lab-cert-key-rotation.md)
 *
 * With a key already in use, --force refreshes the lab-certificates clone,
 * retires every active key (not_after = now, and the signatures it made frozen
 * in), and adds the new key, valid from now. The old secret is replaced in
 * `.env` in the same write. Every published certificate keeps verifying, and
 * nothing new signed with a retired key ever can, whatever date it claims.
 * Before anything is written, every record that verified under the old list is
 * checked to verify under the new one; if any would not, nothing is written.
 *
 * Under tests, both paths must be under storage/framework/testing: a test once
 * overwrote the real public key through a default path.
 */
final class LabCertifyKeygenCommand extends Command
{
    private const VARIABLE = 'LAB_CERT_SECRET_KEY';

    protected $signature = 'lab:certify-keygen
        {--force : Rotate: replace the key in use (published certificates keep verifying; the old key signs nothing new)}
        {--keys= : The key list to update (default: config lab.certify.keys_path)}';

    protected $description = 'Generate or rotate the lab-certificate signing key: secret into .env, public key into the committed key list.';

    public function handle(): int
    {
        $envPath = $this->laravel->environmentFilePath();
        $keysPath = (string) ($this->option('keys') ?: config('lab.certify.keys_path'));

        if ($this->laravel->runningUnitTests() && ! ($this->underTesting($envPath) && $this->underTesting($keysPath))) {
            $this->error('Under tests, lab:certify-keygen writes only under storage/framework/testing (got .env '.$envPath.', key list '.$keysPath.').');

            return self::FAILURE;
        }

        if (! is_file($envPath)) {
            $this->error("No .env at {$envPath}; the secret key has nowhere safe to go.");

            return self::FAILURE;
        }

        $env = (string) file_get_contents($envPath);
        $pattern = '/^'.self::VARIABLE.'=(.*)$/m';

        if (preg_match($pattern, $env, $m) === 1 && trim($m[1]) !== '' && ! $this->option('force')) {
            $this->error(self::VARIABLE.' is already set. Pass --force to ROTATE it: published certificates keep verifying and the old key signs nothing new.');

            return self::FAILURE;
        }
        unset($m);

        $at = gmdate('Y-m-d\TH:i:s\Z');
        $pair = sodium_crypto_sign_keypair();
        $publicRaw = sodium_crypto_sign_publickey($pair);

        try {
            [$keys, $report] = is_file($keysPath)
                ? $this->rotate(LabKeys::fromFile($keysPath), $publicRaw, $at)
                : [LabKeys::fromDocument(['v' => 1, 'keys' => [['id' => LabKeys::keyId($publicRaw), 'public_key' => base64_encode($publicRaw), 'not_before' => null, 'not_after' => null]]]), []];
        } catch (RuntimeException $e) {
            sodium_memzero($pair);
            $this->error('Nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $line = self::VARIABLE.'='.base64_encode(sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);

        if (preg_match($pattern, $env) === 1) {
            $env = (string) preg_replace_callback($pattern, static fn (): string => $line, $env, 1);
        } else {
            $env = rtrim($env, "\r\n")."\n".$line."\n";
        }
        unset($line);

        // The key list first: a list naming a key whose secret was never
        // written fails loudly at the next certify; the reverse would sign with
        // a key no verifier knows.
        $keys->write($keysPath);
        File::put($envPath, $env);
        unset($env);

        $this->line('');
        $this->line('  Secret key written to '.$envPath.' as '.self::VARIABLE.' (not shown).');
        $this->line('  New key '.LabKeys::keyId($publicRaw).', valid from '.($report === [] ? 'the start' : $at).':');
        $this->line('    '.base64_encode($publicRaw));
        foreach ($report as $id => $frozen) {
            $this->line("  Retired {$id} at {$at}: {$frozen} published record(s) frozen in; it verifies those and nothing else.");
        }
        $this->line('  Key list written to '.$keysPath.'. Commit it; every verifier pins a copy.');
        $this->line('');

        return self::SUCCESS;
    }

    /**
     * @return array{0:LabKeys,1:array<string,int>} the new list, and per retired key how many signatures it froze
     */
    private function rotate(LabKeys $current, string $publicRaw, string $at): array
    {
        // A stale clone would freeze an incomplete list, and the certificates
        // it missed would stop verifying. Refresh, or refuse.
        $dir = CertificatePublisher::fromConfig()->refresh();

        $records = [];
        foreach (glob($dir.'/*/*.json') ?: [] as $file) {
            $record = json_decode((string) file_get_contents($file), true);
            if (is_array($record)) {
                $records[] = $record;
            }
        }

        $verified = array_values(array_filter($records, $current->verifies(...)));
        if ($current->activeId() !== null && $verified === []) {
            throw new RuntimeException("no published record in {$dir} verifies under the current key list, so rotating would freeze nothing. Refusing.");
        }

        $next = $current->rotate($publicRaw, $at, $records);

        foreach ($verified as $record) {
            if (! $next->verifies($record)) {
                throw new RuntimeException('a published record would stop verifying after the rotation ('.($record['package'] ?? '?').' '.($record['version'] ?? $record['kind'] ?? '?').'). Refusing.');
            }
        }

        $report = [];
        $before = array_column($current->summary(), 'not_after', 'id');
        foreach ($next->summary() as $k) {
            if (array_key_exists($k['id'], $before) && $before[$k['id']] === null) {
                $report[$k['id']] = (int) $k['frozen'];
            }
        }

        return [$next, $report];
    }

    private function underTesting(string $path): bool
    {
        $root = str_replace('\\', '/', storage_path('framework/testing')).'/';

        return str_starts_with(str_replace('\\', '/', $path), $root);
    }
}
