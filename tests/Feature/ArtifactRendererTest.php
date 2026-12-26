<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactRenderer;
use App\Lab\Docs\DocTools;
use App\Lab\Docs\ReferenceDocuments;
use App\Lab\Docs\Rendering;
use App\Lab\Lanes\PhpDocRuntime;
use HolySheet\Agent as HolySheetAgent;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * The render pipeline (document-builder plan 1.3): artifact -> PDF, and a
 * workbook -> the values its formulas compute.
 *
 * These drive the REAL LibreOffice, because the thing under test is what it
 * shows. Where it is not installed they are skipped and say why -- a skip is not
 * a pass, and CI does not have LibreOffice.
 */
final class ArtifactRendererTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/render-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function renderer(): ArtifactRenderer
    {
        $renderer = ArtifactRenderer::fromConfig();
        if (! $renderer->available()) {
            $this->markTestSkipped('LibreOffice is not installed here; set FLABS_SOFFICE to run the render tests.');
        }

        return $renderer;
    }

    private function writePremium(string $kind, string $ext): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR."premium-{$kind}.{$ext}";
        $errors = (new PhpDocRuntime)->write($kind, ReferenceDocuments::premium($kind), $path);
        $this->assertSame([], $errors, 'The premium reference did not even write.');

        return $path;
    }

    public function test_every_kind_renders_to_a_real_pdf(): void
    {
        $renderer = $this->renderer();

        foreach ([DocTools::KIND_WORKBOOK => 'xlsx', DocTools::KIND_DECK => 'pptx', DocTools::KIND_DOCUMENT => 'docx'] as $kind => $ext) {
            $rendering = $renderer->render($this->writePremium($kind, $ext), $this->dir.DIRECTORY_SEPARATOR."out-{$kind}");

            $this->assertTrue($rendering->ok, "{$kind} did not render: ".$rendering->failure);
            $this->assertStringStartsWith('%PDF', (string) file_get_contents((string) $rendering->pdfPath), "{$kind}: not a PDF");
            $this->assertGreaterThanOrEqual(1, $rendering->pages, "{$kind}: a PDF with no pages");
        }
    }

    /**
     * A relative output folder once became a relative LibreOffice profile URL,
     * which LibreOffice answered with a modal "bootstrap.ini is corrupt" dialog
     * on the owner's desktop and exit 1. Not run against the old code on
     * purpose: doing so raises that dialog again. The failure was observed live
     * on 2026-10-18, four times.
     */
    public function test_relative_paths_render_without_reaching_libreoffice_as_relative(): void
    {
        $renderer = $this->renderer();
        $path = $this->writePremium(DocTools::KIND_DECK, 'pptx');
        chdir(base_path());
        $relative = static fn (string $p): string => ltrim(substr($p, strlen(base_path())), '\\/');

        $rendering = $renderer->render($relative($path), $relative($this->dir.DIRECTORY_SEPARATOR.'rel-out'));

        $this->assertTrue($rendering->ok, (string) $rendering->failure);
        $this->assertTrue(is_file((string) $rendering->pdfPath));
    }

    /**
     * One PNG per page, and each is THAT page. LibreOffice's PNG export takes a
     * PageNumber option and silently ignores it -- every "page" came back as
     * page 1, differing only in metadata bytes -- so this asserts the images
     * differ, not merely that there are enough of them.
     */
    public function test_every_page_becomes_its_own_image(): void
    {
        $renderer = $this->renderer();
        $slides = count(ReferenceDocuments::premium(DocTools::KIND_DECK)['slides']);

        $images = $renderer->pageImages($this->writePremium(DocTools::KIND_DECK, 'pptx'), $this->dir.DIRECTORY_SEPARATOR.'pages');

        $this->assertCount($slides, $images);
        foreach ($images as $png) {
            $this->assertStringStartsWith("\x89PNG", (string) file_get_contents($png, length: 4));
        }
        $this->assertCount($slides, array_unique(array_map(static fn (string $p): int => (int) filesize($p), $images)), 'Two pages came out as the same image.');
    }

    public function test_a_deck_renders_one_page_per_slide(): void
    {
        $slides = count(ReferenceDocuments::premium(DocTools::KIND_DECK)['slides']);

        $rendering = $this->renderer()->render($this->writePremium(DocTools::KIND_DECK, 'pptx'), $this->dir.DIRECTORY_SEPARATOR.'out');

        $this->assertTrue($rendering->ok, (string) $rendering->failure);
        $this->assertSame($slides, $rendering->pages, 'Page count is the instrument for "every slide rendered".');
    }

    public function test_a_workbook_reports_what_its_formulas_compute(): void
    {
        // The premium workbook's totals are FORMULAS (sum, avg). The numbers below
        // are worked by hand from its rows, not read back from anything it wrote.
        $rendering = $this->renderer()->render($this->writePremium(DocTools::KIND_WORKBOOK, 'xlsx'), $this->dir.DIRECTORY_SEPARATOR.'out');

        $this->assertTrue($rendering->ok, (string) $rendering->failure);
        $this->assertArrayHasKey('Q3 Revenue', $rendering->sheets);

        $revenue = array_map(static fn (array $row): string => $row[1] ?? '', $rendering->sheets['Q3 Revenue']);
        $growth = array_map(static fn (array $row): string => $row[2] ?? '', $rendering->sheets['Q3 Revenue']);

        $this->assertTrue(
            $this->containsNumber($revenue, 1250000.50 + 980400.25 + 2100000.00),
            'The revenue total (4,330,400.75) is not among the computed values: '.json_encode($revenue),
        );
        $this->assertTrue(
            $this->containsNumber($growth, (0.184 - 0.042 + 0.311) / 3),
            'The average growth (0.151) is not among the computed values: '.json_encode($growth),
        );
    }

    /**
     * The sheets reported are the RENDERED file's, never a neighbour's.
     *
     * Every workbook rendered into one directory shares its `computed/` folder,
     * and the sheets were read by globbing it. So an agent's second write
     * (workbook-1) was judged alongside the sheets of its first (workbook-0),
     * and an experiment building four briefs into one directory showed the
     * fourth brief's reviewer all four briefs' data -- which gated a correct
     * pipeline workbook as clipped or unreadable.
     */
    public function test_a_workbook_reports_only_its_own_sheets(): void
    {
        $renderer = $this->renderer();
        $out = $this->dir.DIRECTORY_SEPARATOR.'out';
        $write = function (string $file, string $sheet): string {
            $path = $this->dir.DIRECTORY_SEPARATOR.$file;
            HolySheetAgent::write(['sheets' => [['name' => $sheet, 'cells' => ['A1' => $sheet]]]], $path);

            return $path;
        };

        $renderer->render($write('workbook-0.xlsx', 'Alpha'), $out);
        $second = $renderer->render($write('workbook-1.xlsx', 'Beta'), $out);
        $this->assertTrue($second->ok, (string) $second->failure);
        $this->assertSame(['Beta'], array_keys($second->sheets));

        // The same name again, with its sheet renamed: the old sheet is gone.
        $again = $renderer->render($write('workbook-1.xlsx', 'Gamma'), $out);
        $this->assertSame(['Gamma'], array_keys($again->sheets));
    }

    /**
     * A deep output directory renders like a shallow one.
     *
     * LibreOffice on Windows crashed (0xC0000409, a stack buffer overrun) once
     * the output directory passed about 117 characters, because its user
     * profile was created INSIDE that directory and the profile's own deep
     * paths overflowed. An experiment naming its directories after the brief
     * crossed the line and every render failed. The profile lives in a short
     * scratch directory now.
     */
    public function test_a_deep_output_directory_renders(): void
    {
        $renderer = $this->renderer();
        $deep = $this->dir.DIRECTORY_SEPARATOR.str_repeat('d', 60).DIRECTORY_SEPARATOR.'exp-20261019-105626-v7-quarterly-revenue-workbook';
        File::ensureDirectoryExists($deep);
        $path = $deep.DIRECTORY_SEPARATOR.'workbook-0.xlsx';
        HolySheetAgent::write(['sheets' => [['name' => 'Q3 2026 Revenue Review', 'cells' => ['A1' => 'Title', 'B2' => 42]]]], $path);

        $rendering = $renderer->render($path, $deep.DIRECTORY_SEPARATOR.'rendered');

        $this->assertTrue($rendering->ok, (string) $rendering->failure);
        $this->assertArrayHasKey('Q3 2026 Revenue Review', $rendering->sheets);
    }

    public function test_formulas_are_recalculated_not_read_from_the_cache(): void
    {
        // A writer can store a WRONG cached result. Plant one -- 999 for SUM(1,2) --
        // and the computed value must still be 3, or the check is reading the
        // writer's claim about the number instead of the number.
        $path = $this->dir.DIRECTORY_SEPARATOR.'stale.xlsx';
        // A BARE string beginning "=" is a formula in holy-sheet; the object form
        // {value: "=..."} is its documented escape for literal text.
        HolySheetAgent::write(['sheets' => [['name' => 'S', 'cells' => ['A1' => '=SUM(1,2)']]]], $path);
        $this->plantCachedValue($path, '999');

        $rendering = $this->renderer()->render($path, $this->dir.DIRECTORY_SEPARATOR.'out');

        $this->assertTrue($rendering->ok, (string) $rendering->failure);
        $this->assertSame(3.0, $rendering->number('S', 'A1'));
    }

    public function test_a_corrupt_file_is_a_render_failure_never_a_verdict(): void
    {
        // Found writing this test: LibreOffice happily renders garbage bytes in a
        // ".docx" as a page of plain TEXT. Unguarded, a corrupt file would reach
        // the reviewer looking like a plain document -- the exact confusion this
        // renderer must never create. So it refuses anything that is not an OOXML
        // package before LibreOffice sees it.
        $path = $this->dir.DIRECTORY_SEPARATOR.'broken.docx';
        file_put_contents($path, 'this is not a zip package');

        $rendering = $this->renderer()->render($path, $this->dir.DIRECTORY_SEPARATOR.'out');

        $this->assertFalse($rendering->ok);
        $this->assertStringContainsString('not an Office Open XML package', (string) $rendering->failure);
        $this->assertSame(0, $rendering->pages);
    }

    public function test_a_zip_that_is_not_an_office_document_is_refused_too(): void
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'just-a-zip.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'a zip, but no [Content_Types].xml');
        $zip->close();

        $rendering = $this->renderer()->render($path, $this->dir.DIRECTORY_SEPARATOR.'out');

        $this->assertFalse($rendering->ok);
        $this->assertStringContainsString('not an Office Open XML package', (string) $rendering->failure);
    }

    public function test_numbers_are_read_through_their_display_format(): void
    {
        // LibreOffice exports percentages as shown ("18.4%") even with "as shown"
        // off, while currency comes out raw. Both must read as the same number a
        // formula produced -- at the precision the format displays.
        $this->assertSame(0.184, Rendering::numeric('18.4%'));
        $this->assertSame(4330400.75, Rendering::numeric('4330400.75'));
        $this->assertSame(1250000.5, Rendering::numeric('1,250,000.50'));
        $this->assertSame(-0.042, Rendering::numeric('-4.2%'));
        $this->assertNull(Rendering::numeric('Growth'));
        $this->assertNull(Rendering::numeric(''));
    }

    public function test_a_missing_libreoffice_says_so_instead_of_failing_the_document(): void
    {
        $rendering = (new ArtifactRenderer('C:/fixture/missing/soffice.com'))->render(__FILE__, $this->dir);

        $this->assertFalse($rendering->ok);
        $this->assertStringContainsString('not available', (string) $rendering->failure);
    }

    public function test_page_counting_ignores_the_page_tree_node(): void
    {
        $pdf = "<< /Type /Pages /Count 2 >>\n<< /Type /Page >>\n<< /Type/Page /Parent 1 0 R >>";

        $this->assertSame(2, ArtifactRenderer::countPages($pdf));
    }

    /** @param list<string> $cells */
    private function containsNumber(array $cells, float $expected): bool
    {
        foreach ($cells as $cell) {
            $n = Rendering::numeric($cell);
            if ($n !== null && abs($n - $expected) < 0.0005) {
                return true;
            }
        }

        return false;
    }

    /** Give A1's formula a cached value, replacing any the writer stored. */
    private function plantCachedValue(string $path, string $value): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $name = 'xl/worksheets/sheet1.xml';
        $xml = (string) $zip->getFromName($name);
        $this->assertStringContainsString('SUM(1,2)', $xml, 'The workbook does not hold the formula this test plants a value for.');

        $xml = preg_replace('#(<f>SUM\(1,2\)</f>)(<v>[^<]*</v>)?#', '$1<v>'.$value.'</v>', $xml, 1, $count);
        $this->assertSame(1, $count, 'Could not plant the cached value.');

        $zip->addFromString($name, (string) $xml);
        $zip->close();
    }
}
