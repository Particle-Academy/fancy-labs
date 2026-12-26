<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactRenderer;
use App\Lab\Docs\DocTools;
use App\Lab\Docs\ReferenceDocuments;
use App\Lab\Lanes\PhpDocRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Viewing what an agent wrote, safely.
 *
 * Every byte these routes serve was written by a model, so each one is hostile
 * input aimed at a person's browser: a package part can be an SVG with script in
 * it, an HTML page named like XML, or a few kilobytes that inflate to gigabytes.
 * The routes hand over only what a viewer needs, in a type that cannot run.
 */
final class ArtifactViewingTest extends TestCase
{
    // Every lab route resolves its actor (the owner) from the users table.
    use RefreshDatabase;

    private string $run;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = 'viewing-test-'.bin2hex(random_bytes(4));
        $this->dir = storage_path('app/lab-artifacts/'.$this->run);
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function url(string $name, string $suffix = ''): string
    {
        return '/lab/docs/artifact/'.rawurlencode($this->run).'/'.rawurlencode($name).$suffix;
    }

    /** A real workbook, plus parts an attacker would add. */
    private function hostileWorkbook(): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'workbook-0.xlsx';
        (new PhpDocRuntime)->write(DocTools::KIND_WORKBOOK, ReferenceDocuments::premium(DocTools::KIND_WORKBOOK), $path);

        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/media/evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.cookie)</script></svg>');
        $zip->addFromString('xl/media/page.xml', '<html><body><script>alert(1)</script></body></html>');
        $zip->addFromString('xl/media/pixel.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $zip->addFromString('xl/media/bomb.xml', str_repeat('A', 9 * 1024 * 1024));
        $zip->close();

        return $path;
    }

    private function assertInert($response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_download_is_an_attachment_that_cannot_be_sniffed(): void
    {
        $this->hostileWorkbook();

        $response = $this->get($this->url('workbook-0.xlsx'));

        $response->assertOk();
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertInert($response);
    }

    public function test_only_document_files_are_served_from_a_run(): void
    {
        File::put($this->dir.DIRECTORY_SEPARATOR.'page.html', '<script>alert(1)</script>');
        File::put($this->dir.DIRECTORY_SEPARATOR.'notes.svg', '<svg/>');

        $this->get($this->url('page.html'))->assertNotFound();
        $this->get($this->url('notes.svg'))->assertNotFound();
    }

    public function test_nothing_outside_the_run_directory_is_reachable(): void
    {
        $this->get('/lab/docs/artifact/..%2F..%2F/.env')->assertNotFound();
        $this->get('/lab/docs/artifact/'.rawurlencode($this->run).'/..%2F..%2F..%2F.env')->assertNotFound();
        $this->get('/lab/docs/artifact/'.rawurlencode('..').'/'.rawurlencode('composer.json'))->assertNotFound();
    }

    public function test_the_parts_of_a_package_are_listed_with_what_a_viewer_may_do(): void
    {
        $this->hostileWorkbook();

        $parts = collect($this->getJson($this->url('workbook-0.xlsx', '/parts'))->assertOk()->json('parts'))->keyBy('name');

        $this->assertSame('text', $parts['xl/workbook.xml']['view']);
        $this->assertSame('image', $parts['xl/media/pixel.png']['view']);
        $this->assertSame('download', $parts['xl/media/evil.svg']['view'], 'An SVG can carry script; it is never shown inline.');
        $this->assertSame('too-large', $parts['xl/media/bomb.xml']['view']);
        $this->assertGreaterThan(9_000_000, $parts['xl/media/bomb.xml']['size']);
    }

    public function test_a_text_part_is_served_as_plain_text_whatever_it_contains(): void
    {
        $this->hostileWorkbook();

        $response = $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('xl/media/page.xml')));

        $response->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertInert($response);
    }

    public function test_an_svg_part_is_never_served_as_an_image(): void
    {
        $this->hostileWorkbook();

        $response = $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('xl/media/evil.svg')));

        $response->assertOk();
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertInert($response);
    }

    public function test_a_raster_image_part_is_served_inline_as_itself(): void
    {
        $this->hostileWorkbook();

        $response = $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('xl/media/pixel.png')));

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertInert($response);
    }

    public function test_an_oversized_part_is_refused_before_it_is_inflated(): void
    {
        $this->hostileWorkbook();

        $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('xl/media/bomb.xml')))->assertStatus(413);
    }

    public function test_a_part_is_looked_up_by_exact_name_never_as_a_path(): void
    {
        $this->hostileWorkbook();

        $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('../../../.env')))->assertNotFound();
        $this->get($this->url('workbook-0.xlsx', '/part?path='.rawurlencode('xl/nothing.xml')))->assertNotFound();
    }

    public function test_a_file_that_is_not_a_package_has_no_parts_and_is_never_rendered(): void
    {
        File::put($this->dir.DIRECTORY_SEPARATOR.'workbook-1.xlsx', 'not a zip at all');

        $this->getJson($this->url('workbook-1.xlsx', '/parts'))->assertStatus(422);
        $this->get($this->url('workbook-1.xlsx', '/rendered'))->assertStatus(422);
    }

    public function test_a_file_that_is_not_a_package_is_refused_even_where_libreoffice_is_absent(): void
    {
        // CI has no LibreOffice. A corrupt upload is the client's error either
        // way, so the input check must answer before renderer availability --
        // this passed locally (soffice installed) while CI got 503 for weeks.
        config(['lab.renderer.soffice' => '']);
        File::put($this->dir.DIRECTORY_SEPARATOR.'workbook-1.xlsx', 'not a zip at all');

        $this->get($this->url('workbook-1.xlsx', '/rendered'))->assertStatus(422);
    }

    public function test_the_rendering_is_the_pdf_the_reviewer_sees_served_inline(): void
    {
        if (! ArtifactRenderer::fromConfig()->available()) {
            $this->markTestSkipped('LibreOffice is not installed here.');
        }
        $this->hostileWorkbook();

        $response = $this->get($this->url('workbook-0.xlsx', '/rendered'));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertFileExists($this->dir.DIRECTORY_SEPARATOR.'rendered'.DIRECTORY_SEPARATOR.'workbook-0'.DIRECTORY_SEPARATOR.'workbook-0.pdf', 'Rendered once, then served from the run.');
    }
}
