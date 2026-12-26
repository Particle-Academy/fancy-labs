<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitRepository;
use FancyGit\Provider\GitProvider;
use FancyGit\Provider\ProviderRegistry;

/** The git family through particle-academy/fancy-git. Twin of drive.mjs and drive.py. */
$array = static fn (mixed $value): array => json_decode(json_encode($value, JSON_THROW_ON_ERROR), true);
$code = static fn (Throwable $e): ?string => $e instanceof GitException ? $e->errorCode->value : null;

$take = static function (GitRepository $repo, string $dir) use ($job, $array): Closure {
    $path = static fn (string $path): string => strtolower(str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath($path)));
    $status = static function () use ($repo, $array): array {
        $status = $array($repo->status());
        // An absent side of a change is left out of the JSON here, and null in Node.
        $status['files'] = array_map(static fn (array $f): array => $f + ['index' => null, 'worktree' => null], $status['files']);

        return $status;
    };

    return static fn (stdClass $s): mixed => match ($s->do) {
        'info' => ['root' => $path($repo->info()->root) === $path($dir)] + $array($repo->info()),
        'status' => $status(),
        'log' => $array($repo->log($s->ref ?? null, $s->limit ?? 50, $s->skip ?? 0)),
        'diff' => $repo->diff($s->from ?? null, $s->to ?? null, $s->staged ?? false, $s->paths ?? []),
        'diff-files' => $repo->diff(staged: $s->staged, paths: $s->paths)['files'],
        'diff-outside' => (static function () use ($repo, $job): string {
            try {
                return 'read: '.$repo->diff($job->workspace->outside.'/one.txt', $job->workspace->outside.'/two.txt')['patch'];
            } catch (GitException) {
                return 'refused';
            }
        })(),
        'branches' => $repo->branches(),
        'stage' => $repo->stage($s->paths, $s->propose ?? false),
        'unstage' => $repo->unstage($s->paths, $s->propose ?? false),
        'checkout' => $repo->checkout($s->target, $s->propose ?? false),
        'fetch' => $repo->fetch($s->remote, $s->propose ?? false),
        'pull' => $repo->pull($s->remote, $s->branch ?? null, $s->propose ?? false),
        'push' => $repo->push($s->remote, $s->branch ?? null, $s->propose ?? false),
        'exists' => is_file($dir.'/'.$s->path),
        'remote-head' => trim((string) file_get_contents($job->workspace->remote.'/refs/heads/'.$s->branch)),
    };
};

/** A host's adapter as its author would write it, answering from recorded responses. */
$adapter = static fn (string $kind, string $host, stdClass $responses): GitProvider => new class($kind, $host, $responses) implements GitProvider
{
    public function __construct(private readonly string $kind, private readonly string $host, private readonly stdClass $responses) {}

    private function get(string $path): array
    {
        $response = $this->responses->{$path};

        return $response->status === 200 ? $response->body : throw new GitException(GitErrorCode::Auth, $response->body->message);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function identify(array $remote): ?array
    {
        $url = parse_url($remote['fetchUrl']);
        [$owner, $name] = explode('/', trim($url['path'], '/'));

        return $url['host'] === $this->host ? ['provider' => $this->kind, 'owner' => $owner, 'name' => basename($name, '.git')] : null;
    }

    public function listReviews(array $ref, array $query = []): array
    {
        return ['items' => array_map(static fn (stdClass $r): array => ['id' => (string) $r->id, 'number' => $r->number, 'title' => $r->title, 'state' => $r->state, 'webUrl' => $r->html_url,
            'sourceBranch' => $r->head->ref, 'targetBranch' => $r->base->ref, 'author' => $r->user->login], $this->get("/repos/{$ref['owner']}/{$ref['name']}/pulls?state={$query['state']}"))];
    }

    public function checks(array $ref, string $revision): array
    {
        return $this->get("/repos/{$ref['owner']}/{$ref['name']}/commits/{$revision}/checks");
    }

    public function repository(array $ref): array
    {
        throw new GitException(GitErrorCode::Unsupported, 'not recorded');
    }

    public function getReview(array $ref, int $number): array
    {
        return $this->repository($ref);
    }

    public function createReview(array $ref, array $input): array
    {
        return $this->repository($ref);
    }

    public function compare(array $ref, string $base, string $head): array
    {
        return $this->repository($ref);
    }
};

return [
    'ops' => [
        'repo' => static function (stdClass $args) use ($job, $take, $code): array {
            $dir = $job->workspace->{$args->where};
            $step = $take(new GitRepository($dir), $dir);

            return array_map(static function (stdClass $s) use ($step, $code): mixed {
                try {
                    return $step($s);
                } catch (Throwable $e) {
                    return ['error' => $code($e) ?? throw $e];
                }
            }, $args->steps);
        },
        'redact' => static fn (stdClass $args): array => array_map(static fn (array $parts): string => GitException::redact(implode('', $parts)), $args->texts),
        'leaks' => static fn (stdClass $args): array => array_map(static fn (string $text): bool => str_contains(GitException::redact($text), $args->secret), $args->texts),
        'provider' => static function (stdClass $args) use ($adapter, $code): array {
            $lab = $adapter('gitlab', 'git.example.com', $args->responses);
            $registry = (new ProviderRegistry)->register($adapter('gitlab', 'old.example.com', $args->responses))->register($adapter('github', 'hub.example.com', $args->responses))->register($lab);
            $found = array_map(static fn (string $url): ?array => $registry->identify(['name' => 'origin', 'fetchUrl' => $url]), $args->remotes);
            ['provider' => $provider, 'ref' => $ref] = $found[0];
            try {
                $failure = $provider->checks($ref, 'bad');
            } catch (GitException $e) {
                $failure = ['code' => $code($e), 'message' => $e->getMessage()];
            }

            return ['identified' => array_map(static fn (?array $f): ?array => $f === null ? null : ['kind' => $f['provider']->kind(), 'owner' => $f['ref']['owner'], 'name' => $f['ref']['name']], $found),
                'replaced' => $registry->get('gitlab') === $lab, 'unknown' => $registry->get('bitbucket'), 'reviews' => $provider->listReviews($ref, ['state' => 'open']), 'failure' => $failure];
        },
    ],
    'error' => $code,
];
