<?php

declare(strict_types=1);

namespace Tests\Feature;

use FancyCms\PageSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The websites lab has a page, and it is reachable from the lab menu.
 *
 * Reported by the owner: the lab's menu showed only the flow and documents labs,
 * so the website-builder tests existed with nowhere to see or run them. A lab a
 * person cannot reach is, for that person, a lab that does not exist.
 */
final class SitesLabPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_websites_lab_page_lists_its_original_image_version_and_whole_kit_briefs(): void
    {
        $this->get('/sites')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Lab')
                ->where('lab', 'sites')
                // 12 one-page briefs, their 12 image versions, 17 whole-kit sites, 1 copilot,
                // and the 2 sidecar-auth tests (sidecar-auth-python-v1, sidecar-auth-node-v1),
                // which are `sites`-lab tests of kind `sidecar` (migration
                // 2026_11_13_000600_add_sidecar_auth_tests, commit b6aadbe),
                // and the 2 passkeys tests (passkeys-laravel-v1, passkeys-node-v1),
                // of kind `passkeys` (migration 2026_11_13_001000_add_passkeys_tests),
                // and every-component-kit-v1, an eighteenth whole-kit site
                // (migration 2026_11_13_001100_add_every_component_kit_brief),
                // and cowork-laravel-v1 and -v2, of kind `cowork` (migrations
                // 2026_11_14_000100_add_cowork_tests, 2026_11_14_000200_add_cowork_v2_test),
                // and cowork-node-v1, a DRAFT awaiting approval, listed so a person can
                // approve it (migration 2026_11_15_000200_add_cowork_node_test),
                // and agent-chat-laravel-v1, of kind `agent-chat`, awaiting approval
                // (migration 2026_11_16_000200_add_agent_chat_test),
                // and cli-vendor-v1, of kind `cli`, awaiting approval
                // (migration 2026_11_16_000300_add_cli_test),
                // and fun-lab-quest-v1, of kind `fun-lab`, awaiting approval
                // (migration 2026_11_17_000100_add_fun_lab_test),
                // and sign-quote-v1, of kind `sign`, awaiting approval
                // (migration 2026_11_18_000100_add_sign_test),
                // and template-quote-v1, of kind `template`, awaiting approval
                // (migration 2026_11_18_000400_add_template_test),
                // and pixel-badge-v1, of kind `pixel`, awaiting approval
                // (migration 2026_11_18_000500_add_pixel_test),
                // and template-builder-v1, of kind `template`, awaiting approval
                // (migration 2026_11_18_000600_add_template_builder_test),
                // and http-guard-envelope-v1, of kind `http-guard`, awaiting approval
                // (migration 2026_11_18_000700_add_http_guard_test),
                // and git-adapter-github-v1, -gitlab-v1 and -bitbucket-v1, of kind
                // `git-adapter`, awaiting approval (migration 2026_11_19_000100_add_git_adapter_tests),
                // and laravel-jobs-host-v1, of kind `laravel-jobs`, awaiting approval
                // (migration 2026_11_19_000200_add_laravel_jobs_test),
                // and fancy-seo-host-v1, laravel-courses-host-v1, fancy-mlm-host-v1
                // and fancy-live-host-v1, of kind `laravel-host`, awaiting approval
                // (migration 2026_11_19_000300_add_laravel_host_tests).
                // and connector-core-forward-v1, of kind `connector-forward`, awaiting
                // approval (migration 2026_11_20_000100_add_connector_forward_test),
                // and graph-views-v1, of kind `graph`, awaiting approval
                // (migration 2026_11_26_000100_add_graph_test).
                // and the paid advisor definition, awaiting separate agent approval.
                // and the PHP x-files HTTP host, awaiting approval.
                // and the two Inertia server protocol tests (Python and Node), awaiting approval.
                // and the scripted screens consumer, awaiting approval.
                // and map-consumer-v1, of kind `map`, awaiting approval.
                // and the eight language-twins families, each awaiting its own approval.
                // and cowork-python-v1 and passkeys-python-v1, each awaiting its own approval.
                // and the agent-flo scripted PHP consumer, awaiting its own approval.
                // and the two separately approved private terminal consumers.
                // and heuristics-python-v1, of kind `heuristics-python`, awaiting its own approval.
                // and the isolated hash-chain storage consumer, awaiting its own approval.
                // and the production PWA lifecycle consumer, awaiting its own approval.
                // and the Node workflow MCP stdio consumer, awaiting its own approval.
                // and the saved screen template consumer, awaiting its own approval.
                // and the isolated trading core consumer, awaiting its own approval.
                // and the scripted Teachers-aid Laravel consumer, awaiting its own approval.
                // and the packed native Expo consumer, awaiting its own approval.
                // and the isolated Python PDF upload consumer, awaiting its own approval.
                ->where('tests', fn ($tests): bool => collect($tests)->where('lab', 'sites')->count() === 109
                    && collect($tests)->where('slug', 'pdf-reader-python-v1')->where('kind', 'pdf-reader-python')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'react-native-expo-v1')->where('kind', 'react-native')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'code-editor-browser-v1')->where('kind', 'code-editor')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'chart-image-mail-v1')->where('kind', 'chart-mail')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'fms-laravel-http-v1')->where('kind', 'laravel-host')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'teachers-aid-host-v1')->where('kind', 'laravel-host')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'trading-core-reference-v1')->where('kind', 'trading-core')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'screens-template-v1')->where('kind', 'screens-template')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'tui-consumer-v1')->where('kind', 'tui-consumer')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'audio-consumer-v1')->where('kind', 'audio-consumer')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'catalog-node-v1')->where('kind', 'catalog-node')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'catalog-laravel-v1')->where('kind', 'catalog-laravel')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'features-python-v1')->where('kind', 'features-python')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'chat-python-v1')->where('kind', 'chat-python')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'catalog-python-v1')->where('kind', 'catalog-python')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'flow-mcp-node-v1')->where('kind', 'flow-mcp-node')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'audit-log-host-v1')->where('kind', 'laravel-host')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'pwa-lifecycle-v1')->where('kind', 'pwa-lifecycle')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'devtools-panel-v1')->where('kind', 'devtools-panel')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'heuristics-collector-v1')->where('kind', 'heuristics-collector')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'hash-chain-storage-v1')->where('kind', 'hash-chain')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'heuristics-python-v1')->where('kind', 'heuristics-python')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'agent-flo-host-v1')->where('kind', 'agent-flo')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->whereIn('slug', ['terminal-host-v1', 'terminal-pty-v1'])->where('status', 'awaiting_approval')->count() === 2
                    && collect($tests)->whereIn('slug', ['cowork-python-v1', 'passkeys-python-v1'])->where('status', 'awaiting_approval')->count() === 2
                    && collect($tests)->where('kind', 'language-twins')->where('status', 'awaiting_approval')->count() === 8
                    && collect($tests)->where('slug', 'screens-consumer-v1')->where('kind', 'screens')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'map-consumer-v1')->where('kind', 'map')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->contains('slug', 'showcase-advisor-chat-v1')
                    && collect($tests)->where('slug', 'fancy-x-files-host-v1')->where('kind', 'laravel-host')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'fancy-inertia-server-v1')->where('kind', 'inertia-server')->where('status', 'awaiting_approval')->count() === 1
                    && collect($tests)->where('slug', 'fancy-inertia-server-js-v1')->where('kind', 'inertia-server')->where('status', 'awaiting_approval')->count() === 1)
                ->has('readiness', 5));
    }

    public function test_readiness_reports_the_released_cms_and_budgeted_provider_runtime(): void
    {
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness', function ($rows): bool {
                $byLabel = collect($rows)->keyBy('label');

                // Both the native CMS surface and durable per-call admission are installed.
                return $byLabel['Page reducer (fancy-cms)']['ok'] === true
                    && $byLabel['Builder agent tools (fancy-cms agent surface)']['ok'] === class_exists(PageSession::class)
                    && $byLabel['Budgeted provider calls']['ok'] === true;
            }));
    }

    public function test_the_lab_menu_names_the_websites_lab(): void
    {
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('labMenu.items', fn ($items): bool => collect($items)->contains(
                fn ($i) => $i['key'] === 'sites' && $i['href'] === '/sites' && $i['label'] === 'Websites' && $i['active'] === true)));
    }

    public function test_capture_configuration_requires_its_token_and_only_the_app_origin(): void
    {
        config(['app.url' => 'https://flabs.test', 'prism-browser.sidecar.token' => str_repeat('test-', 8),
            'prism-browser.capture.origins' => 'https://flabs.test']);
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness', fn ($rows): bool => collect($rows)->firstWhere('label', 'Capture configuration (prism-browser)')['ok'] === true));
        config(['prism-browser.capture.origins' => 'https://flabs.test,https://other.test']);
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness', fn ($rows): bool => collect($rows)->firstWhere('label', 'Capture configuration (prism-browser)')['ok'] === false));
    }

    public function test_capture_readiness_refuses_tokens_the_sidecar_cannot_send(): void
    {
        config(['app.url' => 'https://flabs.test', 'prism-browser.capture.origins' => 'https://flabs.test']);
        foreach ([' '.str_repeat('x', 30).' ', str_repeat('x', 32)."\r\ninvalid-header"] as $token) {
            config(['prism-browser.sidecar.token' => $token]);
            $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
                ->where('readiness', fn ($rows): bool => collect($rows)->firstWhere('label', 'Capture configuration (prism-browser)')['ok'] === false));
        }
        config(['prism-browser.sidecar.token' => " \t".str_repeat('x', 32)."\r\n"]);
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness', fn ($rows): bool => collect($rows)->firstWhere('label', 'Capture configuration (prism-browser)')['ok'] === true));
    }

    public function test_a_sites_test_page_links_back_to_the_websites_lab(): void
    {
        $types = file_get_contents(resource_path('js/lab/types.ts'));

        $this->assertMatchesRegularExpression("~sites: \\{ nav: 'sites', href: '/sites'~", $types);
    }
}
