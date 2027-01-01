<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * نسخةٌ من موصلٍ كُتب هنا. ما تقوله لا يتغيّر بعد أن تُكتب، ولا تُحذف: يتغيّر حالُها وحدَه. ومن كتب فيها لا يعتمدها،
 * وتُقابَل ببصمتها وببصمة ما اعتُمد كلَّ مرّةٍ يُقرأ بها حساب.
 *
 * @property int $id
 * @property string $company_id
 * @property string $key
 * @property int $version
 * @property array<string, mixed> $told
 * @property string $digest
 * @property string $state
 * @property string $because
 * @property list<string> $authors
 * @property array<string, array<string, mixed>>|null $proven
 * @property string $written_by
 * @property ?\Carbon\CarbonImmutable $written_at
 * @property ?int $over
 * @property ?string $approved_digest
 * @property ?string $decided_by
 * @property ?\Carbon\CarbonImmutable $decided_at
 * @property ?string $decided_why
 * @property ?string $shared_by
 * @property ?\Carbon\CarbonImmutable $shared_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectManifest.php
 */
class ConnectManifest extends Model
{
    public const WAITING = 'waiting';

    public const IN_FORCE = 'in_force';

    /** حلّت محلَّها أخرى. والحساباتُ التي عليها تبقى عليها */
    public const REPLACED = 'replaced';

    /** رُجع عنها إلى ما قبلها */
    public const LEFT = 'left';

    public const REFUSED = 'refused';

    public const WITHDRAWN = 'withdrawn';

    /** لا يقرأ بها حسابٌ بعد الآن */
    public const STOPPED = 'stopped';

    public const STATES = [self::WAITING, self::IN_FORCE, self::REPLACED, self::LEFT, self::REFUSED, self::WITHDRAWN, self::STOPPED];

    /** يجوز أن يكون عليها حساب */
    public const USED = [self::IN_FORCE, self::REPLACED, self::LEFT];

    /** ما كُتب ولا يُكتب مرّةً أخرى */
    private const NEVER_AGAIN = ['company_id', 'key', 'version', 'told', 'digest', 'because', 'authors', 'proven', 'written_by', 'written_at'];

    protected $table = 'connect_manifests';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::WAITING];

    protected $casts = ['told' => 'array', 'version' => 'integer', 'over' => 'integer', 'authors' => 'array', 'proven' => 'array', 'written_at' => Moment::class, 'decided_at' => Moment::class, 'shared_at' => Moment::class];

    protected static function booted(): void
    {
        static::saving(static function (self $one): void {
            $one->setAttribute('waits_key', $one->state === self::WAITING ? $one->key : null);
            $one->setAttribute('live_key', $one->state === self::IN_FORCE ? $one->key : null);
        });
        static::updating(static fn (self $one) => $one->isDirty(self::NEVER_AGAIN) ? throw new LogicException('نسخةُ موصلٍ لا يتغيّر ما كُتب فيها') : null);
        static::deleting(static fn () => throw new LogicException('نسخةُ موصلٍ لا تُحذف'));
    }

    /** @return BelongsTo<User, $this> */
    public function writer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
