<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Tests\LabTest;

/**
 * What one scenario produced — the two verdicts, kept apart, plus how it ran.
 *
 * `mode` and `gap` ride on every report on purpose. A result obtained through
 * the in-process fallback is a weaker claim than one obtained over MCP, and a
 * report that did not say which would be quietly overstating itself — the exact
 * failure this lab exists to catch, one level up.
 */
final readonly class RunReport
{
    /**
     * @param  list<string>  $kindsUsed
     * @param  array<string,mixed>|null  $engineEvidence  Native evidence handed to settlement separately from the report array.
     * @param  array<string,string>|null  $engineIdentity  Identity reported by this execution, separately from measured package coverage.
     */
    public function __construct(
        public LabTest $test,
        public string $mode,
        public ?string $gap,
        public Verdict $structural,
        public Verdict $semantic,
        public array $kindsUsed,
        public ?array $exported,
        public string $transcript,
        public \DateTimeInterface $filedAt,
        public ?array $engineEvidence = null,
        public ?array $engineIdentity = null,
    ) {}

    /**
     * A run is clean only when BOTH verdicts pass.
     *
     * `unknown` is not a pass. A semantic verdict the lab could not reach is an
     * open question, and counting open questions as successes is how a harness
     * starts reporting green for runs nobody judged.
     */
    public function isClean(): bool
    {
        return $this->structural->passed() && $this->semantic->passed();
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'test' => $this->test->id,
            'title' => $this->test->title,
            'mode' => $this->mode,
            'gap' => $this->gap,
            'clean' => $this->isClean(),
            'structural' => [
                'outcome' => $this->structural->outcome->value,
                'reasoning' => $this->structural->reasoning,
                'evidence' => $this->structural->evidence,
            ],
            'semantic' => [
                'outcome' => $this->semantic->outcome->value,
                'reasoning' => $this->semantic->reasoning,
                'evidence' => $this->semantic->evidence,
            ],
            'kinds_used' => $this->kindsUsed,
            // The graph the verdicts are ABOUT. Without it a lane's result names
            // a structure nobody can look at once the run's cached log expires.
            'exported' => $this->exported,
            'filed_at' => $this->filedAt->format(\DateTimeInterface::ATOM),
            ...($this->engineIdentity !== null ? ['engine_identity' => $this->engineIdentity] : []),
        ];
    }
}
