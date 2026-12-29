<?php

return ['default' => 'database', 'connections' => ['database' => ['driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs',
    'queue' => 'default', 'retry_after' => 900, 'after_commit' => false]], 'failed' => ['driver' => 'database-uuids', 'database' => 'sqlite', 'table' => 'failed_jobs']];
