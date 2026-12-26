<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Overseer\ReferenceImages;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;

/**
 * Add a reference image from a path, through the SAME code the paste uses.
 *
 * The browser paste is the real entry point, but it cannot be driven from a
 * terminal — and verifying the describer by calling it directly would skip the
 * storage and row-writing the controller depends on. This goes through
 * `ReferenceImages::add()`, which is exactly what the route calls.
 */
final class OverseerAddReference extends Command
{
    protected $signature = 'overseer:reference {path}';

    protected $description = 'Store and describe a reference image from disk';

    public function handle(): int
    {
        $path = $this->argument('path');

        if (! is_file($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }

        // A copy, because UploadedFile in test mode MOVES the file and the
        // source here is a checked-in asset.
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ref-'.bin2hex(random_bytes(4)).'.'.pathinfo($path, PATHINFO_EXTENSION);
        copy($path, $tmp);

        $row = (new ReferenceImages)->add(new UploadedFile($tmp, basename($path), null, null, true));

        $this->line('id: '.$row['id']);
        $this->line('bytes: '.$row['bytes']);

        if (($row['description_error'] ?? null) !== null) {
            $this->error('describe failed: '.$row['description_error']);

            return self::FAILURE;
        }

        $this->line('description:');
        $this->line(wordwrap((string) $row['description'], 100));

        return self::SUCCESS;
    }
}
