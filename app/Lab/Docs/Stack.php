<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use Composer\InstalledVersions;
use Throwable;

/**
 * What was actually installed at the moment a run happened.
 *
 * ## Observed, never authored
 *
 * Nothing can set this. It is read out of the installed packages when a run
 * starts, and that is the whole reason it is worth keeping — a stack somebody
 * typed is a claim about an environment, and a claim is exactly what a verdict
 * already is. Two claims stacked on each other cannot settle anything.
 *
 * It is also why the Overseer can read this and has no tool that writes it.
 *
 * ## Why the READER and the VIEWER are in it, not just the writer
 *
 * A document brief exercises a chain — the writer produces the file, the same
 * package's reader opens it, and a React viewer renders what came back. A
 * finding can belong to any link, and the lab has already produced one that
 * belongs to the last: the artifact genuinely carried `"$"#,##0.00` while the
 * viewer rendered `1250000.5`. Recording only the writer's version would have
 * filed that against the writer.
 *
 * ## Missing is recorded as missing
 *
 * A package the lab cannot resolve a version for is written as `null`, never
 * omitted and never guessed. An absent key reads as "this did not participate";
 * a null says "it did, and we could not tell you which one" — and those send a
 * reader to different places.
 */
final class Stack
{
    /**
     * The JS packages in the chain, per kind. Their versions come from the
     * lockfile rather than the runtime: the run happens in PHP and never loads
     * them, so asking the browser would mean trusting a page to report its own
     * dependencies.
     */
    private const VIEWERS = [
        DocTools::KIND_WORKBOOK => '@particle-academy/fancy-sheets',
        DocTools::KIND_DECK => '@particle-academy/fancy-slides',
        DocTools::KIND_DOCUMENT => '@particle-academy/react-fancy',
    ];

    /**
     * @return array<string,mixed>
     */
    public static function capture(string $kind): array
    {
        $writer = DocTools::packageFor($kind);

        return [
            // The package under test — writer and reader are the same package,
            // which is exactly why a round-trip disagreement is a finding about
            // one package rather than a mismatch between two.
            'writer' => [
                'name' => $writer,
                'version' => self::composer($writer),
                // The COMMIT that ran, which is what a lab-run certificate is
                // matched against (lab:certify). A version cannot do that job:
                // a pre-release commit installed from git reads as dev-main.
                'reference' => self::reference($writer),
            ],
            'viewer' => [
                'name' => self::VIEWERS[$kind] ?? null,
                'version' => self::npm(self::VIEWERS[$kind] ?? null),
            ],
            // The harness decides the window, the tools and the mode, so a
            // change here moves verdicts without any document package moving.
            'harness' => [
                'name' => 'particle-academy/prism-harness',
                'version' => self::composer('particle-academy/prism-harness'),
            ],
            'prism' => [
                'name' => 'particle-academy/prism',
                'version' => self::composer('particle-academy/prism'),
            ],
            // The single largest variable in a semantic verdict, and the one
            // most likely to change without anyone editing this repository.
            'model' => config('prism-harness.agent.model')
                ?? config('prism.default_model')
                ?? null,
            'php' => PHP_VERSION,
            'capturedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * A one-line summary for a list view.
     *
     * @param  array<string,mixed>|null  $stack
     */
    public static function summarise(?array $stack): string
    {
        if ($stack === null) {
            return 'stack not recorded';
        }

        $writer = $stack['writer']['name'] ?? null;
        $version = $stack['writer']['version'] ?? null;

        if ($writer === null) {
            return 'stack not recorded';
        }

        return basename((string) $writer).' '.($version ?? '(unknown)');
    }

    private static function composer(string $package): ?string
    {
        try {
            if (! InstalledVersions::isInstalled($package)) {
                return null;
            }

            return InstalledVersions::getPrettyVersion($package);
        } catch (Throwable) {
            // A version we could not read is NULL, not a guess and not a crash.
            // A run that failed because the lab wanted to label it would be a
            // lab breaking the thing it measures.
            return null;
        }
    }

    /** The installed version of a Composer package, or null. */
    public static function version(string $package): ?string
    {
        return self::composer($package);
    }

    /** The installed commit of a Composer package, or null when there is none to read. */
    public static function reference(string $package): ?string
    {
        try {
            if (! InstalledVersions::isInstalled($package)) {
                return null;
            }

            $reference = strtolower((string) InstalledVersions::getReference($package));

            // A path repository reports a content hash or nothing; only a real
            // commit is recorded, so a lane never claims a commit it did not run.
            return preg_match('/^[0-9a-f]{40}$/', $reference) === 1 ? $reference : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function npm(?string $package): ?string
    {
        if ($package === null) {
            return null;
        }

        // Read from the installed package's own manifest rather than the
        // lockfile: the lockfile says what SHOULD be there, and node_modules
        // says what is. Those disagree exactly when it matters.
        $path = base_path('node_modules/'.$package.'/package.json');

        if (! is_file($path)) {
            return null;
        }

        try {
            $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            return is_array($json) ? ($json['version'] ?? null) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
