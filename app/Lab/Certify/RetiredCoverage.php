<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/**
 * Coverage the owner removed from a test on purpose, and the test that replaced it.
 *
 * A revision inherits everything its predecessor covered, so an edit cannot
 * silently drop a package from its certificate. That also holds when the owner
 * decides the package leaves the test: the successor can then never satisfy it.
 *
 * An entry ends that inheritance only for one package and the exact predecessor
 * definitions listed, by digest. It never touches what a current revision itself
 * declares or has used, and it applies only while the replacement test is
 * approved and required for the package. Otherwise the old requirement stands.
 *
 * Adding an entry is an owner decision, like JudgingPolicy: cite every ruling.
 */
final class RetiredCoverage
{
    /**
     * fancy-map. Owner, 2026-11-12: the Map island leaves the bakery, conference,
     * restaurant and fitness sites until the kit has its own map engine
     * (migration 2026_11_12_000200, an audited amendment of each). Owner,
     * 2026-12-23, q_1433774f: Leaflet is allowed in lab tests meanwhile, "I add a
     * map test, run it for free, and release 0.3.0 if it passes".
     */
    private const ENTRIES = [
        [
            'package' => 'fancy-map',
            'replacement' => 'map-consumer-v1',
            'rulings' => ['owner 2026-11-12, migration 2026_11_12_000200', 'q_1433774f-9580-4e6e-8465-1c8ffa2644f6'],
            'digests' => [
                '6dca1ca7dc53b420a30ff5e9d48aa0b8b27cc1d9cd98014a395825776023ca53', // bakery
                '55893519c19c1c6877642ad9a5a668832a6e58487bce179e2db4a681ee8c38b6', // conference
                '05fe6f06a20908a3f5c4587d60823738f5563ff823f3a748ab2fcf6749dfd022', // restaurant
                '5c5d4956f9b1063c9b3b114d8b78a723428e0053793e939389b5ff6c4d42a913', // fitness
            ],
        ],
    ];

    /** @param list<array{package:string, replacement:string, rulings:list<string>, digests:list<string>}>|null $entries */
    public function __construct(private readonly ?array $entries = null) {}

    /** @return array{package:string, replacement:string, rulings:list<string>, digests:list<string>}|null */
    public function find(string $package, string $predecessorDigest): ?array
    {
        foreach ($this->entries ?? self::ENTRIES as $entry) {
            if ($entry['package'] === $package && in_array($predecessorDigest, $entry['digests'], true)) {
                return $entry;
            }
        }

        return null;
    }
}
