<?php

declare(strict_types=1);

use ParticleAcademy\XFiles\Contracts\WellKnownFile;
use ParticleAcademy\XFiles\Files\AgentsTxt;
use ParticleAcademy\XFiles\Files\HumansTxt;
use ParticleAcademy\XFiles\Files\LlmsTxt;
use ParticleAcademy\XFiles\Files\RobotsTxt;
use ParticleAcademy\XFiles\Files\SecurityTxt;
use ParticleAcademy\XFiles\Files\Sitemap;
use ParticleAcademy\XFiles\Registry;
use ParticleAcademy\XFiles\Robots\RobotsPolicy;

/** The x-files family through particle-academy/fancy-x-files. Twin of drive.mjs and drive.py. */
$build = static function (string $kind, stdClass $config): WellKnownFile {
    $class = ['robots' => RobotsTxt::class, 'security' => SecurityTxt::class, 'llms' => LlmsTxt::class, 'humans' => HumansTxt::class,
        'sitemap' => Sitemap::class, 'agents' => AgentsTxt::class][$kind];

    return $class::fromArray(json_decode(json_encode($config), true));
};
$answers = static fn (RobotsPolicy $policy, array $asks): array => array_map(static fn (array $ask): bool => $policy->allowed(...$ask), $asks);

return [
    'ops' => [
        'file' => static function (stdClass $args) use ($build): array {
            $file = $build($args->kind, $args->config);

            return ['path' => $file->path(), 'type' => $file->contentType(), 'issues' => $file->validate(), 'text' => $file->render()];
        },
        'issues' => static fn (stdClass $args): int => count($build($args->kind, $args->config)->validate()),
        'robots' => static function (stdClass $args) use ($answers): array {
            $robots = RobotsTxt::make();
            foreach ($args->steps as $step) {
                $robots->{array_shift($step)}(...$step);
            }
            $text = $robots->render();

            return ['text' => $text, 'issues' => $robots->validate(), 'answers' => $answers(RobotsPolicy::parse($text), $args->asks)];
        },
        'allowed' => static fn (stdClass $args): array => $answers(RobotsPolicy::parse($args->robots), $args->asks),
        'allowed-long' => static fn (stdClass $args): bool => RobotsPolicy::parse("User-agent: *\nDisallow: /".str_repeat('*a', $args->stars).'*b')
            ->allowed('/'.str_repeat('a', $args->length), 'MyCrawler'),
        'registry' => static function (stdClass $args) use ($build): array {
            $registry = new Registry;
            foreach ($args->files as [$kind, $config]) {
                $registry->add($build($kind, $config));
            }

            // PHP's own serve helper is a Laravel route; without Laravel, the registry is the API.
            return ['paths' => $registry->paths(), 'issues' => (object) array_map(count(...), $registry->validate()),
                'served' => array_map(static fn (string $path): ?array => ($file = $registry->get($path)) === null ? null
                    : ['status' => 200, 'type' => $file->contentType(), 'body' => $registry->render($path)], $args->serve)];
        },
    ],
    'error' => static fn (Throwable $e): ?string => $e instanceof DateMalformedStringException ? 'bad date' : null,
];
