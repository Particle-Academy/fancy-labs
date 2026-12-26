<?php

declare(strict_types=1);

namespace LabAgentFlo;

use Illuminate\Foundation\Auth\User;

/** The consumer's own person model; never a canonical application account. */
final class Participant extends User
{
    protected $table = 'participants';

    protected $guarded = [];
}
