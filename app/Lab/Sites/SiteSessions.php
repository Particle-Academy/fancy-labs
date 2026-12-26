<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Tests\TestSpec;
use Closure;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use FancyCms\PageSession;
use Illuminate\Support\Facades\DB;

/** The host transaction around the published package's per-page state. */
final class SiteSessions
{
    public static function nodeTypes(): array
    {
        return array_values(array_diff(PageDoc::NODE_TYPES, ['richtext']));
    }

    /** Existing state is never replaced when a job resumes or a browser arrives. */
    public function initialize(int $laneId, ?array $doc = null): array
    {
        return DB::transaction(function () use ($laneId, $doc): array {
            $this->lockLane($laneId);
            $row = DB::table('site_pages')->where('lane_id', $laneId)->first();
            if ($row !== null) {
                return $this->get($laneId);
            }
            $doc ??= [
                'id' => 'lane-'.$laneId, 'seq' => 0,
                'meta' => ['title' => 'Untitled', 'slug' => '/', 'scrollMode' => 'smooth'],
                'theme' => [], 'breakpoints' => ['base', 'md', 'lg'], 'nodes' => [],
            ];
            $session = new PageSession($doc, self::nodeTypes());
            $assets = (new SiteAssets)->forLane($laneId);
            SiteImagePolicy::assert($session->get()['doc'], $session->get()['revision'], $assets);
            app(SiteFontBindings::class)->pin($laneId, $session->get()['revision'], $session->get()['doc']);
            DB::table('site_pages')->insert([
                'lane_id' => $laneId, 'session_json' => $session->toJson(),
                'asset_set_sha256' => $assets->hash,
                'document_json' => PageJson::encodeDocument($session->get()['doc']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(SiteLiveEvents::class)->record($laneId, $session->get()['revision'], 'initialized', 'system', 0);

            return $session->get();
        });
    }

    public function get(int $laneId): array
    {
        $read = $this->session($this->row($laneId))->get();
        SiteImagePolicy::assert($read['doc'], $read['revision'], (new SiteAssets)->forLane($laneId));

        return $read;
    }

    /** Actor is selected by the authenticated host path, never model arguments. */
    public function apply(int $laneId, array $ops, string $actor, string $basedOn): array
    {
        return $this->edit($laneId, function (PageSession $session, object $row) use ($laneId, $ops, $actor, $basedOn): array {
            if ($actor === 'agent' && $row->finished_revision !== null) {
                throw new SiteRefused('page_finished', $session->get()['revision']);
            }

            $before = $session->get()['revision'];
            app(SiteFontBindings::class)->resolve($laneId, $before, $session->get()['doc']);
            $result = $session->apply($ops, $actor, $basedOn);
            SiteImagePolicy::assert($result['doc'], $before, (new SiteAssets)->forLane($laneId));
            app(SiteFontBindings::class)->pin($laneId, $result['revision'], $result['doc'], $before);
            if ($result['revision'] !== $before) {
                app(SiteLiveEvents::class)->record($laneId, $result['revision'], 'changed', $actor, count($ops));
            }

            return $result;
        });
    }

    public function changesSince(int $laneId, string $revision): array
    {
        return $this->session($this->row($laneId))->changesSince($revision);
    }

    /** Public draft repository seam; preserve the package's full attributed history. */
    public function editDraft(int $laneId, Closure $edit): mixed
    {
        return $this->edit($laneId, function (PageSession $session, object $row) use ($laneId, $edit): mixed {
            if ($row->finished_revision !== null) {
                throw new SiteRefused('page_finished', $session->get()['revision']);
            }
            $before = $session->get();
            $beforeOps = count($session->opLog());
            app(SiteFontBindings::class)->resolve($laneId, $before['revision'], $before['doc']);
            $result = $edit($session);
            $after = $session->get();
            SiteImagePolicy::assert($after['doc'], $after['revision'], (new SiteAssets)->forLane($laneId));
            app(SiteFontBindings::class)->pin($laneId, $after['revision'], $after['doc'], $before['revision']);
            if ($after['revision'] !== $before['revision']) {
                $batch = null;
                foreach (array_slice($session->opLog(), $beforeOps) as $op) {
                    if ($batch !== null && $batch['actor'] !== $op['actor']) {
                        app(SiteLiveEvents::class)->record($laneId, $batch['revision'], 'changed', $batch['actor'], $batch['count']);
                        $batch = null;
                    }
                    $batch = ['actor' => $op['actor'], 'revision' => $op['revision'], 'count' => ($batch['count'] ?? 0) + 1];
                }
                if ($batch !== null) {
                    app(SiteLiveEvents::class)->record($laneId, $batch['revision'], 'changed', $batch['actor'], $batch['count']);
                }
            }

            return $result;
        });
    }

    /** Freeze what the reviewer sees; subsequent human edits remain in live state. */
    public function finish(int $laneId, string $basedOn): array
    {
        return $this->edit($laneId, function (PageSession $session, object $row) use ($laneId, $basedOn): array {
            $snapshot = $session->apply([], 'agent', $basedOn);
            if ($row->finished_revision !== null) {
                throw new SiteRefused('page_finished', $snapshot['revision']);
            }
            SiteImagePolicy::assert($snapshot['doc'], $snapshot['revision'], (new SiteAssets)->forLane($laneId));
            app(SiteFontBindings::class)->resolve($laneId, $snapshot['revision'], $snapshot['doc']);
            DB::table('site_pages')->where('id', $row->id)->update([
                'finished_revision' => $snapshot['revision'],
                'finished_document_json' => PageJson::encodeDocument($snapshot['doc']),
                'finished_at' => now(),
            ]);
            app(SiteLiveEvents::class)->record($laneId, $snapshot['revision'], 'finished', 'agent', 0);

            return [...$snapshot, 'finished' => true];
        });
    }

    /**
     * Finish the page as it was at an EARLIER revision of its draft: the
     * revision cms_finish made ready, when a later turn (Charlotte's one
     * design revision) wrote to the draft and then failed. The document is
     * replayed from the session's own op log up to that revision, so it is
     * exactly what the agent marked ready; the draft itself is left as it is.
     * Refuses a revision the log never reached.
     */
    public function finishAt(int $laneId, string $revision): array
    {
        return $this->edit($laneId, function (PageSession $session, object $row) use ($laneId, $revision): array {
            if ($row->finished_revision !== null) {
                throw new SiteRefused('page_finished', $revision);
            }
            $state = json_decode((string) $row->session_json, true, 512, JSON_THROW_ON_ERROR);
            $initial = $state['initialDocument'] ?? null;
            $doc = is_string($initial) ? PageJson::decodeDocument($initial) : (is_array($initial) ? $initial : null);
            $found = $doc !== null && ($state['initialRevision'] ?? null) === $revision;
            foreach ($found || $doc === null ? [] : $session->opLog() as $entry) {
                $doc = PageDoc::apply($doc, $entry['op'], self::nodeTypes());
                if (hash_equals($entry['revision'], $revision)) {
                    $found = true;
                    break;
                }
            }
            if (! $found || $doc === null) {
                throw new SiteRefused('revision_unknown', $revision);
            }
            SiteImagePolicy::assert($doc, $revision, (new SiteAssets)->forLane($laneId));
            app(SiteFontBindings::class)->resolve($laneId, $revision, $doc);
            DB::table('site_pages')->where('id', $row->id)->update([
                'finished_revision' => $revision,
                'finished_document_json' => PageJson::encodeDocument($doc),
                'finished_at' => now(),
            ]);
            app(SiteLiveEvents::class)->record($laneId, $revision, 'finished', 'agent', 0);

            return ['doc' => $doc, 'revision' => $revision, 'finished' => true];
        });
    }

    public function finished(int $laneId): bool
    {
        return $this->row($laneId)->finished_revision !== null;
    }

    public function reviewSnapshot(int $laneId): array
    {
        $row = $this->row($laneId);
        if ($row->finished_revision === null || $row->finished_document_json === null) {
            throw new SiteRefused('page_unfinished');
        }

        $doc = PageJson::decodeDocument($row->finished_document_json);
        // Validate before image policy/projection and before a direct capture
        // can contact the SDK; legacy/corrupt JSON may retain explicit nulls.
        PageDoc::assert($doc, self::nodeTypes());
        SiteImagePolicy::assert($doc, $row->finished_revision, (new SiteAssets)->forLane($laneId));
        app(SiteFontBindings::class)->resolve($laneId, $row->finished_revision, $doc);

        return ['doc' => $doc, 'revision' => $row->finished_revision];
    }

    /**
     * The working draft, only while it is still at `$revision`: what the
     * design critic's capture renders mid-turn. Validated as the review
     * snapshot is, before anything can reach the browser.
     */
    public function draftSnapshot(int $laneId, string $revision): array
    {
        $read = $this->get($laneId);
        if (! hash_equals((string) $read['revision'], $revision)) {
            throw new SiteRefused('draft_moved');
        }
        PageDoc::assert($read['doc'], self::nodeTypes());
        app(SiteFontBindings::class)->resolve($laneId, $read['revision'], $read['doc']);

        return ['doc' => $read['doc'], 'revision' => $read['revision']];
    }

    private function edit(int $laneId, Closure $edit): mixed
    {
        return DB::transaction(function () use ($laneId, $edit): mixed {
            // Lock the parent even before page initialization; two workers may
            // not load the same old state and both later overwrite it.
            $this->lockLane($laneId);
            $row = $this->row($laneId);
            $session = $this->session($row);
            $result = $edit($session, $row);
            DB::table('site_pages')->where('id', $row->id)->update([
                'session_json' => $session->toJson(),
                'document_json' => PageJson::encodeDocument($session->get()['doc']),
                'updated_at' => now(),
            ]);

            return $result;
        });
    }

    private function lockLane(int $laneId): void
    {
        $lane = DB::table('lab_lanes')->where('id', $laneId)->lockForUpdate()->first();
        if ($lane === null || DB::table('lab_runs')->where('id', $lane->run_id)->value('lab') !== TestSpec::LAB_SITES) {
            throw new SiteRefused('lane_missing');
        }
    }

    private function row(int $laneId): object
    {
        return DB::table('site_pages')->where('lane_id', $laneId)->first()
            ?? throw new SiteRefused('page_missing');
    }

    private function session(object $row): PageSession
    {
        return PageSession::fromJson($row->session_json, self::nodeTypes());
    }
}
