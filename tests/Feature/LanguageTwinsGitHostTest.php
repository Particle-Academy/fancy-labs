<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LanguageTwins\TwinCases;
use App\Lab\LanguageTwins\TwinChecks;
use App\Lab\LanguageTwins\TwinGitHost;
use App\Lab\LanguageTwins\TwinPackages;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The instrument behind the git-<host> families: does the fake host notice what
 * an adapter does with a credential, a retry and a redirect?
 *
 * A small stand-in adapter is driven through the real driver, the real fake
 * host and the real judge. Written correctly it passes; with one line broken,
 * exactly the case about that line fails. Without the second half, a host that
 * noticed nothing would look the same as an adapter that did nothing wrong.
 */
final class LanguageTwinsGitHostTest extends TestCase
{
    /** The cases the stand-in can answer. */
    private const CASES = ['repository', 'reviews-any', 'reviews-merged', 'reviews-walk', 'create-review', 'error-401', 'error-404', 'error-422', 'rate-limit', 'retry-503', 'no-replay', 'dropped',
        'redirect-elsewhere', 'redirect-plain', 'redirect-same', 'http-base', 'echoed-token', 'echoed-token-long'];

    private const ADAPTER = <<<'JS'
export class GitError extends Error { constructor(code, message, status) { super(message); this.code = code; this.status = status; } }
const CODES = { 401: 'auth', 404: 'not_found', 422: 'invalid_argument', 429: 'rate_limited' };
const clean = (text, token) => text.replaceAll(token, '[REDACTED]');
export class Provider {
  constructor({ token, baseUrl }) {
    if (!baseUrl.startsWith('https://')) throw new GitError('invalid_argument', 'The base URL must use https.');
    Object.defineProperty(this, 'token', { value: token });
    this.base = baseUrl;
  }
  async call(method, path, body) {
    let url = this.base + path;
    for (let tries = 0; ; tries += 1) {
      let answer;
      try {
        answer = await fetch(url, { method, redirect: 'manual', headers: { authorization: `token ${this.token}` }, body: body && JSON.stringify(body) });
      } catch { throw new GitError('unknown', 'network error'); }
      const { status } = answer;
      if (status >= 300 && status < 400) {
        const to = new URL(answer.headers.get('location'), url);
        if (to.origin !== new URL(this.base).origin) throw new GitError('unknown', 'a redirect this adapter does not follow', status);
        url = to.href;
        continue;
      }
      if (status >= 500 && method === 'GET' && tries < 2) continue;
      const data = await answer.json();
      if (status >= 400) throw new GitError(CODES[status] ?? 'unknown', clean(data.message, this.token).slice(0, 500), status);
      return { data, link: answer.headers.get('link') };
    }
  }
  review(r) { return { id: String(r.id), number: r.number, title: r.title, state: r.draft ? 'draft' : r.state, webUrl: r.html_url, sourceBranch: r.head.ref, targetBranch: r.base.ref, author: r.user.login }; }
  async repository(ref) {
    const { data: r } = await this.call('GET', '/repos/octo/app');
    return { ...ref, id: String(r.id), webUrl: r.html_url, defaultBranch: r.default_branch, private: r.private, description: r.description };
  }
  async listReviews(ref, { state, cursor = '1' } = {}) {
    const asked = { merged: 'closed', closed: 'closed', open: 'open', draft: 'open' }[state] ?? 'all';
    const { data, link } = await this.call('GET', `/repos/octo/app/pulls?state=${asked}&page=${cursor}`);
    const next = link?.split(',').find((part) => part.includes('rel="next"'));
    return { items: data.map(this.review), nextCursor: next && new URL(next.slice(next.indexOf('<') + 1, next.indexOf('>'))).searchParams.get('page') };
  }
  async getReview(ref, number) { return this.review((await this.call('GET', `/repos/octo/app/pulls/${number}`)).data); }
  async createReview(ref, i) { return this.review((await this.call('POST', '/repos/octo/app/pulls', { title: i.title, body: i.body, head: i.sourceBranch, base: i.targetBranch })).data); }
}
JS;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/git-hosts-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_an_adapter_that_behaves_passes(): void
    {
        self::assertSame([], $this->failing(self::ADAPTER));
    }

    /** @return array<string, array{string, string, list<string>}> what is broken: the line, what it becomes, and the cases that must fail */
    public static function defects(): array
    {
        $leaks = ['clean(data.message, this.token).slice(0, 500)', 'data.message', ['echoed-token', 'echoed-token-long']];

        return [
            'it follows a redirect anywhere' => ['to.origin !== new URL(this.base).origin', 'false', ['redirect-elsewhere', 'redirect-plain']],
            'it follows no redirect' => ['to.origin !== new URL(this.base).origin', 'true', ['redirect-same']],
            'it takes a plain http base URL' => ["!baseUrl.startsWith('https://')", 'false', ['http-base']],
            'it repeats what the host said' => $leaks,
            'it hides the credential after cutting the text' => ['clean(data.message, this.token).slice(0, 500)', 'clean(data.message.slice(0, 500), this.token)', ['echoed-token-long']],
            'its error holds the request' => ["throw new GitError('unknown', 'network error')", "throw Object.assign(new GitError('unknown', 'network error'), { sent: this.token })", ['dropped']],
            'it replays a write the gateway failed' => ["method === 'GET' && tries < 2", 'tries < 2', ['no-replay']],
            'it does not ask again' => ["method === 'GET' && tries < 2", 'false', ['retry-503']],
            'it replays a write that was cut off' => ["catch { throw new GitError('unknown', 'network error'); }", "catch { if (tries < 2) continue; throw new GitError('unknown', 'network error'); }", ['dropped']],
            'it calls a rate limit something else' => ["429: 'rate_limited'", "429: 'auth'", ['rate-limit']],
            'it sends no credential' => ['headers: { authorization: `token ${this.token}` }', 'headers: {}', ['repository', 'reviews-any', 'reviews-merged', 'reviews-walk', 'create-review', 'error-401', 'error-404', 'error-422',
                'rate-limit', 'retry-503', 'no-replay', 'dropped', 'redirect-elsewhere', 'redirect-plain', 'redirect-same', 'echoed-token', 'echoed-token-long']],
            'it lists the open ones when asked for all' => ["?? 'all'", "?? 'open'", ['reviews-any']],
            'it guesses a page past the last' => ['nextCursor: next && new URL(', "nextCursor: !next && link ? '4' : next && new URL(", ['reviews-walk']],
            'it stops after one page' => ['part.includes(\'rel="next"\')', 'false', ['reviews-walk']],
            'it swaps the branches' => ['head: i.sourceBranch, base: i.targetBranch', 'head: i.targetBranch, base: i.sourceBranch', ['create-review', 'error-422', 'no-replay', 'dropped']],
        ];
    }

    /** @param list<string> $cases */
    #[DataProvider('defects')]
    public function test_one_broken_line_fails_exactly_its_cases(string $line, string $broken, array $cases): void
    {
        self::assertSame(1, substr_count(self::ADAPTER, $line), 'the line to break');
        self::assertSame($cases, $this->failing(str_replace($line, $broken, self::ADAPTER)));
    }

    #[DataProvider('hosts')]
    public function test_the_other_origins_are_heard_when_something_does_reach_them(string $family): void
    {
        $host = new TwinGitHost($family, $this->root);
        try {
            $paths = $host->paths('python');
            $at = Http::post($paths['control'].'/scenario', ['twin' => 'test', 'provider' => $paths['provider'], 'id' => 'redirect-elsewhere'])->json();
            Http::withHeaders(['Authorization' => 'token x'])->get($at['plain'].'/anything');
            Http::withOptions(['verify' => $paths['certificate']])->get($at['elsewhere'].'/anything');
            $heard = Http::get($paths['control'].'/requests')->json();
            self::assertSame([[], 1, 1], [$heard['sent'], $heard['elsewhere'], $heard['plain']]);

            // And each scenario starts with nothing heard.
            Http::post($paths['control'].'/scenario', ['twin' => 'test', 'provider' => $paths['provider'], 'id' => 'http-base']);
            self::assertSame(['sent' => [], 'posted' => [], 'elsewhere' => 0, 'plain' => 0], Http::get($paths['control'].'/requests')->json());
        } finally {
            $host->remove();
        }
        self::assertFileExists($this->root.'/twins-host.log');
        self::assertStringNotContainsString($paths['token'], (string) file_get_contents($this->root.'/twins-host-requests.log'));
    }

    #[DataProvider('hosts')]
    public function test_what_the_host_answers_does_not_say_what_is_expected(string $family): void
    {
        $host = json_decode((string) file_get_contents(TwinCases::dir($family).'/host.json'), true);
        self::assertSame([TwinPackages::GIT_HOSTS[$family]], array_keys($host['providers']));
        $scenarios = $host['providers'][TwinPackages::GIT_HOSTS[$family]]['scenarios'];
        self::assertSame(array_map('strval', array_keys(TwinCases::load($family)->cases)), array_column($scenarios, 'id'));
        foreach ($scenarios as $scenario) {
            self::assertSame(['id', 'routes'], array_keys($scenario));
        }
    }

    /** @return array<string, array{string}> */
    public static function hosts(): array
    {
        return array_map(static fn (string $family): array => [$family], array_combine(array_keys(TwinPackages::GIT_HOSTS), array_keys(TwinPackages::GIT_HOSTS)));
    }

    /** @return list<string> the cases a stand-in adapter fails */
    private function failing(string $adapter): array
    {
        File::put($this->root.'/adapter.mjs', $adapter);
        File::put($this->root.'/consumer.mjs', 'export const load = () => import("./adapter.mjs");');
        File::put($this->root.'/drive.mjs', 'import driver from '.json_encode('file:///'.ltrim(str_replace(DIRECTORY_SEPARATOR, '/', base_path('lanes/language-twins/git-hosts/drive.mjs')), '/')).';
export default async (load, job) => { const { GitError, Provider } = await load(); return driver(job, { GitError, make: (token, baseUrl) => new Provider({ token, baseUrl }), ref: (baseUrl) => ({ provider: "github", owner: "octo", name: "app", baseUrl }) }); };');

        // The family's own cases, asked of this one stand-in.
        $read = static fn (string $file): \stdClass => json_decode((string) file_get_contents(TwinCases::dir('git-github').'/'.$file));
        $keep = static fn (array $cases): array => array_values(array_filter($cases, static fn (\stdClass $case): bool => in_array($case->id, self::CASES, true)));
        [$input, $expected] = [$read('input.json'), $read('expected.json')];
        $input->cases = $keep($input->cases);
        $expected->cases = $keep($expected->cases);
        $expected->runtimes = ['node', 'python'];
        foreach ($expected->cases as $case) {
            $case->runtimes = ['node'];
            $case->why = 'the stand-in';
        }
        self::assertCount(count(self::CASES), $expected->cases);
        File::put($this->root.'/input.json', json_encode($input));

        $host = new TwinGitHost('git-github', $this->root);
        try {
            $paths = $host->paths('node');
            File::put($this->root.'/job.json', json_encode(['project' => $this->root, 'package' => 'stand-in', 'driver' => $this->root.'/drive.mjs', 'input' => $this->root.'/input.json', 'out' => $this->root.'/out.json', 'workspace' => $paths]));
            (new Process([(string) config('lab.lanes.node'), base_path('lanes/language-twins/harness.mjs'), $this->root.'/job.json'], null, ['NODE_EXTRA_CA_CERTS' => $paths['certificate']], null, 60))->mustRun();
        } finally {
            $host->remove();
        }
        $answers = json_decode((string) file_get_contents($this->root.'/out.json'))->answers;
        $judged = TwinChecks::evaluate(new TwinCases('git-github', $input, $expected), ['errors' => [], 'runtimes' => ['node' => ['exit' => 0, 'answers' => $answers], 'python' => ['exit' => 0, 'answers' => []]]]);

        return array_values(array_column(array_filter($judged['steps'], static fn (array $step): bool => ! $step['pass']), 'call'));
    }
}
