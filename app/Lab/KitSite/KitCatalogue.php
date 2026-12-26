<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/**
 * The kit island catalogue: every Fancy kit component a page may place, as
 * fancy-cms-ui generates it from the components' prop types
 * (`src/kit/catalogue.json` + `families.json`, the same catalogue fancy-cms
 * serves as IslandCatalogue::kit()).
 *
 * The lab keeps a copy in resources/kit-site/kit-catalogue/ rather than reading
 * its own vendor/ fancy-cms: the lab's install may be a release behind the
 * candidate the kit host renders with. KitCatalogueTest holds the copy to the
 * sibling checkout when there is one.
 */
final class KitCatalogue
{
    /** @var array<string,mixed>|null */
    private static ?array $catalogue = null;

    /** @var array<string,string>|null */
    private static ?array $families = null;

    /** @return array<string,mixed> */
    public static function catalogue(): array
    {
        return self::$catalogue ??= self::read('catalogue.json');
    }

    /** @return list<string> every kit island type, in catalogue order */
    public static function types(): array
    {
        return array_keys((array) self::catalogue()['types']);
    }

    /** @return array<string,string> island type => its family chunk */
    public static function families(): array
    {
        return self::$families ??= self::read('families.json');
    }

    /** @return array<string,mixed> the catalogue example: props that render */
    public static function example(string $type): array
    {
        $definition = self::catalogue()['types'][$type] ?? throw new RuntimeException("No kit island {$type} in the catalogue.");

        return (array) ($definition['example'] ?? []);
    }

    /** Whether the type renders its child nodes (a Card, a Modal body). */
    public static function holdsChildren(string $type): bool
    {
        return (self::catalogue()['types'][$type]['slot'] ?? null) === 'children';
    }

    /** @return array<mixed> */
    private static function read(string $file): array
    {
        $path = resource_path('kit-site/kit-catalogue/'.$file);
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException("resources/kit-site/kit-catalogue/{$file} is missing.");
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
