<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\IsolatedSiteStorage;
use Tests\TestCase;

final class IsolatedSiteStorageTest extends TestCase
{
    public function test_a_second_reference_fixture_never_clears_the_first_fixtures_bytes(): void
    {
        $first = IsolatedSiteStorage::fake($this->beforeApplicationDestroyed(...));
        $first->put('font-proof.txt', 'A separate reference fixture');
        $second = IsolatedSiteStorage::fake($this->beforeApplicationDestroyed(...));
        $this->assertNotSame($first->path(''), $second->path(''));
        $this->assertSame('A separate reference fixture', $first->get('font-proof.txt'));
        $this->assertFalse($second->exists('font-proof.txt'));
        $second->put('font-proof.txt', 'Another reference fixture');
        $this->assertSame('A separate reference fixture', $first->get('font-proof.txt'));
    }
}
