<?php

declare(strict_types=1);

namespace App\KitSite;

use FancyCms\Data\PageInputs;
use FancyCms\Document\PageDoc;
use RuntimeException;

/**
 * The site a run serves: `site.json` in the run's data directory
 * (`KIT_SITE_DATA`), written by the lab. One built host serves every run; only
 * this file and the run's database differ.
 *
 * Every document is checked against fancy-cms's own schema, with the kit island
 * types as the known addon types, before anything renders it.
 */
final class SiteData
{
    /** @var array<string,mixed>|null */
    private static ?array $site = null;

    /** @return array<string,mixed> */
    public static function get(): array
    {
        if (self::$site !== null) {
            return self::$site;
        }

        $dir = (string) config('kitsite.data');
        $file = $dir.'/site.json';
        if ($dir === '' || ! is_file($file)) {
            throw new RuntimeException('KIT_SITE_DATA names no site.json; this host serves only a site the lab wrote.');
        }

        $site = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $types = [...array_values(array_diff(PageDoc::NODE_TYPES, ['richtext'])), ...(array) ($site['islands'] ?? [])];

        foreach ([...array_column((array) $site['pages'], 'doc'), $site['header'] ?? null, $site['footer'] ?? null, $site['notFound'] ?? null] as $doc) {
            if ($doc !== null) {
                PageDoc::assert($doc, $types);
            }
        }

        return self::$site = $site;
    }

    /** @return array<string,mixed>|null */
    public static function page(string $route): ?array
    {
        foreach ((array) self::get()['pages'] as $page) {
            if (($page['route'] ?? null) === $route) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The values a page's inputs take from a request query, normalised by
     * fancy-cms (PageInputs). Empty when the page has no host data, or the
     * installed fancy-cms has no page inputs.
     *
     * @param  array<string,mixed>  $page
     * @param  array<string,mixed>  $query
     * @return array<string,mixed>
     */
    public static function inputs(array $page, array $query): array
    {
        if (! is_array($page['data'] ?? null) || ! class_exists(PageInputs::class)) {
            return [];
        }

        return PageInputs::fromQuery($page['doc'], $query, (array) ($page['data']['base'] ?? []));
    }

    /**
     * A page's host data context for its input values: `base`, then for each
     * input the overrides site.json gives for its value (`byInput.<name>.<value>`,
     * a list or range value keyed by its JSON). Shallow: an override replaces a
     * whole top-level key, as a host's per-query result would.
     *
     * @param  array<string,mixed>  $page
     * @param  array<string,mixed>  $inputs
     * @return array<string,mixed>
     */
    public static function context(array $page, array $inputs): array
    {
        $data = is_array($page['data'] ?? null) ? $page['data'] : [];
        $context = (array) ($data['base'] ?? []);
        foreach ((array) ($data['byInput'] ?? []) as $name => $byValue) {
            if (! array_key_exists($name, $inputs)) {
                continue;
            }
            $value = $inputs[$name];
            $key = is_string($value) ? $value : (string) json_encode($value);
            if (is_array($byValue) && is_array($byValue[$key] ?? null)) {
                $context = array_replace($context, $byValue[$key]);
            }
        }

        return $context;
    }

    /** @return array<string,mixed>|null */
    public static function form(string $name): ?array
    {
        return self::get()['forms'][$name] ?? null;
    }
}
