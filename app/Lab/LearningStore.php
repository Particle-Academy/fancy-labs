<?php

declare(strict_types=1);

namespace App\Lab;

/**
 * Reading, annotating and dismissing 0L reports.
 *
 * ## Why a human must be able to dismiss one
 *
 * The lab files a 0L when a run teaches something that outlives it. It is a
 * model deciding what was interesting, and it will sometimes be wrong — a
 * scenario worded badly, an expectation too strict, a run that failed for an
 * environmental reason nobody has fixed yet.
 *
 * Left alone, those accumulate, and **a channel full of noise stops being read
 * exactly when the next real finding arrives.** Prism's own note on the format
 * says it: a 0L is worth reading as long as they stay rare. Rare is not a
 * property of the filer, it is maintained by someone with the authority to say
 * "not this one".
 *
 * ## Dismissed, never deleted
 *
 * A dismissal is recorded in the file's own frontmatter with a reason and a
 * timestamp. The finding stays on disk and stays readable.
 *
 * Deleting would destroy the evidence for a judgement that might itself be
 * wrong, and it would let the same finding be re-filed next run with nothing to
 * show it had been considered. A dismissed 0L answers "did anyone look at
 * this?" — an absent one cannot.
 *
 * ## The file is authoritative
 *
 * Annotations and dismissals are written into the markdown, not into a table
 * beside it. A row pointing at a file that disagrees with it is worse than no
 * row, and the file is the thing a human reads, greps and commits.
 */
final class LearningStore
{
    /**
     * Every 0L on disk, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        $dir = Learning::directory();

        if (! is_dir($dir)) {
            return [];
        }

        $out = [];

        foreach (array_reverse(glob($dir.'/0L-*.md') ?: []) as $file) {
            $out[] = $this->read($file);
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $learning) {
            if ($learning['id'] === $id) {
                return $learning;
            }
        }

        return null;
    }

    /**
     * Record a human's note on a finding.
     *
     * Appended under its own heading rather than edited into the body: the
     * agent's account and a person's response are different claims by different
     * authors, and merging them loses which is which.
     */
    public function annotate(string $id, string $note): bool
    {
        $learning = $this->find($id);

        if ($learning === null || trim($note) === '') {
            return false;
        }

        $body = rtrim($learning['body'], "\n");
        $stamp = (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM);

        $body .= "\n\n## Operator note — ".$stamp."\n\n".trim($note)."\n";

        file_put_contents($learning['path'], $this->withFrontmatter($body, 'annotated', $stamp));

        return true;
    }

    /**
     * Mark a finding dismissed, with a reason.
     *
     * The reason is required. A dismissal with no reason is indistinguishable
     * from one nobody thought about, and six months later that is the same
     * thing — which is the failure this whole lab keeps finding in other places.
     */
    public function dismiss(string $id, string $reason): bool
    {
        $learning = $this->find($id);

        if ($learning === null || trim($reason) === '') {
            return false;
        }

        $stamp = (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM);

        $body = rtrim($learning['body'], "\n")
            ."\n\n## Dismissed — ".$stamp."\n\n".trim($reason)."\n";

        $body = $this->withFrontmatter($body, 'dismissed', $stamp);
        $body = $this->withFrontmatter($body, 'dismissed_reason', $this->yamlScalar(trim($reason)));

        file_put_contents($learning['path'], $body);

        return true;
    }

    /**
     * Record that a review was ASKED FOR, in the file itself.
     *
     * Written before the message is attempted, so "asked for and not
     * delivered" is a visible state. If the DM were the only record, a failed
     * send would look exactly like never having asked — and the person who
     * asked would have no way to tell which happened.
     */
    public function markForReview(string $id, ?string $note = null): bool
    {
        $learning = $this->find($id);

        if ($learning === null) {
            return false;
        }

        $stamp = (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM);
        $body = $this->withFrontmatter($learning['body'], 'review_requested', $stamp);

        if ($note !== null && trim($note) !== '') {
            $body = rtrim($body, '
').'

## Sent for review — '.$stamp.'

'.trim($note).'
';
        }

        file_put_contents($learning['path'], $body);

        return true;
    }

    /** Undo a dismissal — a judgement can be wrong in both directions. */
    public function restore(string $id): bool
    {
        $learning = $this->find($id);

        if ($learning === null) {
            return false;
        }

        $body = preg_replace('/^dismissed(_reason)?:.*$\n/m', '', $learning['body']) ?? $learning['body'];

        file_put_contents($learning['path'], $body);

        return true;
    }

    /** @return array<string,mixed> */
    private function read(string $file): array
    {
        $body = (string) file_get_contents($file);
        $split = $this->split($body);

        return [
            'id' => $this->frontmatter($body, 'id') ?? basename($file, '.md'),
            'title' => $this->frontmatter($body, 'title') ?? '',
            'severity' => $this->frontmatter($body, 'severity') ?? 'info',
            'filedAt' => $this->frontmatter($body, 'filed_at') ?? '',
            'observedAt' => $this->frontmatter($body, 'observed_at'),
            'languages' => $this->frontmatter($body, 'languages'),
            'dismissed' => $this->frontmatter($body, 'dismissed') !== null,
            'dismissedReason' => $this->frontmatter($body, 'dismissed_reason'),
            'annotated' => $this->frontmatter($body, 'annotated') !== null,
            'reviewRequested' => $this->frontmatter($body, 'review_requested'),
            'file' => basename($file),
            'path' => $file,

            // SPLIT BY AUTHOR, not just returned whole.
            //
            // The finding is written by the agent; the notes and the dismissal
            // are written by a person. Handed over as one blob they render as
            // one voice, and a reader cannot tell the machine's account from the
            // human's response to it -- which is the distinction the whole
            // annotate/dismiss feature exists to record.
            'content' => $split['content'],
            'notes' => $split['notes'],
            'dismissal' => $split['dismissal'],

            // Kept for anyone who wants the file exactly as it sits on disk.
            'body' => $body,
        ];
    }

    /**
     * Separate the agent's finding from the human's additions.
     *
     * Frontmatter is stripped too — it is metadata the UI renders as chips, and
     * leaving it in the prose is most of why a finding reads as a wall of text.
     *
     * @return array{content:string, notes:list<array{at:string,text:string}>, dismissal:?array{at:string,text:string}}
     */
    private function split(string $body): array
    {
        // Frontmatter: the FIRST `---` block only. It is metadata the UI
        // renders as chips, and leaving it in the prose is most of why a
        // finding reads as a wall of text.
        $content = preg_replace('/\A---\n.*?\n---\n/s', '', $body, 1) ?? $body;

        $notes = [];
        $dismissal = null;

        // Human sections carry a timestamped heading, so they lift back out
        // without a second store to keep in step with the file.
        $note = '/^## Operator note . (\S+)\n\n(.*?)(?=\n## |\z)/msu';
        $gone = '/^## Dismissed . (\S+)\n\n(.*?)(?=\n## |\z)/msu';

        if (preg_match_all($note, $content, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $notes[] = ['at' => $match[1], 'text' => trim($match[2])];
            }
        }

        if (preg_match($gone, $content, $m) === 1) {
            $dismissal = ['at' => $m[1], 'text' => trim($m[2])];
        }

        $strip = '/^## (?:Operator note|Dismissed) . \S+\n\n.*?(?=\n## |\z)/msu';
        $content = preg_replace($strip, '', $content) ?? $content;

        return [
            'content' => trim($content),
            'notes' => $notes,
            'dismissal' => $dismissal,
        ];
    }

    /**
     * Set or replace a frontmatter key, preserving everything else.
     *
     * Rewriting the whole block would drop any key this class does not know
     * about — including ones a future format adds — so only the named line is
     * touched.
     */
    private function withFrontmatter(string $body, string $key, string $value): string
    {
        $line = $key.': '.$value;

        if (preg_match('/^'.preg_quote($key, '/').':.*$/m', $body) === 1) {
            return (string) preg_replace('/^'.preg_quote($key, '/').':.*$/m', $line, $body);
        }

        // Inserted before the closing `---` of the frontmatter block, which is
        // the SECOND `---` in the file. Appending at the end of the document
        // would put it in the prose where nothing parses it.
        $first = strpos($body, "---\n");

        if ($first === false) {
            return $body;
        }

        $second = strpos($body, "\n---\n", $first + 4);

        if ($second === false) {
            return $body;
        }

        return substr($body, 0, $second + 1).$line."\n".substr($body, $second + 1);
    }

    private function frontmatter(string $body, string $key): ?string
    {
        if (preg_match('/^'.preg_quote($key, '/').':\s*(.+)$/m', $body, $m) === 1) {
            return trim($m[1], " \t\"");
        }

        return null;
    }

    private function yamlScalar(string $value): string
    {
        $value = str_replace(["\n", "\r"], ' ', $value);

        return preg_match('/^[\w][\w \-\.\/\(\),]*$/u', $value) === 1
            ? $value
            : '"'.str_replace('"', '\"', $value).'"';
    }
}
