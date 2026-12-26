<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use FancyCms\Agent;
use FancyCms\Document\PageJson;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Exceptions\PageSessionException;
use InvalidArgumentException;
use Prism\Prism\Facades\Tool as ToolFactory;
use Prism\Prism\Schema\ObjectSchema;

/** Native tools over the package API, scoped by the host to exactly one lane. */
final readonly class SiteTools
{
    public function __construct(private SiteSessions $sessions, private int $laneId) {}

    public function forLane(): array
    {
        return [
            ToolFactory::as('cms_describe')->for('The exact operation/element/style catalogue published by fancy-cms. Read it before building.')
                ->using(fn (): string => $this->call('cms_describe')),
            ToolFactory::as('cms_icons')->for('Search the closed Lucide catalogue. Use returned names in icon nodes.')
                ->withStringParameter('query', 'Name or words, up to 128 ASCII characters; empty lists names.')
                ->withNumberParameter('cursor', 'Nonnegative integer. Start at 0; continue with nextCursor. Returns at most 20 names.')
                ->using(fn (mixed $query, mixed $cursor): string => $this->call('cms_icons', ['query' => $query, 'cursor' => $cursor])),
            ToolFactory::as('cms_assets')->for('List this brief\'s supplied synthetic images: handles, alt text and measured dimensions. Use returned props; never invent image URLs or metadata. Does not generate or upload.')
                ->using(fn (): string => $this->call('cms_assets')),
            ToolFactory::as('cms_apply')->for('Atomically apply a batch of PageOps. Pin basedOn to the revision you observed; after conflict read human changes.')
                ->withArrayParameter('ops', 'PageOps using the package catalogue; batch one section at a time.', new ObjectSchema('op', 'One PageOp from cms_describe.', [], [], allowAdditionalProperties: true))
                ->withStringParameter('basedOn', 'The exact revision from your last read or accepted edit.')
                ->using(fn (array $ops, string $basedOn): string => $this->call('cms_apply', ['ops' => $ops, 'basedOn' => $basedOn])),
            ToolFactory::as('cms_get')->for('Read the current PageDoc and its opaque revision.')
                ->using(fn (): string => $this->call('cms_get')),
            ToolFactory::as('cms_changes_since')->for('Read complete chronological changes since a revision, with human/agent attribution. Preserve human edits.')
                ->withStringParameter('since', 'A revision previously observed on this page.')
                ->using(fn (string $since): string => $this->call('cms_changes_since', ['since' => $since])),
            ToolFactory::as('cms_finish')->for('Finish this page at the observed revision. The lab freezes that page for independent review.')
                ->withStringParameter('basedOn', 'The exact revision you inspected before finishing.')
                ->using(fn (string $basedOn): string => $this->call('cms_finish', ['basedOn' => $basedOn])),
        ];
    }

    /** Closed dispatch, also exercised directly by offline host integration tests. */
    public function call(string $name, array $arguments = []): string
    {
        $allowed = match ($name) {
            'cms_describe', 'cms_get', 'cms_assets' => [],
            'cms_icons' => ['query', 'cursor'],
            'cms_apply' => ['ops', 'basedOn'],
            'cms_changes_since' => ['since'],
            'cms_finish' => ['basedOn'],
            default => throw new InvalidArgumentException('Unknown CMS tool.'),
        };
        try {
            $read = $this->sessions->get($this->laneId);
            if (array_diff(array_keys($arguments), $allowed) !== [] || array_diff($allowed, array_keys($arguments)) !== []) {
                return $this->invalid($read['revision']);
            }
            foreach (['basedOn', 'since'] as $key) {
                if (in_array($key, $allowed, true) && (! is_string($arguments[$key]) || $arguments[$key] === '' || strlen($arguments[$key]) > 512)) {
                    return $this->invalid($read['revision']);
                }
            }
            if ($name === 'cms_apply' && ! is_array($arguments['ops'])) {
                return $this->invalid($read['revision']);
            }
            if ($name === 'cms_icons' && (! is_string($arguments['query']) || strlen($arguments['query']) > 128
                || preg_match('/[^A-Za-z0-9 -]/', $arguments['query']) === 1
                || ! is_int($arguments['cursor']) || $arguments['cursor'] < 0 || $arguments['cursor'] > 9007199254740991)) {
                return $this->invalid($read['revision']);
            }
            $result = match ($name) {
                'cms_describe' => ['catalogue' => Agent::describe(), 'revision' => $read['revision']],
                'cms_icons' => ['catalogue' => Agent::icons($arguments['query'], $arguments['cursor']), 'revision' => $read['revision']],
                'cms_assets' => ['catalogue' => (new SiteAssets)->forLane($this->laneId)->catalogue(), 'revision' => $read['revision']],
                'cms_get' => $read,
                'cms_apply' => $this->apply($arguments),
                'cms_changes_since' => $this->sessions->changesSince($this->laneId, $arguments['since']),
                'cms_finish' => $this->finish($arguments['basedOn']),
            };

            return self::encode($result);
        } catch (FontResolutionException) {
            return self::encode(['isError' => true, 'revision' => $read['revision'] ?? null, 'error' => ['code' => 'font_unavailable', 'message' => 'Required font unavailable. Use an admitted family and supported faces.']]);
        } catch (PageSessionException $e) {
            if ($e->getErrorCode() === 'invalid_state') {
                throw $e; // Stored host corruption is a lab failure, not an agent's typo.
            }

            return self::encode(['isError' => true, 'revision' => $e->getRevision(), 'error' => ['code' => $e->getErrorCode(), 'errors' => $e->getErrors()]]);
        } catch (SiteRefused $e) {
            return self::encode(['isError' => true, 'revision' => $e->revision, 'error' => ['code' => $e->reason, 'message' => $e->getMessage()]]);
        }
    }

    private function apply(array $arguments): array
    {
        // The model never supplies actor or lane id.
        $result = $this->sessions->apply($this->laneId, $arguments['ops'], 'agent', $arguments['basedOn']);

        return ['revision' => $result['revision'], 'applied' => count($arguments['ops'])];
    }

    private function finish(string $revision): array
    {
        $result = $this->sessions->finish($this->laneId, $revision);

        return ['revision' => $result['revision'], 'finished' => true];
    }

    private function invalid(string $revision): string
    {
        return self::encode(['isError' => true, 'revision' => $revision, 'error' => ['code' => 'invalid_request', 'errors' => [['index' => null, 'path' => '$.arguments', 'hint' => 'Use exactly the declared fields and bounded literal values. Writes require an observed revision. Actor and lane are host-owned.']]]]);
    }

    private static function encode(array $result): string
    {
        if (isset($result['doc'])) {
            // Preserve the package's wire records, including {} vs [] in props.
            $result['doc'] = json_decode(PageJson::encodeDocument($result['doc']), false, 128, JSON_THROW_ON_ERROR);
        }

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
