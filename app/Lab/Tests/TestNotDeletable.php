<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use RuntimeException;

/** A test one of whose runs may not be deleted (App\Lab\Lanes\RunDeletion); nothing was removed. */
final class TestNotDeletable extends RuntimeException
{
    /** @param list<string> $reasons */
    public function __construct(public readonly int $testId, public readonly array $reasons)
    {
        parent::__construct("Test {$testId} was not deleted: ".implode(' ', $reasons));
    }
}
