<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Docs\ArtifactRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Hand over a document a lane produced -- whole, rendered, or part by part.
 *
 * A verdict is an opinion; the file is evidence. Being able to open it is most
 * of what makes a finding actionable, and asking someone to go digging in
 * `storage/` is how a finding stops being read.
 *
 * ## Everything served here was written by a model
 *
 * So every response is treated as hostile content aimed at a person's browser:
 *
 *  - only document files are served from a run, by basename, and the resolved
 *    path must still sit inside the artifacts directory;
 *  - every response carries `nosniff` and a `sandbox` CSP, so a part that is
 *    really HTML cannot run even if someone opens its URL directly;
 *  - package parts are looked up by EXACT zip entry name, never as a path;
 *  - only raster images are served as images. SVG can carry script, so it is a
 *    download, and everything textual is `text/plain`;
 *  - a part's size is read from the zip directory BEFORE it is inflated, so a
 *    few kilobytes that expand to gigabytes are refused, not decompressed.
 */
final class ArtifactController extends Controller
{
    /** The document types a lane writes, and the only files a run serves. */
    private const DOCUMENTS = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /** Parts shown as text. */
    private const TEXT_PARTS = ['xml', 'rels', 'txt', 'csv', 'json', 'vml'];

    /** Parts shown as images: raster only. */
    private const IMAGE_PARTS = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
    ];

    /** The largest part shown in a viewer, uncompressed. */
    private const MAX_PART_BYTES = 2 * 1024 * 1024;

    /** A package with more entries than this is not one a lane wrote. */
    private const MAX_ENTRIES = 5000;

    /** Inert: cannot be sniffed into HTML, cannot run script if opened directly. */
    private const INERT = [
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    public function show(string $run, string $name): BinaryFileResponse|Response
    {
        $path = $this->documentPath($run, $name);
        if ($path === null) {
            return response('No such artifact in this run.', 404);
        }

        return response()->download($path, basename($path), [
            'Content-Type' => self::DOCUMENTS[strtolower(pathinfo($path, PATHINFO_EXTENSION))],
            ...self::INERT,
        ]);
    }

    /** Every part of the package, and what a viewer may do with each. */
    public function parts(string $run, string $name): JsonResponse|Response
    {
        $path = $this->documentPath($run, $name);
        if ($path === null) {
            return response('No such artifact in this run.', 404);
        }

        $zip = $this->open($path);
        if ($zip === null) {
            return response()->json(['error' => 'This file is not a readable Office package, so it has no parts to show.'], 422, self::INERT);
        }

        $parts = [];
        for ($i = 0; $i < min($zip->numFiles, self::MAX_ENTRIES); $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || str_ends_with($stat['name'], '/')) {
                continue;
            }
            $parts[] = [
                'name' => $stat['name'],
                'size' => $stat['size'],
                'view' => $this->viewFor($stat['name'], $stat['size']),
            ];
        }
        $truncated = $zip->numFiles > self::MAX_ENTRIES;
        $zip->close();

        return response()->json(['parts' => $parts, 'truncated' => $truncated], 200, self::INERT);
    }

    /** One part of the package, in a type that cannot run. */
    public function part(Request $request, string $run, string $name): Response
    {
        $path = $this->documentPath($run, $name);
        if ($path === null) {
            return response('No such artifact in this run.', 404);
        }

        $zip = $this->open($path);
        if ($zip === null) {
            return response('This file is not a readable Office package.', 422, self::INERT);
        }

        // By exact entry name: the archive is the namespace, never the disk.
        $stat = $zip->statName((string) $request->query('path', ''));
        if ($stat === false) {
            $zip->close();

            return response('No such part in this package.', 404, self::INERT);
        }
        $view = $this->viewFor($stat['name'], $stat['size']);
        if ($view === 'too-large') {
            $zip->close();

            return response('This part is too large to show ('.$stat['size'].' bytes uncompressed).', 413, self::INERT);
        }

        $bytes = (string) $zip->getFromIndex($stat['index'], self::MAX_PART_BYTES + 1);
        $zip->close();
        $ext = strtolower(pathinfo($stat['name'], PATHINFO_EXTENSION));
        $filename = basename($stat['name']);

        return match ($view) {
            'text' => response($bytes, 200, ['Content-Type' => 'text/plain; charset=utf-8', ...self::INERT]),
            'image' => response($bytes, 200, ['Content-Type' => self::IMAGE_PARTS[$ext], 'Content-Disposition' => 'inline', ...self::INERT]),
            default => response($bytes, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="'.addcslashes($filename, '"\\').'"',
                ...self::INERT,
            ]),
        };
    }

    /**
     * The document as the rubric reviewer sees it: rendered to PDF by
     * LibreOffice, once, then served from the run.
     */
    public function rendered(string $run, string $name): BinaryFileResponse|Response
    {
        $path = $this->documentPath($run, $name);
        if ($path === null) {
            return response('No such artifact in this run.', 404);
        }

        $stem = pathinfo($path, PATHINFO_FILENAME);
        $outDir = dirname($path).DIRECTORY_SEPARATOR.'rendered'.DIRECTORY_SEPARATOR.$stem;
        $pdf = $outDir.DIRECTORY_SEPARATOR.$stem.'.pdf';

        if (! is_file($pdf)) {
            // The input check comes first: a corrupt file is the client's error
            // whether or not a renderer is installed here.
            if (! ArtifactRenderer::isOoxmlPackage($path)) {
                return response('This file is not an Office package, so there is nothing to render.', 422, self::INERT);
            }
            $renderer = ArtifactRenderer::fromConfig();
            if (! $renderer->available()) {
                return response('LibreOffice is not installed here, so this document cannot be rendered.', 503, self::INERT);
            }

            // One render at a time per document: two viewers opening the same
            // tab must not race two LibreOffice processes onto one output.
            $rendering = Cache::lock('render:'.sha1($path), 180)->block(170, static fn () => is_file($pdf) ? null : $renderer->render($path, $outDir));
            if ($rendering !== null && ! $rendering->ok) {
                return response('The document did not render: '.$rendering->failure, 422, self::INERT);
            }
        }

        return response()->file($pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$stem.'.pdf"',
            // No CSP sandbox here: browsers refuse to run their PDF viewer in a
            // sandboxed document. nosniff still pins it to application/pdf.
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    /**
     * A document file in a run, or null.
     *
     * Addressed by the lane's ARTIFACT DIRECTORY, recorded on its report, never
     * rebuilt: `Artifacts` names a fresh directory per instance, so a route that
     * asked the container for one looked in a brand-new empty directory and
     * every download 404'd. Basename on BOTH segments -- they come from a URL --
     * and the resolved path must still be inside the artifacts root.
     */
    private function documentPath(string $run, string $name): ?string
    {
        $root = realpath(storage_path('app/lab-artifacts'));
        $name = basename($name);
        $run = basename($run);
        if ($root === false || $run === '' || $run === '.' || $run === '..' || ! isset(self::DOCUMENTS[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
            return null;
        }

        $path = realpath($root.DIRECTORY_SEPARATOR.$run.DIRECTORY_SEPARATOR.$name);
        if ($path === false || ! is_file($path) || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }

    private function open(string $path): ?ZipArchive
    {
        $zip = new ZipArchive;

        return $zip->open($path, ZipArchive::RDONLY) === true ? $zip : null;
    }

    /** What a viewer may do with a part: text, image, download, or too-large. */
    private function viewFor(string $name, int $size): string
    {
        if ($size > self::MAX_PART_BYTES) {
            return 'too-large';
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($name === '[Content_Types].xml' || in_array($ext, self::TEXT_PARTS, true)) {
            return 'text';
        }

        return isset(self::IMAGE_PARTS[$ext]) ? 'image' : 'download';
    }
}
