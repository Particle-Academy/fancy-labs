<?php

declare(strict_types=1);

use FancyGit\GitHub\GitHubProvider;

/** The git-github family through particle-academy/fancy-git-github. Twin of drive.mjs and drive.py. */
return (require __DIR__.'/../git-hosts/drive.php')($job, GitHubProvider::withToken(...),
    static fn (string $base): array => ['provider' => 'github', 'owner' => 'octo', 'name' => 'app', 'baseUrl' => $base]);
