<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * قرارٌ واحدٌ للمالك: من يُعتمد قولُه في نوعِ حقيقةٍ عند شركةٍ من يومٍ إلى يوم. لا يُعدَّل: التغييرُ نسخةٌ بعده.
 * يكتبه `App\Support\Fabric\Authority\Authorities` وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricAuthority.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $fact
 * @property int $version
 * @property string $from_day
 * @property ?string $to_day
 * @property string $because
 * @property ?array<string, mixed> $compared
 * @property string $made_by
 * @property string $made_at
 * @property-read ?User $madeBy
 * @property-read \Illuminate\Database\Eloquent\Collection<int, FabricAuthorityVoice> $voices
 */
class FabricAuthority extends Model
{
    public $timestamps = false;

    protected $table = 'fabric_authorities';

    protected $guarded = ['*'];

    protected $casts = ['version' => 'integer', 'compared' => 'array'];

    /** @return HasMany<FabricAuthorityVoice, $this> */
    public function voices(): HasMany
    {
        return tap($this->hasMany(FabricAuthorityVoice::class), static fn (HasMany $its) => $its->orderBy('place')->orderBy('id'));
    }

    /** @return BelongsTo<User, $this> */
    public function madeBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }
}
