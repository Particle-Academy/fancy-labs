<?php

declare(strict_types=1);

use App\Lab\Sites\SiteLiveConfiguration;

// The explicit switch only takes effect with complete HTTP + socket config.
return array_intersect_key(SiteLiveConfiguration::fromEnvironment(), array_flip(['enabled', 'socket_url']));
