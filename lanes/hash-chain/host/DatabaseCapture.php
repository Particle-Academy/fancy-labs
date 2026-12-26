<?php

declare(strict_types=1);

namespace LabHashChain;

use RuntimeException;

final class DatabaseCapture
{
    public static function run(array $job, array $private): array
    {
        $matrix = ['schema' => 'hash-chain-database-v1', 'cost_usd' => 0, 'external_model_calls' => 0,
            'postgres' => $job['postgres'], 'captures' => []];
        $variants = ['sqlite-text'];
        if (($job['postgres']['status'] ?? null) === 'available') {
            $variants = [...$variants, 'postgres-text', 'postgres-json', 'postgres-jsonb'];
        }
        foreach ($variants as $variant) {
            [$backend, $column] = explode('-', $variant);
            $dir = $job['run_dir'].'/'.$variant;
            if (file_exists($dir) || ! mkdir($dir, 0777, true)) {
                throw new RuntimeException('An existing database capture is preserved.');
            }
            $worker = ['backend' => $backend === 'postgres' ? 'pgsql' : 'sqlite', 'column' => $column,
                'database' => $backend === 'postgres' ? $job['postgres']['database'] : $dir.'/chain.sqlite',
                'run_dir' => $dir, 'candidate' => $job['candidate'], 'limits' => $job['limits']];
            $file = $dir.'/job.json';
            file_put_contents($file, json_encode($worker, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $phase = 0;
            $run = static function (string $mode, ?string $argument = null) use ($file, $dir, $job, $private, $backend, &$phase): array {
                $prefix = $dir.'/'.sprintf('%02d', ++$phase).'-'.$mode;
                $args = [PHP_BINARY, __DIR__.'/worker.php', $file, $mode];
                if ($argument !== null) {
                    $args[] = $argument;
                }
                $result = Command::run($args, $prefix, dirname(__DIR__), $job['limits'], json_encode($backend === 'postgres' ? $private : [], JSON_THROW_ON_ERROR));
                if ($result['exit'] !== 0) {
                    throw new RuntimeException('The isolated database worker failed at '.$mode.'; inspect its bounded phase log.');
                }
                $data = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($data) || isset($data['error_class']) || ($data['pid'] ?? null) !== $result['pid']) {
                    throw new RuntimeException('The database worker did not return its own process result.');
                }

                return $data;
            };
            $setup = $run('setup');
            $writers = [];
            for ($i = 0; $i < 4; $i++) {
                $writers[] = $run('append', (string) $i);
            }
            $anchor = ['count' => 4, 'head' => $writers[3]['hash']];
            // Retained outside the table before corruption, never replaced by a later read.
            file_put_contents($dir.'/retained-anchor.json', json_encode($anchor, JSON_THROW_ON_ERROR));
            $run('baseline');
            $capture = ['backend' => $worker['backend'], 'column' => $column, 'database_owned' => $setup['database_owned'],
                'database' => $backend === 'postgres' ? $worker['database'] : 'capture-owned SQLite file', 'writers' => $writers,
                'anchor' => json_decode(file_get_contents($dir.'/retained-anchor.json'), true, flags: JSON_THROW_ON_ERROR)];
            foreach (['intact', 'changed', 'deleted', 'reordered', 'broken-link', 'tail'] as $scenario) {
                $capture[$scenario] = $run('verify', $scenario);
            }
            $capture['roundtrip'] = $capture['intact']['rows'];
            $capture['refusals'] = $run('refusals')['refusals'];
            $matrix['captures'][$variant] = $capture;
        }

        return $matrix;
    }
}
