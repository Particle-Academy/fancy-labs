<?php

declare(strict_types=1);

namespace Tests\Support;

/** Invented test data, not a copy of the deployment's historical defect report. */
final class FindingsFixture
{
    public static function records(): array
    {
        return [
            ['id' => 'S11', 'package' => 'fancy-cms', 'cause' => 'missing_feature',
                'gap' => 'Synthetic missing feature', 'checks' => [['check' => 'render.overflow']]],
            ['id' => 'K1', 'package' => 'fancy-cms-ui', 'cause' => 'defect', 'gap' => 'Synthetic defect', 'checks' => []],
            ['id' => 'K16', 'package' => 'fancy-map', 'cause' => 'blocked', 'gap' => 'Synthetic blocked dependency', 'checks' => []],
        ];
    }

    public static function install(): void
    {
        config(['local_deployment.data.kit_site_findings' => ['records' => self::records(),
            'markdown' => "# Kit site benchmark: findings\n\nSynthetic fixture guidance."]]);
    }
}
