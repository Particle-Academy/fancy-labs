<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use ZipArchive;

/**
 * The documents a run produced, and the only thing that reads their bytes.
 *
 * A run writes to a directory of its own so two scenarios cannot see each
 * other's output, and so a red run leaves the actual file on disk for a person
 * to open. "The lab said it was plain" is an opinion; the file is evidence, and
 * being able to double-click it is most of what makes a finding actionable.
 */
final class Artifacts
{
    /** @var list<array{kind: string, path: string, schema: array<string,mixed>}> */
    private array $written = [];

    public function __construct(private readonly string $directory)
    {
        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }
    }

    public function pathFor(string $kind, string $extension): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$kind.'-'.count($this->written).'.'.$extension;
    }

    /** @param array<string,mixed> $schema */
    public function record(string $kind, string $path, array $schema): void
    {
        $this->written[] = ['kind' => $kind, 'path' => $path, 'schema' => $schema];
    }

    public function count(): int
    {
        return count($this->written);
    }

    /** @return array{kind: string, path: string, schema: array<string,mixed>}|null */
    public function latest(): ?array
    {
        return $this->written === [] ? null : $this->written[array_key_last($this->written)];
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Every part of an OOXML package, keyed by path.
     *
     * The whole lab turns on reading the ARTIFACT rather than the schema the
     * agent submitted. A schema that looks rich and a document that renders
     * plain are the same input to any check that stops at the schema, and that
     * gap is exactly where the defects live — this estate has shipped a writer
     * that silently discarded a whole table and one that ignored the font it
     * was given, and both produced schemas that read perfectly.
     *
     * @return array<string, string>
     */
    public static function partsOf(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return [];
        }

        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $parts[$name] = (string) $zip->getFromName($name);
        }
        $zip->close();

        return $parts;
    }
}
