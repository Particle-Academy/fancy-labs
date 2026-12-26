<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use FancyCms\Document\PageDoc;
use InvalidArgumentException;
use Prism\Browser\Capture\CapturedPage;

/** Actual rendered images, measurements and code-derived structure, never a transcript. */
final readonly class SiteReviewEvidence
{
    public array $checks;

    public array $documentFacts;

    /** @param list<CapturedPage> $captures  `$doc` is the document these captures render, kept so a review knows which page it judged. */
    public function __construct(public array $doc, public array $captures, public array $assets = [])
    {
        PageDoc::assert($doc, SiteSessions::nodeTypes());
        if (count($captures) !== 3 || ! array_is_list($captures)) {
            self::missing();
        }
        foreach ([375, 768, 1280] as $i => $width) {
            $page = $captures[$i];
            if (! $page instanceof CapturedPage || $page->width !== $width || $page->clipped
                || $page->capturedHeight !== $page->pageHeight || $page->facts === null
                || $page->viewportHeight !== 900 || $page->pageHeight < 900 || $page->pageHeight > 16384
                || $page->facts->scrollWidth < $width || $page->capturedWidth < $width
                || $page->bytes < 24 || $page->bytes > 15 * 1024 * 1024 || $page->image->mimeType() !== 'image/png') {
                self::missing();
            }
            $png = $page->image->rawContent();
            if ($png === null || strlen($png) !== $page->bytes || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                self::missing();
            }
            $size = unpack('Nwidth/Nheight', substr($png, 16, 8));
            if ($size['width'] !== $page->capturedWidth || $size['height'] !== $page->capturedHeight) {
                self::missing();
            }
        }
        $this->checks = PageChecks::check($doc);
        $types = [];
        $absolute = 0;
        $tokenReferences = 0;
        foreach ($doc['nodes'] as $node) {
            $types[$node['type']] = ($types[$node['type']] ?? 0) + 1;
            $isAbsolute = false;
            foreach ($node['style'] ?? [] as $style) {
                $isAbsolute = $isAbsolute || ($style['position'] ?? null) === 'absolute';
                foreach ($style as $value) {
                    if (is_string($value) && str_contains($value, 'var(--cms-')) {
                        $tokenReferences++;
                    }
                }
            }
            $absolute += (int) $isAbsolute;
        }
        ksort($types);
        $this->documentFacts = ['node_types' => $types, 'absolute_positioned_nodes' => $absolute, 'theme_token_references' => $tokenReferences];
    }

    public function images(): array
    {
        return array_column($this->captures, 'image');
    }

    public function measured(): array
    {
        $out = [];
        foreach ($this->captures as $page) {
            $out[$page->width] = [
                'viewportWidth' => $page->width, 'scrollWidth' => $page->facts->scrollWidth,
                'pageHeight' => $page->pageHeight, 'capturedHeight' => $page->capturedHeight,
                'capturedWidth' => $page->capturedWidth,
                'smallTargets' => $page->facts->smallTargets, 'smallTargetsTotal' => $page->facts->smallTargetsTotal,
            ];
        }

        return $out;
    }

    private static function missing(): never
    {
        throw new InvalidArgumentException('Three complete measured site captures are required.');
    }
}
