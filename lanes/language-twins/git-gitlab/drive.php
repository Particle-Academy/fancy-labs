<?php

declare(strict_types=1);

use FancyGit\GitLab\GitLabProvider;

/** The git-gitlab family through particle-academy/fancy-git-gitlab. Twin of drive.mjs and drive.py. */
return (require __DIR__.'/../git-hosts/drive.php')($job, GitLabProvider::withToken(...),
    static fn (string $base): array => ['provider' => 'gitlab', 'owner' => 'group/sub', 'name' => 'app', 'baseUrl' => $base]);
