<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Renders an artifact the way a person would see it: a PDF, through headless
 * LibreOffice. And, for a workbook, the values its formulas actually compute.
 *
 * Until this existed the lab judged documents from their XML alone, so anything
 * only visible when the file is OPENED -- text off the slide, a clipped table, a
 * heading stranded at the bottom of a page -- could not be seen. The "premium"
 * deck control once had every text box ~100 slide-widths off the page and passed
 * every XML check; this is the instrument that would have shown it.
 *
 * LibreOffice is a PREVIEW, not Word, Excel or PowerPoint. Where it is known to
 * differ (see the spreadsheet-oracle notes) the difference is recorded as a
 * ruling, never silently followed.
 *
 * Each render gets its own profile directory: concurrent renders would otherwise
 * fight over one user profile's lock, and the recalculation setting below must
 * be in force for THIS run, not depend on someone's desktop install.
 */
final class ArtifactRenderer
{
    /** CSV filter: comma, ", UTF-8, from line 1, en-US, raw values (not as shown), every sheet. */
    private const CSV_FILTER = 'csv:Text - txt - csv (StarCalc):44,34,76,1,,1033,false,true,false,false,false,-1';

    public function __construct(
        private readonly string $soffice,
        private readonly int $timeoutSeconds = 120,
    ) {}

    public static function fromConfig(): self
    {
        return new self((string) config('lab.renderer.soffice'), (int) config('lab.renderer.timeout', 120));
    }

    /** Whether LibreOffice can be run at all here. */
    public function available(): bool
    {
        return $this->soffice !== '' && (is_file($this->soffice) || $this->onPath($this->soffice));
    }

    /**
     * Render `$artifactPath` (a .docx / .xlsx / .pptx) into `$outDir`.
     *
     * Never throws: a render that fails is a FACT about the artifact or the
     * environment, reported as one -- and never as "the document is plain".
     */
    public function render(string $artifactPath, string $outDir): Rendering
    {
        if (! $this->available()) {
            return Rendering::failed('LibreOffice is not available here (lab.renderer.soffice = "'.$this->soffice.'").');
        }
        if (! is_file($artifactPath)) {
            return Rendering::failed('There is no artifact at '.$artifactPath.' to render.');
        }
        // LibreOffice renders garbage bytes in a ".docx" as a page of plain TEXT
        // rather than refusing them, so a corrupt file would reach a reviewer
        // looking like a plain document. Refuse anything that is not an OOXML
        // package before LibreOffice sees it.
        if (! self::isOoxmlPackage($artifactPath)) {
            return Rendering::failed('The artifact is not an Office Open XML package (no readable zip with [Content_Types].xml), so there is nothing to render.');
        }

        // Both paths are made absolute before LibreOffice sees them. A relative
        // profile path makes an unparseable -env:UserInstallation URL, and
        // LibreOffice answers that with a MODAL dialog ("bootstrap.ini is
        // corrupt") on the person's desktop, then exits 1 with no output.
        File::ensureDirectoryExists($outDir);
        $outDir = (string) realpath($outDir);
        $artifactPath = (string) realpath($artifactPath);
        $profile = self::profilePath();

        try {
            $this->writeProfile($profile);

            $pdf = $this->convert($artifactPath, $outDir, 'pdf', $profile);
            if ($pdf['error'] !== null) {
                return Rendering::failed($pdf['error']);
            }
            $pdfPath = $outDir.DIRECTORY_SEPARATOR.pathinfo($artifactPath, PATHINFO_FILENAME).'.pdf';
            if (! is_file($pdfPath) || filesize($pdfPath) === 0) {
                return Rendering::failed('LibreOffice finished but wrote no PDF -- the file may be unreadable to it. Output: '.$pdf['output']);
            }

            $sheets = [];
            if (strtolower(pathinfo($artifactPath, PATHINFO_EXTENSION)) === 'xlsx') {
                $csvDir = $outDir.DIRECTORY_SEPARATOR.'computed';
                File::ensureDirectoryExists($csvDir);
                // A previous render of the same name may have had other sheets.
                foreach (self::sheetFiles($csvDir, pathinfo($artifactPath, PATHINFO_FILENAME)) as $stale) {
                    @unlink($stale);
                }
                $csv = $this->convert($artifactPath, $csvDir, self::CSV_FILTER, $profile);
                if ($csv['error'] !== null) {
                    return Rendering::failed('The PDF rendered but the computed values could not be read: '.$csv['error']);
                }
                $sheets = $this->readSheets($csvDir, pathinfo($artifactPath, PATHINFO_FILENAME));
            }

            return Rendering::rendered($pdfPath, self::countPages((string) file_get_contents($pdfPath)), $sheets);
        } catch (Throwable $e) {
            return Rendering::failed('Rendering threw: '.$e::class.': '.$e->getMessage());
        } finally {
            File::deleteDirectory($profile);
        }
    }

    /**
     * One PNG per page of the rendered document, in page order; empty when it
     * cannot be rendered. At most `$maxPages`.
     *
     * Two LibreOffice calls per page: the document is exported to a ONE-page
     * PDF with the PDF filter's PageRange option, then that PDF to PNG. The PNG
     * filter's own PageNumber option is ignored -- every page came back as page
     * 1 -- and nothing here may assume an option works without a test that
     * would fail if it did not.
     *
     * @return list<string>
     */
    public function pageImages(string $artifactPath, string $outDir, int $maxPages = 30): array
    {
        $rendering = $this->render($artifactPath, $outDir);
        if (! $rendering->ok) {
            return [];
        }

        $filter = match (strtolower(pathinfo($artifactPath, PATHINFO_EXTENSION))) {
            'xlsx' => 'calc_pdf_Export',
            'pptx' => 'impress_pdf_Export',
            default => 'writer_pdf_Export',
        };
        $outDir = (string) realpath($outDir);
        $artifactPath = (string) realpath($artifactPath);
        $stem = pathinfo($artifactPath, PATHINFO_FILENAME);
        $profile = self::profilePath();
        $images = [];

        try {
            $this->writeProfile($profile);
            for ($page = 1; $page <= min($rendering->pages, $maxPages); $page++) {
                $pageDir = $outDir.DIRECTORY_SEPARATOR.'page-'.$page;
                File::ensureDirectoryExists($pageDir);
                $options = '{"PageRange":{"type":"string","value":"'.$page.'"}}';
                if ($this->convert($artifactPath, $pageDir, 'pdf:'.$filter.':'.$options, $profile)['error'] !== null) {
                    break;
                }
                $onePage = $pageDir.DIRECTORY_SEPARATOR.$stem.'.pdf';
                if ($this->convert($onePage, $pageDir, 'png', $profile)['error'] !== null || ! is_file($pageDir.DIRECTORY_SEPARATOR.$stem.'.png')) {
                    break;
                }
                $png = $outDir.DIRECTORY_SEPARATOR.'page-'.$page.'.png';
                rename($pageDir.DIRECTORY_SEPARATOR.$stem.'.png', $png);
                File::deleteDirectory($pageDir);
                $images[] = $png;
            }
        } finally {
            File::deleteDirectory($profile);
        }

        return $images;
    }

    /** A readable zip that declares its content types: the minimum of an OOXML package. */
    public static function isOoxmlPackage(string $path): bool
    {
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        $hasTypes = $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();

        return $hasTypes;
    }

    /** Pages in a PDF: page objects, not the page-tree node. */
    public static function countPages(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $pdf);
    }

    /** @return array{error: ?string, output: string} */
    private function convert(string $artifact, string $outDir, string $target, string $profile): array
    {
        $result = Process::timeout($this->timeoutSeconds)->run([
            $this->soffice,
            '-env:UserInstallation='.$this->fileUrl($profile),
            '--headless',
            '--norestore',
            '--nolockcheck',
            '--convert-to',
            $target,
            '--outdir',
            $outDir,
            $artifact,
        ]);

        $output = trim($result->output()."\n".$result->errorOutput());

        return [
            'error' => $result->successful() ? null : 'LibreOffice exited '.$result->exitCode().': '.$output,
            'output' => $output,
        ];
    }

    /**
     * A profile that RECALCULATES every formula on load.
     *
     * Without it LibreOffice may show a workbook's cached values, which a writer
     * can get wrong or omit -- and a check reading cached values would be
     * measuring the writer's claim about the numbers rather than the numbers.
     * 0 = always recalculate.
     *
     * Macros are switched off outright: every file rendered here was written by
     * a model, and the viewer renders on demand. Defence in depth -- the lab
     * only serves .xlsx/.pptx/.docx, which carry no macros LibreOffice runs --
     * and CONFIGURED rather than measured: no test opens a macro document.
     */
    private function writeProfile(string $profile): void
    {
        File::ensureDirectoryExists($profile.DIRECTORY_SEPARATOR.'user');
        File::put($profile.DIRECTORY_SEPARATOR.'user'.DIRECTORY_SEPARATOR.'registrymodifications.xcu', <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
        <item oor:path="/org.openoffice.Office.Calc/Formula/Load"><prop oor:name="OOXMLRecalcMode" oor:op="fuse"><value>0</value></prop></item>
        <item oor:path="/org.openoffice.Office.Calc/Formula/Load"><prop oor:name="ODFRecalcMode" oor:op="fuse"><value>0</value></prop></item>
        <item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop></item>
        <item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop></item>
        </oor:items>
        XML);
    }

    /**
     * Each sheet's computed cells, as LibreOffice exported them: one CSV per
     * sheet, named "<file>-<Sheet>.csv" (or just "<file>.csv" for a lone sheet).
     *
     * @return array<string, list<list<string>>>
     */
    private function readSheets(string $csvDir, string $base): array
    {
        $sheets = [];
        foreach (self::sheetFiles($csvDir, $base) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $sheet = str_starts_with($name, $base.'-') ? substr($name, strlen($base) + 1) : $name;
            $rows = [];
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $rows[] = array_map(static fn ($v): string => (string) $v, $row);
            }
            fclose($handle);
            $sheets[$sheet] = $rows;
        }

        return $sheets;
    }

    /**
     * The CSVs that belong to ONE rendered file: "<base>.csv" or
     * "<base>-<Sheet>.csv". Never every CSV in the folder -- other workbooks
     * rendered into the same directory leave theirs there too.
     *
     * @return list<string>
     */
    /**
     * A fresh LibreOffice user profile directory, in a SHORT scratch location.
     *
     * It lived inside the output directory, and LibreOffice on Windows crashes
     * (0xC0000409, a stack buffer overrun) once that path passes about 117
     * characters: the profile's own deep paths overflow. Every render then
     * failed as "LibreOffice exited -1073740791" with no output at all.
     */
    private static function profilePath(): string
    {
        return rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'flp-'.bin2hex(random_bytes(4));
    }

    private static function sheetFiles(string $csvDir, string $base): array
    {
        return array_values(array_filter(
            glob($csvDir.DIRECTORY_SEPARATOR.'*.csv') ?: [],
            static function (string $file) use ($base): bool {
                $name = pathinfo($file, PATHINFO_FILENAME);

                return $name === $base || str_starts_with($name, $base.'-');
            },
        ));
    }

    private function fileUrl(string $path): string
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);

        return 'file:///'.ltrim($path, '/');
    }

    private function onPath(string $binary): bool
    {
        if (str_contains($binary, '/') || str_contains($binary, DIRECTORY_SEPARATOR)) {
            return false;
        }
        $finder = PHP_OS_FAMILY === 'Windows' ? ['where', $binary] : ['which', $binary];

        return Process::run($finder)->successful();
    }
}
