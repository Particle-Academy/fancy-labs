<?php

declare(strict_types=1);

namespace App\Lab\FeaturesPython;

final class FeaturesBrief
{
    public static function get(): array
    {
        return ['slug' => FeaturesRunner::REFERENCE, 'title' => 'Python features: real HTTP host and metered-resource gating',
            'brief' => 'Install the selected fancy-features-py commit in an isolated Python environment. A real loopback HTTP app uses create_features, try_consume, can_consume, remaining and usage_for. Read without consuming; consume three of five units, reach five, then refuse one more without changing usage. Exhaustion does not remove entitlement. Keep subjects and billing windows isolated; resetting one subject and period leaves the others untouched. Unlimited remaining is null, not zero. The documented OR guard accepts an enabled key and refuses unknown features with status 403 and their keys. Refuse float, boolean and negative consumption and obsolete three-argument callbacks. The asynchronous public API enforces a separate two-unit meter and refuses a third unit. Save actual HTTP observations and own-code execution at the selected commit, stop the owned host and fail on partial output or non-zero exit. No model calls or external service.',
            'structural' => 'Independent expected values judge exact usage and response statuses at each transition. Exact selected artifact and environment, original receipts and measured own functions are required for commit credit.',
            'semantic' => ''];
    }
}
