<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Certify\DocumentPythonPackages;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\LaneNpmPackages;
use RuntimeException;

/**
 * A Documents runtime that lives in another language: the Node or Python ports,
 * driven through `lanes/<runtime>/…` with one small JSON contract.
 *
 * A document goes to the script as a FILE, not an argument: a deck schema runs to
 * tens of kilobytes, and a command line is neither the place for that nor the
 * same length limit on every platform.
 *
 * A script that exits non-zero is an exception with its stderr attached. It is
 * never read as "no validation errors": an empty answer from a crashed writer
 * would let a lane report a document as valid that no writer ever accepted.
 */
final class ProcessDocRuntime implements DocRuntime
{
    private array $nodeBindings = [];

    private function __construct(
        private readonly string $runtime,
        /** @var list<string> */
        private readonly array $command,
    ) {}

    public static function node(): self
    {
        return new self('node', [(string) config('lab.lanes.node'), base_path('lanes/node/doc-writer.mjs')]);
    }

    public static function python(): self
    {
        return new self('python', [self::venvPython((string) config('lab.lanes.python_venv')), '-I', '-B', base_path('lanes/python/doc_writer.py')]);
    }

    /** The interpreter inside a virtualenv, on either platform's layout. */
    public static function venvPython(string $venv): string
    {
        $windows = $venv.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe';

        return is_file($windows) ? $windows : $venv.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'python';
    }

    public function name(): string
    {
        return $this->runtime;
    }

    public function schema(string $kind): array
    {
        return $this->call($kind, 'schema');
    }

    public function validate(string $kind, array $document): array
    {
        return $this->withDocument($document, fn (string $file): array => $this->call($kind, 'validate', [$file]));
    }

    public function write(string $kind, array $document, string $path): array
    {
        $result = $this->withDocument($document, fn (string $file): array => $this->call($kind, 'write', [$file, $path]));

        if (($result['written'] ?? false) === true) {
            if ($this->runtime === 'node' && ($repo = LaneNpmPackages::repoForKind($kind)) !== null) {
                if (! is_file($path)) {
                    throw new RuntimeException('The Node writer reported success without producing its file.');
                }
                $this->nodeBindings[$repo]->completed('write');
            }

            return [];
        }

        $errors = $result['errors'] ?? [];

        if ($errors === []) {
            throw new RuntimeException("The {$this->runtime} writer neither wrote the file nor reported why.");
        }

        return $errors;
    }

    public function read(string $kind, string $path): array
    {
        return $this->call($kind, 'read', [$path]);
    }

    public function package(string $kind): array
    {
        if ($this->runtime === 'node' && ($repo = LaneNpmPackages::repoForKind($kind)) !== null) {
            return ($this->nodeBindings[$repo] ??= new LaneNpmRuntime($repo))->package(base_path('lanes/node/doc-writer.mjs'), [$kind, 'version'], 'The Node writer could not report its package');
        }
        $package = $this->call($kind, 'version');

        return ['name' => (string) ($package['name'] ?? ''), 'version' => isset($package['version']) ? (string) $package['version'] : null,
            'reference' => self::commitOf($package)];
    }

    /**
     * The commit a process lane says it loaded, recorded as the lane's
     * `reference`. Only a full SHA counts: a registry install has no commit to
     * report and says null, which a certificate can never match.
     *
     * @param  array<mixed>  $answer  the runner's `version` answer
     */
    public static function commitOf(array $answer): ?string
    {
        $commit = strtolower((string) ($answer['commit'] ?? ''));

        return preg_match('/^[0-9a-f]{40}$/', $commit) === 1 ? $commit : null;
    }

    /**
     * @param  list<string>  $args
     * @return array<mixed>
     */
    private function call(string $kind, string $op, array $args = []): array
    {
        if ($this->runtime === 'node' && ($repo = LaneNpmPackages::repoForKind($kind)) !== null) {
            return ($this->nodeBindings[$repo] ??= new LaneNpmRuntime($repo))->call(base_path('lanes/node/doc-writer.mjs'), [$kind, $op, ...$args], "The node {$kind} lane could not {$op}");
        }
        $command = $this->command;
        if ($this->runtime === 'python' && ($repo = DocumentPythonPackages::repoForKind($kind)) !== null) {
            $command[0] = (new FixtureRuntime)->python($repo);
        }

        return LaneProcess::json(
            sprintf('The %s %s lane could not %s', $this->runtime, $kind, $op),
            [...$command, $kind, $op, ...$args],
        );
    }

    /**
     * @param  array<string,mixed>  $document
     * @param  callable(string): array<mixed>  $use
     * @return array<mixed>
     */
    private function withDocument(array $document, callable $use): array
    {
        return LaneProcess::withDocument($document, $use);
    }
}
