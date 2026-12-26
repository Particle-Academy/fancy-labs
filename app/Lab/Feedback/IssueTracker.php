<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use RuntimeException;

/**
 * The lab's own issue tracker. The GitHub implementation shells out to `gh`;
 * tests bind a fake so nothing is filed from a test run.
 */
interface IssueTracker
{
    /**
     * @return array{number:int, url:string}
     *
     * @throws RuntimeException when the issue could not be created
     */
    public function create(string $title, string $body): array;

    /** @throws RuntimeException */
    public function comment(int $number, string $body): void;

    /** Whether the issue is still open. Null when it could not be read. */
    public function isOpen(int $number): ?bool;
}
