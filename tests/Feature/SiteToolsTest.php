<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReportZeroLearningJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteTools;
use App\Lab\Tests\LabTests;
use FancyCms\Agent;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\ValueObjects\ToolError;
use Tests\TestCase;

final class SiteToolsTest extends TestCase
{
    use RefreshDatabase;

    private function tools(): array
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $id = $run['lanes'][0]['id'];
        $sessions = new SiteSessions;
        $tools = new SiteTools($sessions, $id);
        $sessions->initialize($id);

        return [$tools, $sessions, $id];
    }

    public function test_the_tools_are_exactly_the_closed_cms_surface_and_describe_is_the_package_catalogue(): void
    {
        [$tools] = $this->tools();
        $list = $tools->forLane();
        $this->assertSame(['cms_describe', 'cms_icons', 'cms_assets', 'cms_apply', 'cms_get', 'cms_changes_since', 'cms_finish'], array_map(fn ($tool) => $tool->name(), $list));
        $answer = json_decode($list[0]->handle(), true, 128, JSON_THROW_ON_ERROR);
        // fancy-cms 0.9.0's catalogue carries its island JSON Schemas (`$defs`,
        // each type's `props` and `example`) as stdClass, so an empty schema map
        // survives encoding as `{}`. The tool answers in JSON, so compare the
        // published wire form: the same catalogue, every key and value, with
        // JSON objects decoded as arrays on both sides.
        $published = json_decode(json_encode(Agent::describe(), JSON_THROW_ON_ERROR), true, 128, JSON_THROW_ON_ERROR);
        $this->assertSame($published, $answer['catalogue']);
        $this->assertSame(['chart', 'kpi', 'table', 'leaderboard', 'input'], array_keys($answer['catalogue']['islands']['types']));
        $this->assertNotEmpty($answer['revision']);
    }

    public function test_icon_search_uses_the_published_closed_catalogue_and_never_writes_or_dumps_paths(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        $before = $sessions->get($id);
        $result = json_decode($tools->call('cms_icons', ['query' => 'FILE text', 'cursor' => 0]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(Agent::icons('FILE text', 0), $result['catalogue']);
        $this->assertSame($before['revision'], $result['revision']);
        $sdkSearch = $tools->forLane()[1];
        $sdkAnswer = json_decode($sdkSearch->handle(query: 'quote', cursor: 0), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(Agent::icons('quote', 0), $sdkAnswer['catalogue']);
        $definition = ['name' => $sdkSearch->name(), 'description' => $sdkSearch->description(), 'schema' => ['type' => 'object', 'properties' => $sdkSearch->parametersAsObject(), 'required' => $sdkSearch->requiredParameters()]];
        $this->assertLessThanOrEqual(512, strlen(json_encode($definition, JSON_THROW_ON_ERROR)), 'Tool definitions must not inline the Lucide catalogue.');
        $seen = [];
        $cursor = 0;
        do {
            $result = json_decode($tools->call('cms_icons', ['query' => '', 'cursor' => $cursor]), true, flags: JSON_THROW_ON_ERROR);
            $page = $result['catalogue'];
            $this->assertLessThanOrEqual(20, count($page['names']));
            array_push($seen, ...$page['names']);
            $cursor = $page['nextCursor'];
        } while ($cursor !== null);
        $this->assertCount(1803, $seen);
        $this->assertSame($before, $sessions->get($id));
        $this->assertStringNotContainsString('glyph', json_encode($result));
        $this->assertStringNotContainsString('<svg', json_encode($result));
        $read = json_decode($tools->call('cms_get'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('icons', $read);
    }

    public function test_icon_search_refuses_undeclared_fields_and_unsafe_or_unbounded_arguments(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        $before = $sessions->get($id);
        foreach ([[], ['query' => '', 'cursor' => 0, 'laneId' => $id], ['query' => '<svg>', 'cursor' => 0],
            ['query' => str_repeat('a', 129), 'cursor' => 0], ['query' => [], 'cursor' => 0],
            ['query' => 'é', 'cursor' => 0], ['query' => "file\n", 'cursor' => 0],
            ['query' => '', 'cursor' => -1], ['query' => '', 'cursor' => 0.5], ['query' => '', 'cursor' => '0'],
            ['query' => '', 'cursor' => true], ['query' => '', 'cursor' => PHP_INT_MAX],
        ] as $args) {
            $result = json_decode($tools->call('cms_icons', $args), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($result['isError'], json_encode($args));
            $this->assertSame('invalid_request', $result['error']['code']);
            $this->assertSame($before['revision'], $result['revision']);
            $this->assertSame($before, $sessions->get($id));
        }
    }

    public function test_premium_can_be_built_and_frozen_through_the_same_native_tools_as_the_builder(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        $target = ReferencePages::premium();
        $catalogue = json_decode($tools->call('cms_describe'), true, flags: JSON_THROW_ON_ERROR)['catalogue'];
        $ops = [['t' => 'set_theme', 'patch' => $target['theme']], ['t' => 'set_meta', 'patch' => $target['meta']]];
        foreach ($target['nodes'] as $node) {
            $this->assertArrayHasKey($node['type'], $catalogue['elements']);
            if ($node['type'] === 'icon') {
                $found = json_decode($tools->call('cms_icons', ['query' => $node['props']['name'], 'cursor' => 0]), true, flags: JSON_THROW_ON_ERROR);
                $this->assertContains($node['props']['name'], $found['catalogue']['names']);
            }
            $props = $catalogue['elements'][$node['type']] + $catalogue['commonProps'];
            $this->assertSame([], array_values(array_diff(array_keys($node['props']), array_keys($props))), $node['id']);
            foreach ($node['style'] as $style) {
                $this->assertSame([], array_values(array_diff(array_keys($style), array_keys($catalogue['style']))), $node['id']);
            }
            $this->assertArrayNotHasKey('className', $node);
            $this->assertArrayNotHasKey('island', $node);
            $ops[] = ['t' => 'insert_node', 'node' => $node];
        }
        $revision = $sessions->get($id)['revision'];
        foreach (array_chunk($ops, 24) as $batch) {
            $result = json_decode($tools->call('cms_apply', ['ops' => $batch, 'basedOn' => $revision]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('isError', $result, json_encode($result));
            $revision = $result['revision'];
        }
        $finished = json_decode($tools->call('cms_finish', ['basedOn' => $revision]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($finished['finished']);
        $actual = $sessions->reviewSnapshot($id)['doc'];
        // Storage retains opaque JSON values such as Length records as objects.
        // Compare the published wire representation, not PHP object identity.
        $targetWire = json_decode(PageJson::encodeDocument($target), true, flags: JSON_THROW_ON_ERROR);
        $actualWire = json_decode(PageJson::encodeDocument($actual), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($targetWire['nodes'], $actualWire['nodes']);
        $this->assertSame($targetWire['theme'], $actualWire['theme']);
        $this->assertSame($targetWire['meta'], $actualWire['meta']);
    }

    public function test_get_keeps_wire_maps_as_objects_and_every_success_carries_a_revision(): void
    {
        [$tools] = $this->tools();
        $read = json_decode($tools->call('cms_get'), false, 128, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $read->doc->nodes);
        $this->assertInstanceOf(\stdClass::class, $read->doc->theme);
        $applied = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_theme', 'patch' => ['color' => '#123']]], 'basedOn' => $read->revision]), true, 128, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $applied['applied']);
        $this->assertNotSame($read->revision, $applied['revision']);
        $changes = json_decode($tools->call('cms_changes_since', ['since' => $read->revision]), true, 128, JSON_THROW_ON_ERROR);
        $this->assertTrue($changes['complete']);
        $this->assertSame($applied['revision'], $changes['revision']);
        $finished = json_decode($tools->call('cms_finish', ['basedOn' => $applied['revision']]), true, 128, JSON_THROW_ON_ERROR);
        $this->assertTrue($finished['finished']);
        $this->assertSame($applied['revision'], $finished['revision']);
    }

    public function test_tool_refusals_expose_index_path_and_the_current_revision_without_partial_writes(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        $read = $sessions->get($id);
        $answer = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_theme', 'patch' => ['color' => '#123']], ['t' => 'remove_node', 'id' => 'missing']], 'basedOn' => $read['revision']]), true, 128, JSON_THROW_ON_ERROR);
        $this->assertTrue($answer['isError']);
        $this->assertSame('invalid_operation', $answer['error']['code']);
        $this->assertSame(1, $answer['error']['errors'][0]['index']);
        $this->assertStringStartsWith('$.ops.1', $answer['error']['errors'][0]['path']);
        $this->assertSame($read['revision'], $answer['revision']);
        $this->assertSame($read, $sessions->get($id));
    }

    public function test_agent_tools_do_not_accept_a_human_actor_and_missing_revision_cannot_write(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        $read = $sessions->get($id);
        $noPin = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_meta', 'patch' => ['title' => 'Unpinned']]]]), true, 128, JSON_THROW_ON_ERROR);
        $this->assertTrue($noPin['isError']);
        $this->assertSame($read, $sessions->get($id));
        $extraActor = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_meta', 'patch' => ['title' => 'Agent title']]], 'basedOn' => $read['revision'], 'actor' => 'human']), true, 128, JSON_THROW_ON_ERROR);
        $this->assertTrue($extraActor['isError']);
        $this->assertSame($read, $sessions->get($id));
    }

    public function test_corrupt_stored_state_is_reported_without_turning_into_an_authored_refusal(): void
    {
        [$tools, $sessions, $id] = $this->tools();
        Exceptions::fake();
        DB::table('site_pages')->where('lane_id', $id)->update(['session_json' => 'null']);
        $result = $tools->forLane()[4]->handle();
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertStringContainsString('may already have done part of its work', $result->message);
        Exceptions::assertReportedCount(1);
        Queue::assertNotPushed(ReportZeroLearningJob::class);
        $this->assertSame('null', DB::table('site_pages')->where('lane_id', $id)->value('session_json'));
    }
}
