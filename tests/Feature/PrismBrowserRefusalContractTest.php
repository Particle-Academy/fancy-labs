<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteCaptureImages;
use Illuminate\Support\Facades\Exceptions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Browser\BrowserManager;
use Prism\Browser\Contracts\AttachmentStore;
use Prism\Browser\Contracts\BrowserEngine;
use Prism\Browser\Data\Observation;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Exceptions\RequestRefused;
use Prism\Browser\Security\BrowserPolicy;
use Prism\Browser\Security\ObservationGuard;
use Prism\Browser\Tools\BrowserToolset;
use Prism\Prism\Contracts\HasMessageForModel;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Tests\TestCase;

final class PrismBrowserRefusalContractTest extends TestCase
{
    public static function urls(): iterable
    {
        yield 'relative' => ['/page', 'invalid_url'];
        yield 'credentials' => ['https://invented:example@example.test/', 'url_credentials_refused'];
        yield 'https' => ['http://example.test/', 'https_required'];
        yield 'private address' => ['https://127.0.0.1/', 'private_address_refused'];
        yield 'host' => ['https://other.example.test/', 'host_not_allowed'];
        yield 'port' => ['https://example.test:8443/', 'port_not_allowed'];
    }

    #[DataProvider('urls')]
    public function test_request_refusals_keep_their_codes_and_parent_catch_contract(string $url, string $code): void
    {
        $this->assertTrue(class_exists(RequestRefused::class));
        try {
            (new BrowserPolicy(['example.test']))->assertUrl($url);
            $this->fail('The policy accepted a refused URL.');
        } catch (BrowserRefused $error) {
            $this->assertInstanceOf(RequestRefused::class, $error);
            $this->assertInstanceOf(HasMessageForModel::class, $error);
            $this->assertSame($code, $error->code());
            $this->assertSame($code, SiteCaptureImages::failure($error)['code']);
        }
    }

    public function test_unknown_actions_are_authored_refusals_without_touching_the_engine_or_store(): void
    {
        Exceptions::fake();
        $engine = Mockery::mock(BrowserEngine::class);
        $store = Mockery::mock(AttachmentStore::class);
        $browser = new BrowserManager($engine, $store, new BrowserPolicy(['example.test']));
        $tools = (new BrowserToolset($browser, new ObservationGuard(65536)))->forAttachment('example-owner', 'example-attachment');
        $result = $tools[2]->handle(kind: 'not-an-action', observation_id: 'example-observation', ref: 'example-ref');
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertStringContainsString('That is not a browser action', $result->message);
        $this->assertStringContainsString('Nothing was done', $result->message);
        Exceptions::assertNothingReported();
    }

    public function test_an_oversized_observation_explains_that_the_action_already_happened(): void
    {
        $this->assertTrue(class_exists(RequestRefused::class));
        $observation = new Observation('o1', 'https://example.test/', 'https://example.test', 'Example', [], ['example']);
        try {
            (new ObservationGuard(1))->guard($observation);
            $this->fail('An oversized observation was accepted.');
        } catch (BrowserRefused $error) {
            $this->assertInstanceOf(RequestRefused::class, $error);
            $this->assertSame('observation_too_large', $error->code());
            $this->assertStringContainsString('already been done', $error->getMessage());
            $this->assertStringContainsString('Do not repeat an action', $error->getMessage());
        }
    }

    public function test_a_sidecar_failure_using_a_refusal_code_is_not_a_request_refusal(): void
    {
        Exceptions::fake();
        $error = new BrowserRefused('host_not_allowed', 'invented-sidecar-detail');
        $result = (new Tool)->as('example_browser')->using(static fn (): never => throw $error)->handle();
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertStringNotContainsString('invented-sidecar-detail', $result->message);
        Exceptions::assertReported(static fn (BrowserRefused $reported): bool => $reported === $error);
        Exceptions::assertReportedCount(1);
    }
}
