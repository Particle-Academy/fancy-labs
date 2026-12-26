<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use InvalidArgumentException;

/**
 * A consumer snapshot, taken before the first billed call: the published
 * guide and the fancy-cms that renders it.
 *
 * Normally a RELEASED fancy-cms. A pre-release one is valid only as a
 * CANDIDATE: a commit `lab:install-candidate` put in front of the lab and
 * recorded (see App\Lab\Certify\CandidateInstaller). Without that, fancy-cms's
 * own charlotte-website tests could run only after its release, so the release
 * could never be certified. A candidate snapshot carries the commit and source
 * the installer recorded, under `writer.candidate`, so it is never mistaken for
 * a release and never shares a stack hash with one. A released snapshot has no
 * `candidate` key at all and is byte-identical to what it was before.
 */
final readonly class SiteGuideVersion
{
    public const PACKAGE = 'particle-academy/fancy-cms';

    public const REPO = 'fancy-cms';

    public string $guideHash;

    public string $stackHash;

    public array $stack;

    /**
     * @param  array{repo:string, commit:string, source:string, branch:?string, stands_in_for:?string}|null  $candidate
     */
    public function __construct(public string $guide, public string $version, public string $reference, array $instruments, public ?array $candidate = null)
    {
        $released = preg_match('/\Av?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?\z/', $version) === 1
            && ! str_contains(strtolower($version), '-dev');
        if (trim($guide) === '' || ($candidate === null && ! $released) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $reference) !== 1
            || array_intersect(array_keys($instruments), ['runtime', 'writer', 'guide_hash']) !== []) {
            throw new InvalidArgumentException('A site guide snapshot requires a released package version and reference.');
        }
        if ($candidate !== null && (($candidate['repo'] ?? null) !== self::REPO || ($candidate['commit'] ?? null) !== $reference
            || ! is_string($candidate['source'] ?? null) || trim($candidate['source']) === '' || trim($version) === '')) {
            throw new InvalidArgumentException('A candidate snapshot requires the exact commit and source lab:install-candidate recorded.');
        }
        $this->guideHash = hash('sha256', $guide);
        $writer = ['name' => self::PACKAGE, 'version' => $version, 'reference' => $reference];
        if ($candidate !== null) {
            $writer['candidate'] = $candidate;
        }
        $this->stack = ['runtime' => 'php', 'writer' => $writer, ...$instruments, 'guide_hash' => $this->guideHash];
        $this->stackHash = hash('sha256', json_encode($this->stack, JSON_THROW_ON_ERROR));
    }

    /**
     * The snapshot of what is installed. It is a candidate exactly when the
     * installer's state records this package at this commit; otherwise it must
     * be a release, and a development version is refused as before.
     *
     * @param  array<string, array<string,mixed>>  $candidates  CandidateInstaller::state()
     */
    public static function installed(string $guide, string $version, string $reference, array $instruments, array $candidates): self
    {
        $entry = $candidates[self::REPO] ?? null;
        $recorded = is_array($entry) && ($entry['name'] ?? null) === self::PACKAGE
            && is_string($entry['commit'] ?? null) && preg_match('/\A[a-f0-9]{40}\z/', $entry['commit']) === 1
            && $entry['commit'] === strtolower($reference);

        return new self($guide, $version, $reference, $instruments, $recorded ? [
            'repo' => self::REPO,
            'commit' => $entry['commit'],
            // CandidateInstaller fetches from GitHub; records from before it kept a source said nothing else.
            'source' => is_string($entry['source'] ?? null) && $entry['source'] !== '' ? $entry['source'] : 'github',
            'branch' => is_string($entry['branch'] ?? null) ? $entry['branch'] : null,
            'stands_in_for' => is_string($entry['as'] ?? null) ? $entry['as'] : null,
        ] : null);
    }

    public function isCandidate(): bool
    {
        return $this->candidate !== null;
    }

    /** One line for a CLI report, or null for a release. */
    public static function describe(?array $stack): ?string
    {
        $writer = is_array($stack['writer'] ?? null) ? $stack['writer'] : [];
        $c = is_array($writer['candidate'] ?? null) ? $writer['candidate'] : null;
        if ($c === null) {
            return null;
        }

        return 'CANDIDATE '.($writer['name'] ?? self::PACKAGE).' at '.($c['commit'] ?? '?').' from '.($c['source'] ?? '?')
            .(is_string($c['branch'] ?? null) ? ' ('.$c['branch'].')' : '')
            .(is_string($c['stands_in_for'] ?? null) ? ', standing in for '.$c['stands_in_for'] : '')
            .'; not a release';
    }
}
