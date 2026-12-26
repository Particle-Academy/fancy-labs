<?php

declare(strict_types=1);

namespace App\Lab\Template;

use RuntimeException;

/** A step TemplateBuilderChecks needed was not observed, or failed in the browser. */
final class MissingStep extends RuntimeException {}
