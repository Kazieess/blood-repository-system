<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupRun extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['checksum', 'request_hash'];

    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime'];
    }
}
