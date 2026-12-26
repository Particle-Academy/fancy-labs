<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use RuntimeException;

/** A lane that has already settled (clean, failed, unjudged, cancelled) cannot be cancelled. */
final class LaneNotCancellable extends RuntimeException {}
