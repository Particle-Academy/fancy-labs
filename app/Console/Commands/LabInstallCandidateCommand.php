<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\KitSite\KitSiteCandidates;
use App\Lab\KitSite\KitSiteHost;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Install an unreleased commit of a package into the lab, from git, so its
 * benchmarks can run against it before the tag exists. See CandidateInstaller.
 *
 *   php artisan lab:install-candidate holy-sheet-js <sha>
 *   php artisan lab:run ...                      # the benchmarks that cover it
 *   php artisan lab:certify holy-sheet-js 2.15.0 <sha>
 *   php artisan lab:install-candidate holy-sheet-js --restore
 */
final class LabInstallCandidateCommand extends Command
{
    protected $signature = 'lab:install-candidate
        {package : The package REPO name, e.g. holy-sheet-js}
        {commit? : The full 40-character commit, on GitHub or, with --source=local, in the checkout beside the lab}
        {--branch=main : The branch the commit is on (Composer needs it)}
        {--as= : For a Composer package, the version the candidate stands in for (default: the installed one)}
        {--restore : Restore the recorded prior candidate or release; refuse unverifiable history}
        {--list : Show which candidates are installed}
        {--into= : site-project: pack the candidate into the kit site host (the full-kit benchmark) instead of the lab\'s lanes}
        {--source=github : github, or local (the repos/<repo> checkout beside the lab, for a commit not pushed yet)}';

    protected $description = 'Install an unreleased commit of a package into the lab lanes, from git, so it can be benchmarked and certified.';

    public function handle(): int
    {
        $installer = app(CandidateInstaller::class);
        $package = (string) $this->argument('package');

        if ($this->option('into') !== null) {
            return $this->intoSiteProject($package);
        }

        try {
            if ($this->option('list')) {
                $rows = [];
                foreach ($installer->state() as $repo => $entry) {
                    $rows[] = [$repo, $entry['ecosystem'], $entry['commit'], FixtureCandidateHistory::restoreLabel($entry)];
                }
                $this->table(['package', 'ecosystem', 'candidate commit', 'restores to'], $rows);

                return self::SUCCESS;
            }

            if ($this->option('restore')) {
                $restored = $installer->restore($package);
                $this->info("Restored {$package} to {$restored['restored']}.");

                return self::SUCCESS;
            }

            $commit = (string) $this->argument('commit');
            if (preg_match('/^[0-9a-fA-F]{40}$/', $commit) !== 1) {
                $this->error('The commit must be the full 40-character SHA, pushed to GitHub.');

                return self::FAILURE;
            }

            $this->line("  Installing {$package} at {$commit} from git...");
            $done = $installer->install($package, $commit, (string) $this->option('branch'), $this->option('as') ?: null, (string) $this->option('source'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('');
        $this->line("  <fg=green;options=bold>INSTALLED</> {$done['name']} ({$done['ecosystem']}) at {$done['reference']}, read back from the lab.");
        if ($this->option('source') === 'local') {
            $this->line('  <fg=yellow>from the local checkout</>: the same SHA is the same tree once it is pushed.');
        }
        $this->line('  Run its benchmarks with lab:run, certify with lab:certify, then --restore.');
        $this->line('');

        return self::SUCCESS;
    }

    /** `--into=site-project`: a packed tarball in the kit site host (App\Lab\KitSite\KitSiteCandidates). */
    private function intoSiteProject(string $package): int
    {
        if ($this->option('into') !== 'site-project') {
            $this->error('--into takes one value: site-project.');

            return self::FAILURE;
        }

        $candidates = app(KitSiteCandidates::class);

        try {
            if ($this->option('list')) {
                $rows = [];
                foreach ((new KitSiteHost)->candidates() as $repo => $c) {
                    $rows[] = [$repo, $c['name'], $c['commit'], match ($c['kind'] ?? 'npm') {
                        'starter' => '(the host is built from it)', 'composer' => '(composer path: '.($c['path'] ?? '?').')', default => (string) ($c['integrity'] ?? '(none recorded)')
                    }];
                }
                $this->table(['package', 'name', 'candidate commit', 'tarball integrity'], $rows);

                return self::SUCCESS;
            }

            if ($this->option('restore')) {
                $previous = $candidates->restore($package);
                if ($previous !== null) {
                    $this->info("Restored {$package} to its exact previous candidate at {$previous['commit']} in the site project.");

                    return self::SUCCESS;
                }
                $this->info($package === KitSiteHost::STARTER_REPO
                    ? "Removed the {$package} candidate. The next lane builds the host from the configured starter checkout's HEAD again."
                    : "Removed the {$package} candidate from the site project. The next lane builds the host without it.");

                return self::SUCCESS;
            }

            $commit = (string) $this->argument('commit');
            if (preg_match('/^[0-9a-fA-F]{40}$/', $commit) !== 1) {
                $this->error('The commit must be the full 40-character SHA, pushed to GitHub.');

                return self::FAILURE;
            }

            $this->line("  Packing {$package} at {$commit} into the kit site host...");
            $done = $candidates->install($package, $commit, (string) $this->option('source'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('');
        if (($done['kind'] ?? 'npm') === 'starter') {
            $this->line("  <fg=green;options=bold>INSTALLED</> The next kit host is built from {$package} at {$done['commit']}"
                .($done['version'] !== null ? " ({$done['version']} in its CHANGELOG)" : '').', instead of the configured checkout.');
            if (str_starts_with((string) $done['source'], 'local:')) {
                $this->line('  <fg=yellow>from the local repo</> '.substr($done['source'], 6).': the same SHA is the same tree once it is pushed.');
            }
            $this->line('  Runs that load its code record it as used at that commit. Certify with lab:certify, then --restore --into=site-project.');
            $this->line('');

            return self::SUCCESS;
        }
        if (($done['kind'] ?? 'npm') === 'composer') {
            $this->line("  <fg=green;options=bold>INSTALLED</> {$done['name']} at {$done['commit']} into the site project: the next host requires {$done['path']} as dev-lab-candidate.");
            if (str_starts_with((string) $done['source'], 'local:')) {
                $this->line('  <fg=yellow>from the local repo</> '.substr($done['source'], 6).': the commit is not on GitHub yet; the same SHA is the same tree once it is pushed.');
            }
            $this->line('  The next charlotte-full-kit lane builds the host with it. Certify with lab:certify, then --restore --into=site-project.');
            $this->line('');

            return self::SUCCESS;
        }
        $this->line("  <fg=green;options=bold>INSTALLED</> {$done['name']} at {$done['commit']} into the site project, as {$done['tarball']} ({$done['integrity']}).");
        if (str_starts_with((string) ($done['source'] ?? ''), 'local:')) {
            $this->line('  <fg=yellow>from the local repo</> '.substr($done['source'], 6).': the commit is not on GitHub yet; the same SHA is the same tree once it is pushed.');
        }
        if (($done['lockfile'] ?? true) === false) {
            $this->line('  <fg=yellow>no committed lockfile:</> built from a fresh `npm install`, so this tarball is not reproducible from the commit alone.');
        }
        $this->line('  The next charlotte-full-kit lane builds the host with it. Certify with lab:certify, then --restore --into=site-project.');
        $this->line('');

        return self::SUCCESS;
    }
}
