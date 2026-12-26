<?php

use App\Support\LocalDeploymentData;

$path = (string) env('FLABS_LOCAL_CONFIG', base_path('local/lab.json'));

return ['path' => $path, 'data' => LocalDeploymentData::read($path)];
