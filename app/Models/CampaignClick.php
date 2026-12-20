<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignClick extends Model
{
    protected $table = 'campaign_clicks';

    protected $fillable = [
        'ref_code',
        'source',
        'campaign',
        'user_agent',
        'ip_address',
        'landing_url',
        'referer',
    ];
}
