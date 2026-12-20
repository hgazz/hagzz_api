<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignLink extends Model
{
    protected $table = 'campaign_links';

    protected $fillable = [
        'ref_code',
        'label',
        'contact_name',
        'contact_phone',
        'contact_email',
        'source',
        'campaign',
        'trial_months',
        'created_by',
    ];

    protected $casts = [
        'trial_months' => 'integer',
    ];
}
