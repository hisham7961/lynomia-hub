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
 * @property ?array<string, array<string, mixed>> $rights_allowed
 * @property ?int $version_before
 * @property ?\Illuminate\Support\Carbon $proven_at
 * @property ?\Illuminate\Support\Carbon $asked_at
 * @property ?\Illuminate\Support\Carbon $answered_at
 * @property ?\Illuminate\Support\Carbon $failing_since
 * @property ?\Illuminate\Support\Carbon $state_at
 * @property ?string $state_by
 * @property ?string $created_by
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

    public const STATES = [self::DRAFT, self::VALIDATED, self::AUTHORISED, self::TESTED, self::ACTIVE, self::PAUSED, self::NEEDS_AUTHORITY, self::DISCONNECTED, self::RETIRED];

    /** أنهاه شخص. ومن أراده ثانيةً بدأ حساباً جديداً */
    public const OVER = [self::DISCONNECTED, self::RETIRED];

    /** بيانُه يأتي مع Hub */
    public const SHIPPED = 'shipped';

    /** بيانُه كُتب هنا ولم يأتِ مع Hub: كلُّ مضيفٍ فيه يلزمه اعتمادُ شخصٍ ثانٍ */
    public const WRITTEN = 'written';

    /** الحسابُ الذي تدخل ملفّاتُ الشركة باسمه */
    public const FILE = 'file';

    protected $table = 'connect_accounts';

    protected $guarded = ['id'];

    protected $attributes = ['origin' => self::SHIPPED, 'state' => self::DRAFT, 'lock_version' => 1];

    protected $casts = [
        'settings' => 'array', 'manifest_version' => 'integer', 'lock_version' => 'integer',
        'state_at' => 'datetime', 'asked_at' => 'datetime', 'answered_at' => 'datetime', 'failing_since' => 'datetime',
        'rights_allowed' => 'array', 'version_before' => 'integer', 'proven_at' => 'datetime',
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
        return in_array($this->state, self::OVER, true);
    }

    /** لماذا لا ينفع سؤالُه الآن. وnull = لم يفشل شيء، و`answered_at` وحده يقول إنّ شيئاً نفع */
    public function ails(): ?string
    {
        return $this->failing_since === null ? null : $this->failing_why;
    }

    /** @return HasMany<ConnectSecret, $this> ومعها ما انتهى. ولا يقول واحدٌ منها ما هو */
    public function secrets(): HasMany
    {
        return $this->hasMany(ConnectSecret::class, 'connect_account_id');
    }

    /** @return HasMany<ConnectChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(ConnectChange::class, 'connect_account_id');
    }
}
