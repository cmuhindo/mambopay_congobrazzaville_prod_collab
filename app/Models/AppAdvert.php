<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppAdvert extends Model
{
    use HasFactory;
    protected $table = 'app_adverts';

    protected $fillable = [
        'title',
        'description',
        'image_path',
        'link',
        'metadata',
        'is_active',
    ];

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
    ];
}
