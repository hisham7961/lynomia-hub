<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * **نسخةُ شروط موظفٍ رقميّ.** المسودةُ تُحرَّر، وما حُسم (اعتماداً أو رفضاً) لا يُعدَّل ولا يُحذف: التغييرُ نسخةٌ جديدة.
 *
 * @property string $id
 * @property string $deployment_id
 * @property int $number
 * @property string $state
 * @property string $responsible_user_id
 * @property list<string> $skills
 * @property int $level
 * @property ?string $cadence
 * @property int $run_cap_micro
 * @property int $month_cap_micro
 * @property ?string $instructions
 * @property ?string $digest
 * @property ?string $created_by
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $decision_note
 * @property-read ?User $responsible
 */
class AiDeploymentVersion extends Model
{
    use HasUuid;

    protected $table = 'ai_deployment_versions';

    protected $guarded = ['id'];

    protected $casts = ['skills' => 'array', 'number' => 'integer', 'level' => 'integer', 'run_cap_micro' => 'integer', 'month_cap_micro' => 'integer', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        $keep = function (self $v): void {
            if ($v->getOriginal('state') !== 'draft') throw new \LogicException('نسخةٌ حُسمت لا تُعدَّل ولا تُحذف — اكتب نسخةً جديدة');
        };
        static::updating($keep);
        static::deleting($keep);
    }

    /** بصمةُ الشروط: ما كُتب خارج هذا النموذج بعد الاعتماد يُكشف بها (`Judge`) */
    public function seal(): string
    {
        $skills = array_values((array) $this->skills);
        sort($skills);

        return hash('sha256', implode("\n", [$this->deployment_id, $this->number, $this->responsible_user_id, implode(',', $skills), $this->level,
            (string) $this->cadence, $this->run_cap_micro, $this->month_cap_micro, (string) $this->instructions]));
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }
}
