<?php

declare(strict_types=1);

use FancyMlm\Attribution\ArrayAttributionStore;
use FancyMlm\Attribution\AttributionDecision;
use FancyMlm\Attribution\AttributionPolicy;
use FancyMlm\Attribution\Exceptions\AttributionException;
use FancyMlm\Attribution\Exceptions\InvalidInput;
use FancyMlm\Attribution\ReferralCode;
use FancyMlm\Attribution\ReferralProgram;
use FancyMlm\Attribution\Scope;
use FancyMlm\Attribution\SessionHasher;
use FancyMlm\Attribution\StatRow;
use FancyMlm\Contracts\MemberRepository;
use FancyMlm\Contracts\RewardSink;
use FancyMlm\Member;
use FancyMlm\Plan\CompensationPlan;
use FancyMlm\Referral\ReferralEngine;
use FancyMlm\Referral\RewardComputation;

/** The mlm family through particle-academy/fancy-mlm. Twin of drive.mjs and drive.py. */
$array = static fn (mixed $value): array => json_decode(json_encode($value, JSON_PRESERVE_ZERO_FRACTION), true);
$at = static fn (?string $time): ?DateTimeImmutable => $time === null ? null : new DateTimeImmutable($time);
$name = static fn (Throwable $e): ?string => match (true) {
    $e instanceof InvalidInput => 'InvalidInput '.$e->field,
    $e instanceof AttributionException => (new ReflectionClass($e))->getShortName(),
    $e instanceof RangeException => 'does not fit',
    default => null,
};

$distribute = static function (stdClass $args) use ($array): array {
    $members = new class($args->members) implements MemberRepository
    {
        /** @param list<stdClass> $members */
        public function __construct(private readonly array $members) {}

        public function find(string $id): ?Member
        {
            foreach ($this->members as $m) {
                if ($m->id === $id) {
                    return new Member($m->id, $m->sponsorId ?? null, $m->tier ?? 'default', $m->active ?? true, $m->placementId ?? null);
                }
            }

            return null;
        }
    };
    $sink = new class implements RewardSink
    {
        /** @var list<RewardComputation> */
        public array $paid = [];

        public function pay(RewardComputation $reward): void
        {
            $this->paid[] = $reward;
        }
    };

    return [(new ReferralEngine(CompensationPlan::fromArray($array($args->plan)), $members, $sink))->distribute($args->origin, $args->amount), $sink->paid];
};

$programme = static function (stdClass $args) use ($array, $at): Closure {
    $store = new ArrayAttributionStore;
    foreach ($args->members as $member) {
        $store->addMember(...$member);
    }
    foreach ($args->codes as $code) {
        $store->saveCode(new ReferralCode($code->code, $code->member, Scope::key($code->scope), expiresAt: $at($code->expiresAt ?? null)));
    }
    $program = new ReferralProgram($store, new SessionHasher('a long random secret'), AttributionPolicy::fromArray($array($args->policy)),
        isset($args->clock) ? static fn (): DateTimeImmutable => $at($args->clock) : null,
        authorizeCorrection: isset($args->authorize) ? static fn (): mixed => $args->authorize : null);
    $decision = static fn (AttributionDecision $d): array => ['attributed' => $d->attributed, 'reason' => $d->reason, 'sponsor' => $d->sponsorMemberId, 'code' => $d->code, 'scope' => $d->scope];

    return static fn (stdClass $s): mixed => match ($s->do) {
        'scan' => $program->recordScan($s->code, $s->visitor, [], $at($s->at))->status,
        'signup' => $decision($program->attributeSignup($s->member, $s->visitor, $at($s->at))),
        'revoke' => $program->revokeCode($s->code),
        'assign' => $program->assignSponsor($s->member, $s->sponsor),
        'sponsor' => $store->sponsorOf($s->member),
        'correct' => (static fn ($c): array => ['member' => $c->memberId, 'from' => $c->fromSponsorId, 'to' => $c->toSponsorId, 'reason' => $c->reason, 'actor' => $c->actorId, 'at' => $c->correctedAt->getTimestamp()])(
            $program->correctSponsor($s->member, $s->to, $s->reason, $s->actor)),
        'corrections' => count($program->sponsorCorrections($s->member)),
        'prune' => $program->pruneScans($s->retention, $at($s->now)),
        'stats' => array_map(static fn (StatRow $r): array => ['key' => $r->key, 'scans' => $r->scans, 'sessions' => $r->uniqueSessions, 'signups' => $r->signups, 'rate' => $r->conversionRate],
            $program->stats($s->by, $at($s->from), $at($s->to), (array) ($s->filter ?? []))),
    };
};

return [
    'ops' => [
        'pay' => static function (stdClass $args) use ($distribute): array {
            [$rewards, $paid] = $distribute($args);

            return ['rewards' => array_map(static fn (RewardComputation $r): array => ['recipient' => $r->recipientMemberId, 'level' => $r->level, 'base' => $r->baseAmount,
                'factor' => $r->levelFactor, 'tier' => $r->tier, 'multiplier' => $r->tierMultiplier, 'amount' => $r->amount], $rewards), 'paid' => $paid == $rewards ? count($paid) : 'not what was returned'];
        },
        'pay-whole' => static fn (stdClass $args): array => array_map(static fn (RewardComputation $r): int => $r->amountAsInt(), $distribute($args)[0]),
        'whole' => static fn (stdClass $args): array => array_map(static fn (int|float $amount): int => (new RewardComputation('a', 'b', 1, 'm', (float) $amount, 'default', 1.0, 1.0, (float) $amount))->amountAsInt(), $args->amounts),
        'programme' => static function (stdClass $args) use ($programme, $name): array {
            $step = $programme($args);

            return array_map(static function (stdClass $s) use ($step, $name): mixed {
                try {
                    return $step($s);
                } catch (Throwable $e) {
                    return ['error' => $name($e) ?? throw $e];
                }
            }, $args->steps);
        },
        'issue' => static function (stdClass $args): array {
            $program = new ReferralProgram((new ArrayAttributionStore)->addMember('1'), new SessionHasher('a long random secret'));
            $codes = array_map(static fn (): ReferralCode => $program->issueCode('1', $args->scope), range(1, $args->count));
            $of = static fn (string $key): array => array_values(array_unique(array_column($codes, $key)));

            return ['unique' => count($of('code')), 'shape' => preg_grep('/^[0-9a-hjkmnp-tv-z]{16}$/D', $of('code'), PREG_GREP_INVERT) === [], 'scopes' => $of('scope'), 'status' => $of('status')];
        },
        'hash' => static fn (stdClass $args): string => (new SessionHasher($args->key))->hash($args->session),
    ],
    'error' => $name,
];
