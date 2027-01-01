<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * قوائمُ مجموعةٍ لفترة، مجمَّدةً كما أُعدّت. لا يتغيّر مضمونُها: يُكتب عليها القرارُ مرّةً، ثم أنها استُبدلت
 *
 * @property string $id
 * @property string $group_id
 * @property string $from_day
 * @property string $to_day
 * @property string $state
 * @property string $content
 * @property string $hash
 * @property array<string, list<string>> $hands من له يدٌ فيها ⇒ ما كتب (`Hands::WHY`)
 * @property ?string $note
 * @property string $prepared_by
 * @property ?\Illuminate\Support\Carbon $prepared_at
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $decision_reason
 * @property ?\Illuminate\Support\Carbon $replaced_at
 * @property ?string $live_key
 */
class GroupRun extends Model
{
    use HasUuid;

    public const STATES = ['waiting' => 'تنتظر الاعتماد', 'approved' => 'معتمدة', 'refused' => 'رُدّت', 'withdrawn' => 'سُحبت'];

    protected $table = 'company_group_runs';

    protected $guarded = ['id'];

    protected $casts = ['hands' => 'array', 'prepared_at' => 'datetime', 'decided_at' => 'datetime', 'replaced_at' => 'datetime'];

    protected static function booted(): void
    {
        // واحدةٌ منتظرةٌ وواحدةٌ معتمدةٌ لكلِّ فترة: من الحال وحدَها فلا تُنسى
        static::saving(function (self $r): void {
            $r->live_key = in_array($r->state, ['waiting', 'approved'], true) && $r->replaced_at === null ? "{$r->group_id}:{$r->from()}:{$r->to()}:{$r->state}" : null;
        });
        static::updating(function (self $r) {
            $may = $r->getOriginal('state') === 'waiting' ? ['state', 'decided_by', 'decided_at', 'decision_reason'] : ['replaced_at'];
            if (array_diff(array_keys($r->getDirty()), [...$may, 'live_key', 'updated_at'])) throw new \LogicException('القوائمُ المعدَّةُ لا تتغيّر، بل تُعدّ غيرُها');
        });
        static::deleting(fn () => throw new \LogicException('قوائمُ المجموعة لا تُحذف'));
    }

    public function from(): string
    {
        return substr((string) $this->from_day, 0, 10);
    }

    public function to(): string
    {
        return substr((string) $this->to_day, 0, 10);
    }

    /** ما جُمِّد. وما تبدّل في القاعدة عن بصمته لا يُقرأ @return array<string, mixed> */
    public function frozen(): array
    {
        if (! hash_equals($this->hash, hash('sha256', $this->content))) throw new \RuntimeException('قوائمُ المجموعة لا تطابق بصمتَها');

        return json_decode($this->content, true, 64, JSON_THROW_ON_ERROR);
    }

    public function label(): string
    {
        return $this->replaced_at !== null ? 'استُبدلت' : (self::STATES[$this->state] ?? $this->state);
    }
}
