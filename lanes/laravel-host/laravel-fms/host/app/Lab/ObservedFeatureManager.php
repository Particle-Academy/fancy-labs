<?php

declare(strict_types=1);

namespace App\Lab;

use ParticleAcademy\Fms\Services\FeatureManager;

/** The parent does every feature decision; the host records only after it returns. */
final class ObservedFeatureManager extends FeatureManager
{
    public function canAccess(string $feature, mixed $user = null, mixed $context = null): bool
    {
        $value = parent::canAccess($feature, $user, $context);
        FmsTrace::returned(FeatureManager::class, __FUNCTION__, $feature, $value);

        return $value;
    }

    public function isEntitled(string $feature, mixed $user = null, mixed $context = null): bool
    {
        $value = parent::isEntitled($feature, $user, $context);
        FmsTrace::returned(FeatureManager::class, __FUNCTION__, $feature, $value);

        return $value;
    }

    public function canConsume(string $feature, mixed $user = null, int $amount = 1, mixed $context = null): bool
    {
        $value = parent::canConsume($feature, $user, $amount, $context);
        FmsTrace::returned(FeatureManager::class, __FUNCTION__, $feature, $value);

        return $value;
    }

    public function remaining(string $feature, mixed $user = null, mixed $context = null): ?int
    {
        $value = parent::remaining($feature, $user, $context);
        FmsTrace::returned(FeatureManager::class, __FUNCTION__, $feature, $value);

        return $value;
    }
}
