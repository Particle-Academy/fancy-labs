<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

/**
 * The four things a Documents lane does with a writer package, on one runtime.
 *
 * The agent's `describe_<kind>_schema` and `write_<kind>` tools go through this,
 * and so does the read-back the reviewer's evidence sits beside. A lane's runtime
 * decides WHICH implementation of the package does each — never the structural
 * check or the evidence, which read the bytes and are the same for every lane.
 */
interface DocRuntime
{
    /** The runtime's name, as a lane names it. */
    public function name(): string;

    /**
     * The JSON Schema this runtime's package publishes for the kind.
     *
     * @return array<string,mixed>
     */
    public function schema(string $kind): array;

    /**
     * @param  array<string,mixed>  $document
     * @return list<array<string,mixed>> validation errors, each with a path and message
     */
    public function validate(string $kind, array $document): array;

    /**
     * Validate and write. Throws when the write itself fails.
     *
     * @param  array<string,mixed>  $document
     * @return list<array<string,mixed>> validation errors; empty means the file was written
     */
    public function write(string $kind, array $document, string $path): array;

    /**
     * Read the written file back with this runtime's reader.
     *
     * @return array<string,mixed>
     */
    public function read(string $kind, string $path): array;

    /** @return array{name:string, version:?string} the package this runtime uses for the kind */
    public function package(string $kind): array;
}
