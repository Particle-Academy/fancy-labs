<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\LabCharlotteServiceProvider;
use App\Providers\LabChatServiceProvider;
use App\Providers\LabCouncilServiceProvider;
use App\Providers\LabFlowServiceProvider;
use App\Providers\LabHarnessServiceProvider;
use App\Providers\LabJudgingServiceProvider;

return [
    LabHarnessServiceProvider::class,
    LabCharlotteServiceProvider::class,
    LabFlowServiceProvider::class,
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    LabCouncilServiceProvider::class,
    LabJudgingServiceProvider::class,
    LabChatServiceProvider::class,
];
