<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Outcome;
use App\Lab\Verdict;

/**
 * Is this a document at all? Machine-checked, no model involved.
 *
 * The structural half of the lab's two verdicts. It answers only questions with
 * a right answer: is the package readable, are the parts a reader refuses to
 * open without present, is every XML part well-formed, and does every
 * relationship point at something that exists.
 *
 * ## Why relationships are followed
 *
 * A dangling relationship is the failure that survives every cheaper check. The
 * package unzips, each part parses, the file is the right size — and the image,
 * the theme or the notes slide it pointed at is not there. Word and Excel
 * usually repair it silently, which is worse than an error: the document opens,
 * something is missing, and nobody is told which.
 *
 * ## Why "it opened" is not the whole verdict
 *
 * It is deliberately NOT this class's job to say whether the document is any
 * good. A perfectly-formed package with no formatting in it passes here and
 * should — that is the semantic reviewer's question, and collapsing the two
 * loses which one failed, which is the only part a reader can act on.
 */
final class StructuralCheck
{
    /** Parts a reader of each kind refuses to open without. */
    private const REQUIRED = [
        DocTools::KIND_WORKBOOK => ['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml'],
        DocTools::KIND_DECK => ['[Content_Types].xml', 'ppt/presentation.xml', 'ppt/theme/theme1.xml'],
        DocTools::KIND_DOCUMENT => ['[Content_Types].xml', 'word/document.xml', 'word/styles.xml'],
    ];

    /** At least one part matching this must exist, or the document has no content. */
    private const CONTENT = [
        DocTools::KIND_WORKBOOK => '/^xl\/worksheets\/sheet\d+\.xml$/',
        DocTools::KIND_DECK => '/^ppt\/slides\/slide\d+\.xml$/',
        DocTools::KIND_DOCUMENT => '/^word\/document\.xml$/',
    ];

    /** @param array<string,string> $parts */
    public function judge(string $kind, array $parts): Verdict
    {
        if ($parts === []) {
            return new Verdict(
                Outcome::Fail,
                'The agent produced no readable package. Either nothing was written, or what was '
                .'written is not a zip.',
                ['the artifact could not be opened'],
            );
        }

        $problems = [];
        $evidence = ['parts: '.count($parts)];

        foreach (self::REQUIRED[$kind] as $required) {
            if (! array_key_exists($required, $parts)) {
                $problems[] = "missing `{$required}` — a reader refuses to open the package without it";
            }
        }

        $contentParts = array_filter(
            array_keys($parts),
            fn (string $name): bool => preg_match(self::CONTENT[$kind], $name) === 1,
        );

        if ($contentParts === []) {
            $problems[] = 'the package carries no content part at all — nothing to render';
        } else {
            $evidence[] = 'content parts: '.count($contentParts);
        }

        foreach ($this->malformed($parts) as $name) {
            $problems[] = "`{$name}` is not well-formed XML";
        }

        foreach ($this->danglingRelationships($parts) as $problem) {
            $problems[] = $problem;
        }

        if ($problems !== []) {
            return new Verdict(
                Outcome::Fail,
                'The package is not a document a reader can open: '.implode('; ', $problems).'.',
                array_merge($evidence, $problems),
            );
        }

        return new Verdict(
            Outcome::Pass,
            'A readable package: every required part present, every part well-formed, every '
            .'relationship resolving.',
            $evidence,
        );
    }

    /**
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private function malformed(array $parts): array
    {
        $bad = [];

        foreach ($parts as $name => $content) {
            if (! str_ends_with($name, '.xml') && ! str_ends_with($name, '.rels')) {
                continue;
            }

            // `libxml_use_internal_errors` rather than letting warnings escape:
            // a malformed part is an expected finding here, not an exception.
            $previous = libxml_use_internal_errors(true);
            libxml_clear_errors();

            $doc = simplexml_load_string($content);
            $failed = $doc === false;

            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            if ($failed) {
                $bad[] = $name;
            }
        }

        return $bad;
    }

    /**
     * Every internal `Target` in every `.rels` part must name a part that exists.
     *
     * External targets are skipped — a hyperlink to a URL is not this check's
     * business, and following one would make the lab's verdict depend on the
     * network.
     *
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private function danglingRelationships(array $parts): array
    {
        $problems = [];

        foreach ($parts as $name => $content) {
            if (! str_ends_with($name, '.rels')) {
                continue;
            }

            preg_match_all('/<Relationship\b[^>]*>/', $content, $matches);

            foreach ($matches[0] as $relationship) {
                if (str_contains($relationship, 'TargetMode="External"')) {
                    continue;
                }

                if (preg_match('/Target="([^"]+)"/', $relationship, $target) !== 1) {
                    continue;
                }

                $resolved = $this->resolveTarget($name, $target[1]);

                if ($resolved !== null && ! array_key_exists($resolved, $parts)) {
                    $problems[] = "`{$name}` points at `{$resolved}`, which is not in the package";
                }
            }
        }

        return $problems;
    }

    /** Resolve a relationship target against the part that declares it. */
    private function resolveTarget(string $relsPart, string $target): ?string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }

        // `word/_rels/document.xml.rels` describes `word/document.xml`, so a
        // relative target resolves against `word/`, not against `word/_rels/`.
        $base = dirname(dirname($relsPart));
        $base = $base === '.' ? '' : $base.'/';

        $path = $base.$target;

        // Collapse `../` rather than leaving it in the key — the package index
        // holds normalised paths, so an unresolved `..` would read as missing.
        while (preg_match('#[^/]+/\.\./#', $path) === 1) {
            $path = preg_replace('#[^/]+/\.\./#', '', $path, 1) ?? $path;
        }

        return str_contains($path, '..') ? null : $path;
    }
}
