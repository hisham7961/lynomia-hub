<?php

namespace App\Models\Connect;

use App\Models\Company;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * حسابٌ عند مزوّدٍ تملكه شركةٌ واحدة. أسرارُه في جدولٍ آخر ولا تعود إلى شاشة.
 *
 * @property string $id
 * @property string $company_id
 * @property string $provider
 * @property string $origin
 * @property ?int $manifest_version
 * @property string $name
 * @property ?array<string, scalar|null> $settings
 * @property string $state
 * @property ?string $state_why
 * @property ?string $failing_why
 * @property int $lock_version
 */
class ConnectAccount extends Model
{
    use HasUuid;

    public const DRAFT = 'draft';

    public const VALIDATED = 'validated';

    public const AUTHORISED = 'authorised';

    public const TESTED = 'tested';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const NEEDS_AUTHORITY = 'needs_authority';

    public const DISCONNECTED = 'disconnected';

    public const RETIRED = 'retired';

    /** الحسابُ الذي تدخل ملفّاتُ الشركة باسمه */
    public const FILE = 'file';

    protected $table = 'connect_accounts';

    protected $guarded = ['id'];

    protected $casts = [
        'settings' => 'array', 'manifest_version' => 'integer', 'lock_version' => 'integer',
        'state_at' => 'datetime', 'asked_at' => 'datetime', 'answered_at' => 'datetime', 'failing_since' => 'datetime',
    ];

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /** @return HasMany<ConnectSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(ConnectSource::class, 'connect_account_id');
    }

    /** انتهى أمرُه: لا يُسأل ولا يُعطى حقّاً جديداً */
    public function isOver(): bool
    {
        return in_array($this->state, [self::DISCONNECTED, self::RETIRED], true);
    }
}
