<?php

namespace App\Models\Connect;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ملفٌّ أحضره شخصٌ إلى مصدر: نُظر فيه، ثم أُدخل أو تُرك أو استُرجع. وتبقى هنا أعدادُ صفوفه وأيّامُه، والملفُّ نفسُه يقف مختوماً
 * حتى يُفعل به شيءٌ ثم يُمحى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectImport.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property string $file_name
 * @property string $file_sha256
 * @property int $file_bytes
 * @property string $format
 * @property ?string $letters
 * @property ?string $file_path
 * @property ?\Illuminate\Support\Carbon $kept_until
 * @property ?\Illuminate\Support\Carbon $file_gone_at
 * @property ?string $kind
 * @property ?string $dataset
 * @property ?int $connect_mapping_id
 * @property array<string, mixed> $told
 * @property array<string, mixed> $found
 * @property ?string $looked_digest
 * @property ?string $taken_key
 * @property string $state
 * @property ?string $state_why
 * @property int $turn
 * @property int $tries
 * @property ?\Illuminate\Support\Carbon $busy_until
 * @property array<string, int> $done
 * @property int $rows_read
 * @property int $rows_fresh
 * @property int $rows_changed
 * @property int $rows_same
 * @property int $rows_older
 * @property int $rows_refused
 * @property int $rows_gone
 * @property ?\Carbon\CarbonImmutable $covers_from
 * @property ?\Carbon\CarbonImmutable $covers_to
 * @property ?string $account_digest
 * @property ?string $account_hint
 * @property string $brought_by
 * @property string $looked_by
 * @property \Illuminate\Support\Carbon $looked_at
 * @property ?string $taken_by
 * @property ?\Illuminate\Support\Carbon $taken_at
 * @property ?string $undone_by
 * @property ?\Illuminate\Support\Carbon $undone_at
 * @property ?string $undone_because
 * @property ?string $undone_from
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read ?ConnectSource $source
 * @property-read ?ConnectMapping $mapping
 * @property-read ?User $broughtBy
 * @property-read ?User $lookedBy
 * @property-read ?User $takenBy
 * @property-read ?User $undoneBy
 */
class ConnectImport extends Model
{
    public const LOOKING = 'looking';

    public const LOOKED = 'looked';

    public const TAKING = 'taking';

    public const TAKEN = 'taken';

    /** انقطع الإدخال. ما دخل يبقى، ويُستأنف ما بقي الملفّ */
    public const STOPPED = 'stopped';

    public const UNDOING = 'undoing';

    public const UNDONE = 'undone';

    /** لم يُدخله أحدٌ في وقته، أو قال أحدٌ إنه لا يُراد */
    public const LET_GO = 'let_go';

    public const STATES = [self::LOOKING, self::LOOKED, self::TAKING, self::TAKEN, self::STOPPED, self::UNDOING, self::UNDONE, self::LET_GO];

    /** ما ينتظر عملاً، لا شخصاً */
    public const AT_WORK = [self::LOOKING, self::TAKING, self::UNDOING];

    /** ما تقوم صفوفُه، كلُّها أو بعضُها */
    public const HOLDS = [self::TAKING, self::TAKEN, self::STOPPED];

    protected $table = 'connect_imports';

    protected $guarded = ['id'];

    protected $attributes = ['told' => '{}', 'found' => '{}', 'done' => '{}', 'turn' => 0, 'tries' => 0, 'rows_read' => 0, 'rows_fresh' => 0, 'rows_changed' => 0, 'rows_same' => 0, 'rows_older' => 0, 'rows_refused' => 0, 'rows_gone' => 0];

    protected $casts = [
        'told' => 'array', 'found' => 'array', 'done' => 'array', 'connect_mapping_id' => 'integer', 'file_bytes' => 'integer', 'turn' => 'integer', 'tries' => 'integer',
        'rows_read' => 'integer', 'rows_fresh' => 'integer', 'rows_changed' => 'integer', 'rows_same' => 'integer', 'rows_older' => 'integer', 'rows_refused' => 'integer', 'rows_gone' => 'integer',
        'covers_from' => 'immutable_date', 'covers_to' => 'immutable_date', 'kept_until' => 'datetime', 'file_gone_at' => 'datetime', 'busy_until' => 'datetime',
        'looked_at' => 'datetime', 'taken_at' => 'datetime', 'undone_at' => 'datetime',
    ];

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }

    /** @return BelongsTo<ConnectMapping, $this> */
    public function mapping(): BelongsTo
    {
        return $this->belongsTo(ConnectMapping::class, 'connect_mapping_id');
    }

    /** @return HasMany<ConnectImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ConnectImportRow::class, 'connect_import_id');
    }

    /** @return BelongsTo<User, $this> */
    public function broughtBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'brought_by');
    }

    /** @return BelongsTo<User, $this> */
    public function lookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'looked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /** الملفُّ الواحدُ مرّةً للأشياء نفسِها من مصدرٍ واحد، مهما كثر من يُدخله في اللحظة نفسِها */
    public static function onceKey(string $source, string $dataset, string $sha256): string
    {
        return hash('sha256', $source . '|' . $dataset . '|' . $sha256);
    }
}
