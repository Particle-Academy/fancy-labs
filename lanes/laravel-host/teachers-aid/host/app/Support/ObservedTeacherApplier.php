<?php

declare(strict_types=1);

namespace App\Support;

use ParticleAcademy\TeachersAid\Plan\ChangePlan;
use ParticleAcademy\TeachersAid\Plan\PlanApplier;

final class ObservedTeacherApplier extends PlanApplier
{
    public function __construct(private readonly TeacherObservation $observation)
    {
        parent::__construct();
    }

    public function apply(ChangePlan $plan): array
    {
        $refs = parent::apply($plan);
        $this->observation->returned('apply', PlanApplier::class, 'apply', $refs);

        return $refs;
    }
}
