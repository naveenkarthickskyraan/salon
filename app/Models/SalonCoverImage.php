<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalonCoverImage extends Model
{
    protected $table = 'salon_cover_images';

    protected $fillable = ['salon_id', 'image_path', 'sort_order'];

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }
}