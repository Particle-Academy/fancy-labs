<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Lanes\RunDeletion;
use App\Lab\Records\CertificateLedger;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\FindingsRecord;
use App\Lab\Records\KitHostRecord;
use App\Lab\Records\StorageRecord;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The lab's records: what the CLI did that has no lab of its own -- release
 * certificates and exemptions, the golden kit host and installed candidates,
 * the council's CLI-only record -- and the map of every command to its page.
 *
 * Every action here is a GET that reads; nothing on these pages runs, fetches
 * or signs. Certifying, exempting and building stay commands.
 */
final class RecordsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Records/Index', [
            'commands' => array_map(static fn (string $name, array $entry): array => ['command' => $name] + $entry,
                array_keys(CliSurfaces::COMMANDS), CliSurfaces::COMMANDS),
            'artifacts' => array_map(static fn (string $where, array $def): array => [
                'where' => $where, 'root' => $def['root'], 'page' => $def['page'],
                'types' => array_map(static fn (string $t, array $d): array => ['type' => $t, 'label' => $d['label'], 'globs' => $d['globs']], array_keys($def['types']), $def['types']),
            ], array_keys(CliSurfaces::ARTIFACTS), CliSurfaces::ARTIFACTS),
        ]);
    }

    /** Every deleted run, from `lab:run-delete` or the run room (App\Lab\Lanes\RunDeletion). */
    public function deletions(): Response
    {
        return Inertia::render('Records/Deletions', ['deletions' => RunDeletion::audit()]);
    }

    /** What the lab's storage holds, what the next sweep would remove, and every sweep (App\Lab\Gc\LabGc). */
    public function storage(StorageRecord $record): Response
    {
        return Inertia::render('Records/Storage', $record->present());
    }

    public function certificates(CertificateLedger $ledger): Response
    {
        return Inertia::render('Records/Certificates', $ledger->present());
    }

    public function kitHost(KitHostRecord $record): Response
    {
        return Inertia::render('Records/KitHost', $record->present());
    }

    public function buildLog(string $key, KitHostRecord $record): \Illuminate\Http\Response
    {
        return $this->logResponse($record->buildLog($key));
    }

    public function adapterBuildLog(string $key, KitHostRecord $record): \Illuminate\Http\Response
    {
        return $this->logResponse($record->adapterBuildLog($key));
    }

    private function logResponse(?string $path): \Illuminate\Http\Response
    {
        abort_if($path === null, 404);
        // ANSI colour codes from composer and npm, stripped: a log is read here.
        $text = (string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', (string) file_get_contents($path));

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function findings(FindingsRecord $record): Response
    {
        return Inertia::render('SitesFindings', $record->present());
    }
}
