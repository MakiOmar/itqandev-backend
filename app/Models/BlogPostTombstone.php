<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlogPostTombstone extends Model
{
    protected $fillable = [
        'slug',
    ];
}
