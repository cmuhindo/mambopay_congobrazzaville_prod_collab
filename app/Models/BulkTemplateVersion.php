<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BulkTemplateVersion extends Model
{
    protected $fillable = [
        'version',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    public function fields(): HasMany
    {
        return $this->hasMany(BulkTemplateField::class)->orderBy('display_order')->orderBy('id');
    }
}
