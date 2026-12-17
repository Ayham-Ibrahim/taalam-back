<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeaturedReview extends Model
{
    protected $fillable = ['review_id', 'sort_order'];

    public function review()
    {
        return $this->belongsTo(Review::class);
    }
}
