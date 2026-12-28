<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\RustJsonHost;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class RustJsonLockTest extends TestCase
{
    public function test_the_isolated_lock_changes_only_the_selected_json_package(): void
    {
        RustJsonHost::assertLock($this->selectedLock(), ['version' => '0.1.2']);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('changes')]
    public function test_a_released_duplicate_or_unrelated_lock_change_is_refused(string $fault): void
    {
        $lock = $this->selectedLock();
        $lock = match ($fault) {
            'released JSON' => str_replace('version = "0.1.2"', 'version = "0.1.1"', $lock),
            'git JSON' => str_replace('version = "0.1.2"', "version = \"0.1.2\"\nsource = \"git+https://example.com/released#".str_repeat('c', 40).'"', $lock),
            'duplicate JSON' => $lock."\n[[package]]\nname = \"fancy-json\"\nversion = \"0.1.2\"\n",
            'another engine' => preg_replace('/(name = "fancy-flow"\s+version = ")[^"]+/', '${1}9.9.9', $lock),
            'another root' => preg_replace('/(name = "flabs-flow-lane"\s+version = ")[^"]+/', '${1}9.9.9', $lock),
            'new dependency' => $lock."\n[[package]]\nname = \"unapproved-crate\"\nversion = \"1.0.0\"\n",
            'missing JSON' => str_replace('name = "fancy-json"', 'name = "another-json"', $lock),
        };
        $this->expectException(RuntimeException::class);
        RustJsonHost::assertLock($lock, ['version' => '0.1.2']);
    }

    public static function changes(): array
    {
        return array_map(static fn ($fault) => [$fault], ['released JSON', 'git JSON', 'duplicate JSON', 'another engine', 'another root', 'new dependency', 'missing JSON']);
    }

    private function selectedLock(): string
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents(base_path('lanes/rust/Cargo.lock')));

        return preg_replace('/\[\[package\]\]\nname = "fancy-json"\n.*?(?=\[\[package\]\]|\z)/s', "[[package]]\nname = \"fancy-json\"\nversion = \"0.1.2\"\n\n", $text);
    }
}
