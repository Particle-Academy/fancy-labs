<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A room in the host's own schema: the thing a private channel is about. */
class LabRoom extends Model
{
    protected $table = 'lab_rooms';

    protected $fillable = ['name', 'owner_id'];

    protected $casts = ['owner_id' => 'integer'];
}
