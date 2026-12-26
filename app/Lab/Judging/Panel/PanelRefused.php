<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use RuntimeException;

/** A panel, a call or a pass the rules do not allow. Refused before anything is spent. */
final class PanelRefused extends RuntimeException {}
