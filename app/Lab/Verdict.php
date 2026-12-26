<?php

declare(strict_types=1);

namespace App\Lab;

final readonly class Verdict
{
    public function __construct(
        public Outcome $outcome,
        /** Why, in terms a reader can check against the pre-set expectation. */
        public string $reasoning,
        /** @var list<string> The concrete observations behind the verdict. */
        public array $evidence = [],
    ) {}

    public static function pass(string $reasoning, array $evidence = []): self
    {
        return new self(Outcome::Pass, $reasoning, $evidence);
    }

    public static function fail(string $reasoning, array $evidence = []): self
    {
        return new self(Outcome::Fail, $reasoning, $evidence);
    }

    /** Not reachable — distinct from failed, and never counted as one. */
    public static function unknown(string $reasoning, array $evidence = []): self
    {
        return new self(Outcome::Unknown, $reasoning, $evidence);
    }

    public function passed(): bool
    {
        return $this->outcome === Outcome::Pass;
    }
}
