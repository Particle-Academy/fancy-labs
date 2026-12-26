<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

final class SiteRenderTest extends TestCase
{
    use RefreshDatabase;

    private function page(): array
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $id = $run['lanes'][0]['id'];
        $doc = ReferencePages::premium();
        $doc['meta']['title'] = 'Frozen title';
        $doc['nodes']['title']['props']['content'] = '<script>alert(1)</script>';
        $store = new SiteSessions;
        $snapshot = $store->initialize($id, $doc);
        $store->finish($id, $snapshot['revision']);

        return [$id, $store, $snapshot];
    }

    private function signed(int $id, bool $expired = false): string
    {
        return URL::temporarySignedRoute('sites.render', $expired ? now()->subMinute() : now()->addMinutes(15), ['laneId' => $id], absolute: false);
    }

    public function test_capture_can_render_without_login_or_session_and_scripts_cannot_run(): void
    {
        [$id] = $this->page();
        $response = $this->get($this->signed($id))->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('data-prism-capture-ready', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'none'", $policy);
        $this->assertStringContainsString("default-src 'none'", $policy);
        $this->assertStringNotContainsString("'unsafe-inline'", $policy);
        $this->assertSame(1, preg_match("/style-src 'nonce-([a-f0-9]+)'/", $policy, $match));
        $this->assertStringContainsString('<style nonce="'.$match[1].'">', $html);
        $this->assertFalse($response->headers->has('Set-Cookie'), 'Capture must not start an owner session.');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    public function test_missing_expired_and_cross_lane_tokens_cannot_read_a_page(): void
    {
        [$id] = $this->page();
        $this->get('/sites/'.$id.'/render')->assertForbidden();
        $this->get($this->signed($id, true))->assertForbidden();
        $other = $id + 1;
        $this->get(str_replace('/sites/'.$id.'/render', '/sites/'.$other.'/render', $this->signed($id)))->assertForbidden();
    }

    public function test_capture_reads_the_frozen_review_page_after_a_later_human_edit(): void
    {
        [$id, $store, $snapshot] = $this->page();
        $store->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Later human title']]], 'human', $snapshot['revision']);
        $html = $this->get($this->signed($id))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Frozen title</title>', $html);
        $this->assertStringNotContainsString('Later human title', $html);
    }

    public function test_stored_richtext_is_rejected_even_when_it_bypassed_the_tools(): void
    {
        [$id, $store] = $this->page();
        $doc = $store->reviewSnapshot($id)['doc'];
        $doc['nodes']['title']['type'] = 'richtext';
        $doc['nodes']['title']['props'] = ['html' => '<img src=x onerror=alert(1)><svg onload=alert(2)></svg><a href="javascript:alert(3)">go</a><meta http-equiv="refresh" content="0;url=https://example.com"><form action="https://example.com"></form>'];
        DB::table('site_pages')->where('lane_id', $id)->update([
            'finished_document_json' => PageJson::encodeDocument($doc),
        ]);

        $this->get($this->signed($id))->assertStatus(422)->assertSeeText('Page validation refused.');
    }
}
