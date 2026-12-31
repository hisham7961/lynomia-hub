<?php

namespace App\Models\Strategy;

use App\Models\Competitor;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * صنفٌ يعرضه منافسٌ تتابعه شركة. سعرُه في `competitor_prices`، وما يقابله عندنا يربطه إنسان
 *
 * @property string $id
 * @property string $company_id
 * @property string $competitor_id
 * @property string $name
 * @property ?string $size
 * @property string $period
 * @property ?string $country
 * @property ?string $url
 * @property string $state
 * @property ?\Illuminate\Support\Carbon $state_on
 * @property string $same_key
 * @property ?string $our_module
 * @property ?string $our_id
 * @property ?numeric-string $our_qty
 * @property ?numeric-string $their_qty
 * @property ?string $unit
 * @property ?string $link_note
 * @property ?string $link_print
 * @property ?string $linked_by
 * @property ?\Illuminate\Support\Carbon $linked_at
 * @property ?string $created_by
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CompetitorPrice> $prices
 */
class CompetitorItem extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'shown', 'period' => 'once'];

    protected $casts = ['state_on' => 'date', 'linked_at' => 'datetime', 'our_qty' => 'decimal:3', 'their_qty' => 'decimal:3'];

    protected static function booted(): void
    {
        static::saving(function (self $m) {
            $m->same_key = self::sameKey($m->company_id, $m->competitor_id, $m->name, $m->size, $m->period, $m->country);
        });
    }

    /** الصنفُ نفسُه بكتابةٍ أخرى: بلا فراغاتٍ زائدة ولا حالةِ أحرف */
    public static function sameKey(string $companyId, string $competitorId, string $name, ?string $size, string $period, ?string $country): string
    {
        $fold = fn (?string $s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $s)));

        return sha1(implode('|', [$companyId, $competitorId, $fold($name), $fold($size), $period, $fold($country)]));
    }

    /** @return BelongsTo<Competitor, $this> */
    public function competitor(): BelongsTo
    {
        return $this->belongsTo(Competitor::class, 'competitor_id');
    }

    /** الأحدثُ رؤيةً أولاً، وفي اليوم الواحد ما كُتب آخراً @return HasMany<CompetitorPrice, $this> */
    public function prices(): HasMany
    {
        $many = $this->hasMany(CompetitorPrice::class, 'item_id');
        $many->orderByDesc('seen_on')->orderByDesc('id');

        return $many;
    }
}
