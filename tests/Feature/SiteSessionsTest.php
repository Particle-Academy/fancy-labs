<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use FancyCms\Document\PageJson;
use FancyCms\Exceptions\PageSessionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class SiteSessionsTest extends TestCase
{
    use RefreshDatabase;

    private function lane(): int
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);

        return $run['lanes'][0]['id'];
    }

    private function node(): array
    {
        return ['id' => 'hero', 'type' => 'heading', 'parent' => null, 'order' => 'V', 'props' => ['level' => 1, 'content' => 'Hello'], 'style' => ['base' => []]];
    }

    public function test_a_lane_stores_the_package_state_and_page_json_without_losing_empty_maps(): void
    {
        $id = $this->lane();
        $store = new SiteSessions;
        $initial = $store->initialize($id);
        $row = DB::table('site_pages')->where('lane_id', $id)->first();
        $wire = json_decode($row->document_json, false, 128, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $wire->nodes);
        $this->assertSame(PageJson::encodeDocument($initial['doc']), $row->document_json);
        $this->assertSame($initial, $store->get($id));
        $this->assertSame($initial, $store->initialize($id, ReferencePages::premium()), 'Initializing again must not reset a person\'s page.');
    }

    public function test_a_persisted_human_change_refuses_the_agent_and_is_attributed(): void
    {
        $id = $this->lane();
        $store = new SiteSessions;
        $initial = $store->initialize($id);
        $read = $store->apply($id, [['t' => 'insert_node', 'node' => $this->node()]], 'agent', $initial['revision']);
        $human = (new SiteSessions)->apply($id, [['t' => 'set_node_props', 'id' => 'hero', 'patch' => ['content' => 'Human title']]], 'human', $read['revision']);
        $before = (array) DB::table('site_pages')->where('lane_id', $id)->first();
        try {
            (new SiteSessions)->apply($id, [['t' => 'set_node_props', 'id' => 'hero', 'patch' => ['content' => 'Stale overwrite']]], 'agent', $read['revision']);
            $this->fail('A stale agent must not overwrite a persisted human edit.');
        } catch (PageSessionException $e) {
            $this->assertSame('surface_changed_under_you', $e->getErrorCode());
        }
        $this->assertSame($before, (array) DB::table('site_pages')->where('lane_id', $id)->first());
        $this->assertSame($human, $store->get($id));
        $this->assertSame([['handle' => 'node:hero', 'change' => 'updated', 'actor' => 'human']], $store->changesSince($id, $read['revision'])['changes']);
    }

    public function test_an_invalid_second_operation_leaves_both_stored_representations_unchanged(): void
    {
        $id = $this->lane();
        $store = new SiteSessions;
        $read = $store->initialize($id);
        $before = (array) DB::table('site_pages')->where('lane_id', $id)->first();
        try {
            $store->apply($id, [['t' => 'insert_node', 'node' => $this->node()], ['t' => 'remove_node', 'id' => 'missing']], 'agent', $read['revision']);
            $this->fail('A bad batch must roll back the transaction.');
        } catch (PageSessionException $e) {
            $this->assertSame(1, $e->getErrors()[0]['index']);
        }
        $this->assertSame($read, $store->get($id));
        $this->assertSame($before, (array) DB::table('site_pages')->where('lane_id', $id)->first());
    }

    public function test_lanes_are_isolated_and_raw_html_is_not_an_authored_type(): void
    {
        $a = $this->lane();
        $b = $this->lane();
        $store = new SiteSessions;
        $first = $store->initialize($a);
        $second = $store->initialize($b);
        $this->assertNotSame($first['revision'], $second['revision']);
        $node = $this->node();
        $node['type'] = 'richtext';
        $node['props'] = ['html' => '<script>steal()</script>'];
        $this->expectException(PageSessionException::class);
        $store->apply($a, [['t' => 'insert_node', 'node' => $node]], 'agent', $first['revision']);
    }

    public function test_finishing_freezes_the_exact_page_revision_for_capture(): void
    {
        $id = $this->lane();
        $store = new SiteSessions;
        $read = $store->initialize($id, ReferencePages::premium());
        $finished = $store->finish($id, $read['revision']);
        $store->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Later human edit']]], 'human', $read['revision']);
        $this->assertSame($read['revision'], $finished['revision']);
        $this->assertSame(PageJson::encodeDocument($read['doc']), DB::table('site_pages')->where('lane_id', $id)->value('finished_document_json'));
        $this->assertSame($read['revision'], DB::table('site_pages')->where('lane_id', $id)->value('finished_revision'));
    }
}
