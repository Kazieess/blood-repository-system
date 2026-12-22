<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockRule extends Model
{
    use SoftDeletes;

    protected $hidden = ['created_by', 'archive_key', 'deleted_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_by' => 'integer', 'recipient_ids' => 'array', 'active' => 'boolean', 'version' => 'integer', 'threshold' => 'integer'];
    }
}
