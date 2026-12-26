<?php

declare(strict_types=1);

use FancyGit\Bitbucket\BitbucketProvider;
use GuzzleHttp\Client;

/** The git-bitbucket family through particle-academy/fancy-git-bitbucket. Twin of drive.mjs and drive.py. */
return (require __DIR__.'/../git-hosts/drive.php')($job, static fn (string $token, string $base): BitbucketProvider => new BitbucketProvider(new Client, $token, $base),
    static fn (string $base): array => ['provider' => 'bitbucket', 'owner' => 'team', 'name' => 'app']);
