<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/** An unreadable correction refuses its consumer, while global health stays visible. */
final class PythonCorrectionRefusal extends RuntimeException {}
