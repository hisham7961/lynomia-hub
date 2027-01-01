<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ما قالته صفحةٌ زرناها، بكلامها ورابطها ويوم قراءتها، وقد كتبه منها إنسانٌ سعراً أو جواباً
 *
 * @property string $id
 * @property string $page_id
 * @property string $company_id
 * @property 'answer'|'typed' $kind  `answer` اقتباسٌ لسوق، و`typed` سعرٌ كتبه إنسانٌ وهو يقرؤها
 * @property string $fact_key
 * @property ?string $name
 * @property ?string $amount
 * @property ?string $currency
 * @property string $passage
 * @property string $url
 * @property string $url_key
 * @property ?\Illuminate\Support\Carbon $first_read_at
 * @property ?\Illuminate\Support\Carbon $read_at
 * @property 'accepted' $state
 * @property ?string $why
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $became
 */
class PageFact extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['first_read_at' => 'datetime', 'read_at' => 'datetime', 'decided_at' => 'datetime'];
}
