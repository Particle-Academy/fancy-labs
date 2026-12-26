<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rounds;

/**
 * The hook a builder lane implements so a tester's change request reaches the
 * builder, which continues and reports DONE again (owner, 2026-11-12).
 *
 * NOT implemented by the judging layer: the builder lanes (charlotte's model
 * lane, app/Lab/KitSite and app/Lab/Sites) belong to other work. Nothing is
 * bound to it yet, so nothing calls it; meanwhile a round-r site is collected
 * from wherever the continued build wrote its site.json (`judging:collect
 * --lane= --round= --site=`).
 */
interface BuilderContinuation
{
    /**
     * Hand the change request text, verbatim, to the lane's builder and wait for
     * it to report DONE. Returns the path of the site.json it then serves.
     */
    public function continueWith(int $laneId, int $round, string $changeRequest): string;
}
