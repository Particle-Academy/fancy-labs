<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Tests\LabTest;
use App\Lab\Verdict;

final readonly class SiteRunReport
{
    public function __construct(
        public LabTest $test,
        public Verdict $structural,
        public SiteVerdict $review,
        public array $checks,
        public ?string $revision,
        public array $captures,
        public array $costs,
        public array $stack = [],
        /**
         * The premium-reference target ({@see ReferenceTarget::measure()}) a
         * BUILDER page is held to (owner ruling q_940013cf). Null for a hand-built
         * control, which keeps the fixed anchor bar.
         */
        public ?array $target = null,
    ) {}

    public function semantic(): Verdict
    {
        if ($this->target !== null) {
            return match (ReferenceTarget::meets($this->review, $this->target)) {
                true => Verdict::pass($this->review->summary),
                false => Verdict::fail($this->review->summary, $this->review->gatesHit),
                null => Verdict::unknown($this->review->judged
                    ? 'Not compared with the premium reference: '.($this->target['why_unmeasured'] ?? 'the target is not measured.')
                    : ($this->review->notJudgedBecause ?? 'The page was not judged.')),
            };
        }

        return match ($this->review->professional()) {
            true => Verdict::pass($this->review->summary),
            false => Verdict::fail($this->review->summary, $this->review->gatesHit),
            null => Verdict::unknown($this->review->notJudgedBecause ?? 'The page was not judged.'),
        };
    }

    public function isClean(): bool
    {
        return $this->structural->passed() && $this->semantic()->passed();
    }

    public function toArray(): array
    {
        $shape = static fn (Verdict $v): array => ['outcome' => $v->outcome->value, 'reasoning' => $v->reasoning, 'evidence' => $v->evidence];

        return [
            'test' => $this->test->id, 'title' => $this->test->title, 'kind' => 'site', 'package' => 'particle-academy/fancy-cms',
            'structural' => $shape($this->structural), 'semantic' => $shape($this->semantic()),
            'site' => [...$this->review->toArray(), ...$this->costs,
                // Which reviewer prompt judged this page: a later target counts it only under the same one.
                'review_prompt_sha256' => ReferenceTarget::judgeFingerprint(),
                ...($this->target === null ? [] : ['reference_target' => [...$this->target, 'meets' => ReferenceTarget::meets($this->review, $this->target)]])],
            'checks' => $this->checks,
            'revision' => $this->revision, 'captures' => $this->captures, 'clean' => $this->isClean(),
            'filed_at' => now()->toAtomString(),
            // Only a candidate snapshot adds the key, so a release's report is unchanged.
            ...(is_array($this->stack['writer']['candidate'] ?? null) ? ['candidate' => $this->stack['writer']['candidate']] : []),
        ];
    }
}
