<?php

return ['default' => 'single', 'channels' => ['single' => ['driver' => 'single', 'path' => getenv('CHART_MAIL_RUN').'/storage/logs/laravel.log', 'level' => 'debug']]];
