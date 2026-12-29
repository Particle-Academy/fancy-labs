<?php

return ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => getenv('DB_DATABASE'),
    'prefix' => '', 'foreign_key_constraints' => true]], 'migrations' => ['table' => 'migrations']];
