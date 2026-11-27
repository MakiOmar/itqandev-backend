<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SearchInsight extends Model
{
    protected $fillable = [
        'page_url',
        'query',
        'locale',
        'clicks',
        'impressions',
        'ctr',
        'position',
        'window_start',
        'window_end',
        'content_type',
        'content_id',
        'acted_at',
    ];

    protected $casts = [
        'clicks' => 'integer',
        'impressions' => 'integer',
        'ctr' => 'float',
        'position' => 'float',
        'window_start' => 'date',
        'window_end' => 'date',
        'acted_at' => 'datetime',
        'content_id' => 'integer',
    ];
}
