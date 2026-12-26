<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteLiveState;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use App\Models\User;
use FancyCms\Document\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class SiteIconPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_live_snapshot_preloads_only_the_selected_published_glyphs_at_its_revision(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $id = $run['lanes'][0]['id'];
        $store = new SiteSessions;
        $before = $store->initialize($id);
        $empty = $this->getJson('/lab/sites/'.$id.'/live')->assertOk();
        $this->assertInstanceOf(\stdClass::class, json_decode($empty->getContent())->page->icons);
        $node = ['id' => 'glyph', 'type' => 'icon', 'parent' => null, 'order' => 'a0', 'props' => ['name' => 'accessibility', 'decorative' => true], 'style' => ['base' => []]];
        $after = $store->apply($id, [['t' => 'insert_node', 'node' => $node]], 'agent', $before['revision']);
        $snapshot = (new SiteLiveState)->read($id);
        $this->assertSame($after['revision'], $snapshot['page']['revision']);
        $this->assertSame(['accessibility' => Icons::glyph('accessibility')], (array) $snapshot['page']['icons']);
        $changed = $this->postJson('/lab/sites/'.$id.'/live/ops', ['basedOn' => $after['revision'], 'ops' => [['t' => 'set_node_props', 'id' => 'glyph', 'patch' => ['name' => 'calculator']]]])->assertOk()->json();
        $this->assertSame(['calculator' => Icons::glyph('calculator')], $changed['page']['icons']);
        $this->assertNotSame($after['revision'], $changed['page']['revision']);
        $this->assertArrayNotHasKey('icons', $store->get($id));
        $this->assertArrayNotHasKey('svg', $changed['page']['doc']['nodes']['glyph']['props']);
    }
}
