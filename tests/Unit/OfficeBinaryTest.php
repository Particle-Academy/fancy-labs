<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\OfficeBinary;
use PHPUnit\Framework\TestCase;

final class OfficeBinaryTest extends TestCase
{
    public function test_default_falls_back_to_path_without_an_installed_program_files_candidate(): void
    {
        self::assertSame('soffice', OfficeBinary::discover(''));
        self::assertSame('soffice', OfficeBinary::discover(sys_get_temp_dir().'/absent-office-'.bin2hex(random_bytes(8))));
    }

    public function test_installed_office_is_discovered_from_the_supplied_system_directory(): void
    {
        $root = sys_get_temp_dir().'/office-'.bin2hex(random_bytes(8));
        $folder = $root.'/LibreOffice/program';
        mkdir($folder, 0777, true);
        try {
            file_put_contents($folder.'/soffice.com', 'fixture');
            self::assertSame(str_replace('\\', '/', $folder).'/soffice.com', OfficeBinary::discover($root));
        } finally {
            unlink($folder.'/soffice.com');
            rmdir($folder);
            rmdir($root.'/LibreOffice');
            rmdir($root);
        }
    }
}
