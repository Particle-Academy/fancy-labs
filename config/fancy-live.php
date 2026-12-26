<?php

declare(strict_types=1);

use App\Lab\Sites\SiteLiveConfiguration;

// Genie injects managed credentials. Never copy them into .env or another file.
return array_intersect_key(SiteLiveConfiguration::fromEnvironment(), array_flip(['endpoint', 'app_id', 'key', 'secret', 'timeout']));
