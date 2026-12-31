<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** حملةٌ لشركة: متى، وأين، وبأيِّ عملة. يكتبه `Support\Marketing\MarketDesk` وحدَه */
class MarketingCampaign extends Model
{
    use HasUuid;

    protected $table = 'marketing_campaigns';

    protected $guarded = ['id'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'planned' => 'decimal:3', 'lock_version' => 'integer'];
}
