<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Files on the lab's repo through the `gh` CLI the host is signed in to.
 *
 * No token lives in this app: `gh` holds the credential in the OS keyring, and
 * the queue worker runs as the same user. Every argument is passed as a
 * separate argv element and the body goes on stdin, so nothing in an error
 * message -- which can carry a model's output -- is ever parsed by a shell.
 */
final class GhIssueTracker implements IssueTracker
{
    public const NOT_CONFIGURED = 'No issue repository is configured.';

    public function __construct(
        private readonly string $repo,
        private readonly string $gh = 'gh',
    ) {}

    public function create(string $title, string $body): array
    {
        $this->requireRepository();
        $result = Process::timeout(60)
            ->input($body)
            ->run([$this->gh, 'issue', 'create', '--repo', $this->repo, '--title', $title, '--body-file', '-']);

        if (! $result->successful()) {
            throw new RuntimeException('gh issue create failed: '.trim($result->errorOutput() ?: $result->output()));
        }

        // `gh issue create` prints the new issue's URL as its last line.
        $url = trim((string) collect(preg_split('/\R/', trim($result->output())) ?: [])->last());
        if (preg_match('#/issues/(\d+)$#', $url, $m) !== 1) {
            throw new RuntimeException('gh issue create did not print an issue URL: '.$url);
        }

        return ['number' => (int) $m[1], 'url' => $url];
    }

    public function comment(int $number, string $body): void
    {
        $this->requireRepository();
        $result = Process::timeout(60)
            ->input($body)
            ->run([$this->gh, 'issue', 'comment', (string) $number, '--repo', $this->repo, '--body-file', '-']);

        if (! $result->successful()) {
            throw new RuntimeException('gh issue comment failed: '.trim($result->errorOutput() ?: $result->output()));
        }
    }

    public function isOpen(int $number): ?bool
    {
        $this->requireRepository();
        $result = Process::timeout(30)
            ->run([$this->gh, 'issue', 'view', (string) $number, '--repo', $this->repo, '--json', 'state', '--jq', '.state']);

        if (! $result->successful()) {
            return null;
        }

        return trim($result->output()) === 'OPEN';
    }

    private function requireRepository(): void
    {
        if (trim($this->repo) === '') {
            throw new RuntimeException(self::NOT_CONFIGURED);
        }
    }
}
