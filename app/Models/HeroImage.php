<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HeroImage extends Model
{
    protected $fillable = ['path', 'background_path', 'type', 'config', 'sort_order', 'gradient'];

    protected function casts(): array
    {
        return ['gradient' => 'array', 'config' => 'array'];
    }
}
