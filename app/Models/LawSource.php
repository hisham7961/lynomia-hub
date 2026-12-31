<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * نصٌّ رسميٌّ تستند إليه القواعد
 *
 * @property string $id
 * @property string $pack_id
 * @property string $kind
 * @property string $title
 * @property ?string $issuer
 * @property ?string $reference
 * @property ?\Illuminate\Support\Carbon $published_on
 * @property ?string $url
 * @property ?string $created_by
 * @property ?list<string> $hands
 * @property-read ?LawPack $pack
 */
class LawSource extends Model
{
    use HasUuid;

    public const KINDS = ['law' => 'قانون', 'regulation' => 'لائحة تنفيذية', 'decision' => 'قرار', 'guide' => 'دليلٌ من الجهة', 'other' => 'غير ذلك'];

    protected $table = 'law_sources';

    protected $guarded = ['id'];

    protected $casts = ['published_on' => 'date', 'hands' => 'array'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('المصدرُ لا يُحذف: قد تكون قاعدةٌ استندت إليه'));
    }

    /** ما يعرّفه، ويدخل فيما يُوقَّع عليه @return array<string, ?string> */
    public function said(): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'issuer' => $this->issuer, 'reference' => $this->reference, 'published_on' => $this->published_on?->toDateString(), 'url' => $this->url];
    }

    /** في سطر */
    public function line(): string
    {
        return implode('، ', array_filter([$this->title, $this->reference, $this->issuer]));
    }

    /** @return BelongsTo<LawPack, $this> */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(LawPack::class, 'pack_id');
    }
}
