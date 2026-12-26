<?php

declare(strict_types=1);

use FancyGit\Error\GitException;

/*
 * The git-<host> families in PHP: one driver, given each host's provider. Twin of drive.mjs and drive.py.
 *
 * `$make(string $token, string $baseUrl)` builds the provider; `$ref(string $baseUrl)` names the repository.
 */
return static function (stdClass $job, callable $make, callable $ref): array {
    $host = $job->workspace;
    $code = static fn (Throwable $e): ?string => $e instanceof GitException ? $e->errorCode->value : null;
    $control = static fn (string $path, array $body = []): array => json_decode((string) file_get_contents($host->control.$path, false,
        stream_context_create(['http' => ['method' => 'POST', 'content' => json_encode((object) $body), 'timeout' => 10]])), true, 512, JSON_THROW_ON_ERROR);

    $ask = static function (object $provider, string $base, stdClass $args) use ($ref): mixed {
        $at = $ref($base);

        return match ($args->call) {
            'identify' => $provider->identify(['name' => 'origin', 'fetchUrl' => $args->remote]) ?? 'none',
            'repository' => $provider->repository($at),
            'numbers' => array_column($provider->listReviews($at, isset($args->state) ? ['state' => $args->state] : [])['items'], 'number'),
            'walk' => (static function () use ($provider, $at, $args): array {
                $pages = 0;
                $items = [];
                $cursor = null;
                do {
                    $page = $provider->listReviews($at, ['state' => $args->state, 'limit' => $args->limit] + ($cursor === null ? [] : ['cursor' => $cursor]));
                    $pages++;
                    array_push($items, ...$page['items']);
                    $cursor = $page['nextCursor'] ?? null;
                } while ($cursor !== null && $pages < 6);

                return ['pages' => $pages, 'items' => $items];
            })(),
            'getReview' => $provider->getReview($at, $args->number),
            'createReview' => $provider->createReview($at, (array) $args->input),
            'compare' => $provider->compare($at, $args->from, $args->to),
            'checks' => $provider->checks($at, $args->revision),
        };
    };

    return [
        'ops' => ['call' => static function (stdClass $args) use ($host, $control, $make, $ask, $code): array {
            $at = $control('/scenario', ['twin' => 'php', 'provider' => $host->provider, 'id' => $args->scenario]);
            $base = str_replace(['{base}', '{plain}'], [$at['base'], $at['plain']], $args->base ?? '{base}');
            // An absent field and a null one are the same fact, and this run's address is not part of the answer.
            $shown = static function (mixed $value) use (&$shown, $at): mixed {
                if (is_array($value)) {
                    return array_map($shown, array_is_list($value) ? $value : array_filter($value, static fn (mixed $v): bool => $v !== null));
                }

                return is_string($value) ? str_replace($at['base'], '{base}', $value) : $value;
            };
            $began = hrtime(true);
            try {
                $result = ['value' => $shown($ask($make($host->token, $base), $base, $args))];
            } catch (GitException $e) {
                // Every message in the chain. A trace is left out: whether PHP prints arguments in one is the application's setting.
                $text = '';
                for ($one = $e; $one !== null; $one = $one->getPrevious()) {
                    $text .= $one->getMessage()."\n";
                }
                $result = ['refused' => $code($e), 'leaked' => str_contains($text, substr($host->token, 0, 12))];
            }
            if (hrtime(true) - $began > 30_000_000_000) {
                $result['waited'] = true;
            }
            $heard = $control('/requests');

            return $result + ['sent' => $heard['sent']] + array_filter(['posted' => $shown($heard['posted']), 'elsewhere' => $heard['elsewhere'], 'plain' => $heard['plain']]);
        }],
        'error' => $code,
    ];
};
