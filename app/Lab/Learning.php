<?php

declare(strict_types=1);

namespace App\Lab;

use Illuminate\Support\Str;

/**
 * A 0L — a finding that outlives the run that produced it.
 *
 * The format is **Prism's**, from `prism-parity` decision
 * `0017-the-0l-report-format.md`, adopted rather than re-invented so two estates
 * cite one file instead of maintaining two that drift.
 *
 * ```markdown
 * ---
 * id: 0L-0001
 * title: <one specific line>
 * filed_by: <the agent that filed it>
 * filed_at: <ISO 8601>
 * languages: [php, py, ts]
 * severity: info | notable | urgent
 * ---
 *
 * # 0L-0001 — <title>
 *
 * ## What was learned
 * ## Evidence
 * ## Why it matters to the ecosystem
 * ## What should change      (optional)
 * ```
 *
 * ## The three rules that are not decoration
 *
 * **Evidence is separate from the finding.** A claim without the outputs that
 * produced it cannot be re-checked; outputs without a claim have not been
 * understood by the agent that filed them. Both, or it is not a 0L.
 *
 * **"Why it matters" is ENFORCED IN CODE.** {@see self::write()} throws rather
 * than writing a file with that section empty. It is the section an agent in a
 * hurry leaves blank, and an empty heading reads as "nobody thought about this",
 * which is worse than no file at all. Prism's store throws for the same reason
 * and said it was the one thing to take if we took nothing else.
 *
 * **The next id comes from the FILES, not a table.** A rebuilt database must not
 * be able to reissue an id that already exists on disk. The file is written
 * first and is authoritative; a row pointing at a file that does not exist is
 * worse than no row.
 *
 * ## What earns one
 *
 * The finding outlives its run. Not a routine pass, not anything unsupportable
 * by evidence. The value of the channel is that a 0L arriving is worth reading,
 * and that survives exactly as long as they stay rare — so the lab files one for
 * a defect, a surprise, or a gap, and files nothing at all for a scenario that
 * simply worked.
 */
final class Learning
{
    public const SEVERITY_INFO = 'info';

    public const SEVERITY_NOTABLE = 'notable';

    public const SEVERITY_URGENT = 'urgent';

    /**
     * @param  list<string>  $languages  what the finding is ABOUT, not who filed it
     * @param  list<string>  $evidence
     */
    public function __construct(
        public readonly string $title,
        public readonly string $whatWasLearned,
        public readonly array $evidence,
        public readonly string $whyItMatters,
        /**
         * WHEN the evidence was gathered — which is not when it was filed.
         *
         * Prism's amendment to 0017, from judging their first real 0L: a
         * finding read a tool's output correctly and was FALSE eleven hours
         * later, because the fact underneath it had changed. Nothing was
         * broken; the finding simply outlived what it stood on.
         *
         * `filed_at` does not cover this. It records when the agent WROTE, not
         * when it LOOKED, and theirs were eleven hours apart. This lab has
         * three distinct moments — the expectation is written, the run happens,
         * the review reads the result — so a single timestamp on the file
         * cannot say which one an observation belongs to.
         *
         * A 0L exists BECAUSE it should outlive its run. An observation meant
         * to be re-read months later, with no record of when it was taken, is a
         * claim about the present tense of a moment nobody can identify.
         */
        public readonly ?\DateTimeInterface $observedAt = null,
        public readonly ?string $whatShouldChange = null,
        public readonly string $severity = self::SEVERITY_INFO,
        public readonly array $languages = ['php'],
        public readonly string $filedBy = 'flabs',
    ) {}

    /** Where 0Ls live. The file is the record; anything else is an index of it. */
    public static function directory(): string
    {
        return (string) config('lab.learnings_path', base_path('.ai/learnings'));
    }

    /**
     * Write the 0L and return its path.
     *
     * `$now` is passed in rather than read from the clock so a caller can make
     * a run reproducible.
     */
    public function write(\DateTimeInterface $now): string
    {
        $why = trim($this->whyItMatters);

        if ($why === '') {
            // ENFORCED, not left to the filer. An empty "why it matters" reads
            // as "nobody thought about this", which is worse than no file.
            throw new \InvalidArgumentException(
                'A 0L must say why it matters to the ecosystem. That section is the one an agent '
                .'in a hurry leaves blank, so it is enforced here rather than trusted.'
            );
        }

        if ($this->evidence === []) {
            throw new \InvalidArgumentException(
                'A 0L must carry evidence. A claim without the outputs that produced it cannot be '
                .'re-checked, and re-checkability is the whole value of the record.'
            );
        }

        $dir = self::directory();
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $id = self::nextId();
        $slug = Str::slug(Str::limit($this->title, 60, ''));
        $path = $dir.'/'.$id.'-'.$slug.'.md';

        file_put_contents($path, $this->render($id, $now));

        return $path;
    }

    private function render(string $id, \DateTimeInterface $now): string
    {
        $lines = [
            '---',
            'id: '.$id,
            'title: '.$this->yamlScalar($this->title),
            'filed_by: '.$this->filedBy,
            'filed_at: '.$now->format(\DateTimeInterface::ATOM),
            'observed_at: '.($this->observedAt ?? $now)->format(\DateTimeInterface::ATOM),
            'languages: ['.implode(', ', $this->languages).']',
            'severity: '.$this->severity,
            '---',
            '',
            '# '.$id.' — '.$this->title,
            '',
            '## What was learned',
            '',
            trim($this->whatWasLearned),
            '',
            '## Evidence',
            '',
        ];

        foreach ($this->evidence as $item) {
            $lines[] = '- '.$item;
        }

        $lines[] = '';
        $lines[] = '## Why it matters to the ecosystem';
        $lines[] = '';
        $lines[] = trim($this->whyItMatters);

        if ($this->whatShouldChange !== null && trim($this->whatShouldChange) !== '') {
            $lines[] = '';
            $lines[] = '## What should change';
            $lines[] = '';
            $lines[] = trim($this->whatShouldChange);
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * The next id, derived from the FILES on disk.
     *
     * Never from a database. A rebuilt table must not be able to reissue an id
     * that already exists on disk — cheap to do now, annoying to retrofit, and
     * Prism flagged it as exactly that.
     */
    private static function nextId(): string
    {
        $dir = self::directory();
        $highest = 0;

        foreach (glob($dir.'/0L-*.md') ?: [] as $file) {
            if (preg_match('/0L-(\d+)/', basename($file), $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return sprintf('0L-%04d', $highest + 1);
    }

    /** Quote a title only when YAML would otherwise misread it. */
    private function yamlScalar(string $value): string
    {
        if (preg_match('/^[\w][\w \-\.\/\(\)\+,]*$/u', $value) === 1) {
            return $value;
        }

        return '"'.str_replace('"', '\"', $value).'"';
    }
}
