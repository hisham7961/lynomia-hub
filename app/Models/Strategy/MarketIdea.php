<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * بلدٌ اقتُرح سوقاً وقيل إنه لا يناسبنا
 *
 * @property int $id
 * @property string $company_id
 * @property string $country
 * @property list<string> $kinds
 * @property string $why
 * @property string $made_by
 * @property ?\Illuminate\Support\Carbon $updated_at
 */
class MarketIdea extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['kinds' => 'array'];
}
