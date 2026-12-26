<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use Charlotte\Drafts\PageRepository;
use Closure;
use FancyCms\PageSession;
use Illuminate\Support\Facades\DB;

/** Charlotte edits the same attributed draft the live editor reads. */
final readonly class SiteCharlottePages implements PageRepository
{
    public function __construct(private SiteCharlotteScope $scope, private SiteSessions $pages) {}

    public function ensure(string $tenant, string $page, array $document): void
    {
        $this->pages->initialize($this->scope->page($tenant, $page), $document);
    }

    public function read(string $tenant, string $page): PageSession
    {
        $lane = $this->scope->page($tenant, $page);
        $this->pages->get($lane);

        return PageSession::fromJson(DB::table('site_pages')->where('lane_id', $lane)->value('session_json'), SiteSessions::nodeTypes());
    }

    public function edit(string $tenant, string $page, Closure $edit): mixed
    {
        return $this->pages->editDraft($this->scope->page($tenant, $page), $edit);
    }

    public function published(string $tenant, string $page): ?array
    {
        $this->scope->page($tenant, $page);

        return null;
    }

    public function publish(string $tenant, string $page, array $doc, string $revision, string $by): void
    {
        throw new SiteRefused('publishing_disabled');
    }
}
