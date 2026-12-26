<?php

declare(strict_types=1);

namespace App\Lab;

use FancyFlow\Mcp\Server\FlowBuilderServer;
use Illuminate\Support\Facades\Cache;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Tools\RemoteTool;
use Prism\Prism\Facades\Tool as ToolFactory;
use Prism\Prism\Tool;
use Throwable;

/**
 * How the lab's agent gets hold of the flow-authoring tools.
 *
 * There are two honest ways and they are NOT equivalent, so the lab picks the
 * better one, records which it used, and states the gap when it cannot have it.
 *
 * ## `wire` — the preferred path
 *
 * `prism-mcp`'s client → HTTP → `laravel/mcp`'s route → `FlowBuilderServer`.
 * This is what a consumer does, and it exercises the transport, the JSON-RPC
 * envelope, tool discovery and result framing — between them most of what
 * actually breaks for someone integrating.
 *
 * The locked Laravel MCP 1.x server supports the client's `2026-07-28`
 * revision and `server/discover`. This path used to be blocked by the older
 * server's revision; discovery is now a required integration gate. A transport
 * failure still uses the explicit fallback below and records its actual gap.
 *
 * ## `native` — the fallback, used and labelled
 *
 * Prism core adapts a `Laravel\Mcp\Server\Tool` directly (`Tool::make()` →
 * `LaravelMcpTool`), so the agent can hold the very same tool objects in
 * process. The tools, their schemas and their handlers are identical; what is
 * skipped is everything between them and the model.
 *
 * **This is deliberately not silent.** A harness that quietly downgraded and
 * kept reporting "tested over MCP" would be the exact failure this lab exists to
 * catch, one level up — a green result about a path nobody ships. Every run
 * records {@see self::mode()} and {@see self::gap()}, and the 0L report prints
 * them, so a reader always knows which claim they are being handed.
 */
final class FlowTools
{
    public const MODE_WIRE = 'wire';

    public const MODE_NATIVE = 'native';

    /** Where the last observed tool path is recorded for the web to read. */
    private const CACHE_KEY = 'flabs.tool-path';

    private function __construct(
        /** @var list<Tool> */
        public readonly array $tools,
        public readonly string $mode,
        public readonly ?string $gap,
    ) {}

    /**
     * The tools, over MCP if that works and in process if it does not.
     *
     * `$require` forces the wire path and lets the failure through, for a test
     * whose entire subject IS the transport. Everything else takes the best
     * available and says which it got.
     */
    public static function resolve(bool $require = false): self
    {
        $resolved = self::probe($require);

        // Recorded for the WEB to read without probing. See `cached()`.
        Cache::put(self::CACHE_KEY, [
            'mode' => $resolved->mode,
            'toolCount' => count($resolved->tools),
            'tools' => $resolved->names(),
            'gap' => $resolved->gap,
            'at' => (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM),
        ], now()->addHours(6));

        return $resolved;
    }

    /**
     * The tool path as last OBSERVED, or null if nothing has observed it yet.
     *
     * **The web must use this and never `resolve()`.** `resolve()` makes an HTTP
     * call to the MCP server, and in this deployment that server is THIS app —
     * so a web request calling it is the app calling itself, on a host that
     * serves it through a single PHP worker. The inbound request queues behind
     * the request that made it and neither can finish.
     *
     * That is exactly what happened: `index()` probed on every page load and
     * every load hung for the full 60-second timeout before falling back. The
     * page was not slow, it was deadlocked, and the fallback banner it then
     * rendered made it look like a working feature.
     *
     * A page load must trigger no work. The CLI and the queued job both run in
     * their own process, reach the server normally, and record what they found
     * here for the page to read.
     *
     * @return array<string,mixed>|null
     */
    public static function cached(): ?array
    {
        $seen = Cache::get(self::CACHE_KEY);

        return is_array($seen) ? $seen : null;
    }

    /** The actual probe. Never call this from a web request. */
    private static function probe(bool $require): self
    {
        try {
            $tools = PrismMcp::server('flow')->tools();

            if ($tools !== []) {
                return new self(array_values($tools), self::MODE_WIRE, null);
            }

            $reason = 'the MCP server offered no tools';
        } catch (Throwable $e) {
            if ($require) {
                throw $e;
            }

            $reason = self::explain($e->getMessage());
        }

        if ($require) {
            throw new \RuntimeException('the wire path was required but unavailable: '.$reason);
        }

        return new self(
            self::nativeTools(),
            self::MODE_NATIVE,
            'Ran in process via Prism\'s `Tool::make()` rather than over MCP, so the transport, '
            .'the JSON-RPC envelope, tool discovery and result framing were NOT exercised. '
            .'Reason the wire path was unavailable: '.$reason,
        );
    }

    /**
     * Name the ACTUAL blocker when the raw error names a symptom.
     *
     * The wire path was reported for weeks as `cURL error 7: Failed to connect`
     * — because the configured port was one Genie had since reassigned. That
     * reads as an environment problem, so it got treated as one. Fixing the
     * port revealed what was underneath, and it is not fixable by
     * configuration at all:
     *
     * **The two sides speak different MCP revisions.** `prism-mcp` (the client)
     * opens with `server/discover`, from revision `2026-07-28`.
     * `fancy-flow-mcp` is built on `laravel/mcp` beta.1, which is the
     * `initialize` era (`2025-06-18`) and has no such method. There is no
     * version of either that bridges them today.
     *
     * So a stale port MASKED a protocol incompatibility, and the honest error
     * was the less alarming-looking one. This maps the message back to the
     * cause so the next reader does not spend the same time on the port.
     */
    private static function explain(string $raw): string
    {
        if (str_contains($raw, 'server/discover')) {
            return $raw.' — this is NOT a configuration problem. `prism-mcp` speaks MCP '
                .'revision 2026-07-28 (`server/discover`); `fancy-flow-mcp` is built on '
                .'laravel/mcp beta.1, which speaks the `initialize` era (2025-06-18). The two '
                .'are not interoperable, and no URL or port change reaches it. Resolving it is '
                .'an owner decision about which revision the suite targets.';
        }

        if (str_contains($raw, 'did not answer within') || str_contains($raw, 'timed out')) {
            return $raw.' — before raising the timeout, check WHO is calling. If this came from a '
                .'web request, the app called its own MCP endpoint and the host serves it through '
                .'a single PHP worker: the inbound request queues behind the request that made it '
                .'and neither finishes. Raising the timeout only makes the deadlock last longer. '
                .'Probe from the CLI or a queued job instead, which run in their own process.';
        }

        if (str_contains($raw, 'cURL error 7') || str_contains($raw, 'Failed to connect')) {
            return $raw.' — check the port before anything else: the lab is hosted by Genie, '
                .'which reassigns its host port on restart, so `FLABS_FLOW_MCP_URL` goes stale '
                .'without anything changing in this repo. `manageSite list` reports the current '
                .'one. Note that fixing it may reveal a protocol error underneath.';
        }

        return $raw;
    }

    /**
     * The same tool objects `FlowBuilderServer` publishes, adapted for Prism.
     *
     * Read off the server's own list rather than named here. A hand-kept copy
     * would drift from what the server actually publishes, and the drift would
     * be invisible: the agent would simply never be offered a tool, which looks
     * exactly like a tool it chose not to use.
     *
     * @return list<Tool>
     */
    private static function nativeTools(): array
    {
        $tools = [];

        foreach (self::publishedToolClasses() as $class) {
            $tools[] = ToolFactory::make($class);
        }

        return $tools;
    }

    /**
     * @return list<class-string<\Laravel\Mcp\Server\Tool>>
     */
    private static function publishedToolClasses(): array
    {
        // `$tools` is protected on the Server, so it is read reflectively --
        // deliberately, because the alternative is a second list of tool names
        // in this file that nothing keeps in step with the server's.
        //
        // From the DECLARED DEFAULT, not from an instance: `FlowBuilderServer`
        // takes a `Transport` in its constructor, so `app()->make()` on it
        // throws. Nothing here needs a live server -- only the list it
        // publishes.
        $defaults = (new \ReflectionClass(FlowBuilderServer::class))->getDefaultProperties();

        /** @var list<class-string<\Laravel\Mcp\Server\Tool>> $classes */
        $classes = $defaults['tools'] ?? [];

        return $classes;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_values(array_map(
            static fn (Tool $tool): string => $tool->name(),
            $this->tools,
        ));
    }

    /**
     * Bind an event's provider name to the EXACT tool offered to this run.
     * Prefix stripping cannot establish the server or the tool's identity.
     *
     * @return array{name:string,wire:bool}|null
     */
    public function observerIdentity(string $providerName): ?array
    {
        foreach ($this->tools as $tool) {
            if ($tool->name() !== $providerName) {
                continue;
            }
            if ($tool instanceof RemoteTool) {
                return $tool->serverName() === 'flow'
                    ? ['name' => $tool->remoteName(), 'wire' => true]
                    : null;
            }

            return $this->mode === self::MODE_NATIVE ? ['name' => $tool->name(), 'wire' => false] : null;
        }

        return null;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /** What this run did NOT test, when it fell back. Null on the wire path. */
    public function gap(): ?string
    {
        return $this->gap;
    }
}
