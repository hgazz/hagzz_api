<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignLead extends Model
{
    protected $table = 'campaign_leads';

    protected $fillable = [
        'ref_code',
        'name',
        'phone',
        'source',
        'campaign',
        'trial_months',
        'status',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'trial_months' => 'integer',
    ];
}
