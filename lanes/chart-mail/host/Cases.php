<?php

declare(strict_types=1);

namespace LabChartMail;

/** Authored consumer inputs and expectations, never values inferred from a rendering. */
final class Cases
{
    public const IDS = ['chart', 'echart', 'gauge', 'arabic', 'pixels', 'points'];

    public const ROWS = [['Amber', 10, 15], ['Birch', 20, null], ['Cedar', null, 25], ['Dune', 40, 35]];

    public static function node(string $id): array
    {
        $props = ['title' => 'Orchard harvest', 'kind' => 'column', 'categories' => array_column(self::ROWS, 0),
            'series' => [['name' => 'Harvest', 'data' => array_column(self::ROWS, 1)]]];
        if ($id === 'echart' || $id === 'gauge') {
            $props = ['title' => 'Orchard targets', 'summary' => 'Bars and a line.', 'option' => [
                'dataset' => ['source' => array_map(static fn (array $r): array => ['period' => $r[0], 'harvest' => $r[1], 'target' => $r[2]], self::ROWS)],
                'xAxis' => ['type' => 'category'], 'yAxis' => ['type' => 'value'],
                'series' => [['type' => $id === 'gauge' ? 'gauge' : 'bar', 'name' => 'Harvest', 'encode' => ['x' => 'period', 'y' => 'harvest']],
                    ['type' => 'line', 'name' => 'Target', 'encode' => ['x' => 'period', 'y' => 'target']]],
            ]];
        }
        if ($id === 'arabic') {
            $props['title'] = 'مرحبا';
        }

        return ['type' => in_array($id, ['echart', 'gauge'], true) ? 'echart' : 'chart', 'props' => $props];
    }

    public static function options(string $id, array $settings): array
    {
        $options = ['width' => $settings['width'], 'height' => $settings['height'], 'density' => $settings['density'],
            'colors' => ['#d12b8a', '#168f45'], 'background' => '#ffffff'];
        if ($id === 'pixels') {
            $options['limits'] = ['pixels' => $settings['refusal_pixels']];
        } elseif ($id === 'points') {
            $options['limits'] = ['points' => $settings['refusal_points']];
        }

        return $options;
    }

    public static function alt(string $id): string
    {
        return ($id === 'echart' ? 'Orchard targets. Bars and a line.' : 'Orchard harvest.').' Some values are missing. They are left blank.';
    }
}
