<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** ملفات الموظفين */
class Employee extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'employees';
    public const MODULE = 'hr';
    public const DISPLAY = 'name';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'hired' => 'date',
        'salary' => 'decimal:3',
        'allow' => 'decimal:3',
        'iqama_exp' => 'date',
        'pass_exp' => 'date',
        'leave_bal' => 'decimal:3',
        'asset_ids' => 'array',
        'end_date' => 'date',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    /**
     * **الملفُّ والحساب شخصٌ واحد** — السكّة في App\Support\Workforce\Staff، والربط هنا
     * لأنه يجب أن يقع من كل باب: النموذج العام، والاستيراد، والتعيين، والسكربت.
     * ما يُترك للمتحكّمات وحدها يُنسى في بابٍ منها.
     */
    protected static function booted(): void
    {
        // حارس التصعيد على ربط الحساب: تغييرُ user_id — من أي مسار، وأخطرُها النموذجُ
        // العام الذي يكتب الحقل خاماً بلا accountTaken/mayGovern — لا يربط حساباً ذا
        // امتياز (مالك/إدارة مستخدمين) ولا حساباً مأخوذاً بملفٍّ آخر إلا لمن يملك
        // المساسَ به. link() يحرس مساره، وهذا آخرُ خطِّ دفاع يحرس الباقي.
        static::saving(function (self $e) {
            if (! $e->isDirty('user_id') || ! auth()->check()) return;
            // وحسابُ الفاعل نفسِه لا يربطه ولا يفكّه هو، ولو لم يكن ذا امتياز (الربطُ الآليّ بالبريد يتخطّاه: `Staff::attach`)
            abort_if(\App\Support\Workforce\Staff::own($e->user_id) || \App\Support\Workforce\Staff::own($e->getOriginal('user_id')),
                403, \App\Support\Workforce\Staff::OWN);
            if (blank($e->user_id)) {
                // ومن فكّ ملفَّ حسابٍ فيه ما لا يملكه فتح للملفّ حساباً ثانياً يعرف كلمتَه وقرأ به ما في بوّابة صاحبه
                $was = \App\Models\User::find($e->getOriginal('user_id'));
                abort_if($was && \App\Support\Security\Escalation::beyondAccount(auth()->user(), $was) !== null, 403,
                    'في حساب صاحب هذا الملفّ ما لا تملكه، فلا تفكّه عنه: يفكّه مالكُ النظام');

                return;
            }
            if (! ($target = \App\Models\User::find($e->user_id))) return;   // exists:users للمجهول
            abort_unless(\App\Support\Workforce\Staff::mayGovern($target), 403,
                'هذا الحساب ذو امتياز — ربطُه بملفٍّ يتطلب صلاحيةً تعلوه');
            abort_if(\App\Support\Workforce\Staff::accountTaken($target->id, $e->id), 403,
                'هذا الحساب مربوطٌ بملفٍّ آخر — الحساب لصاحبه');
        });

        // وحذفُ المرء ملفَّه فكٌّ له بابٍ آخر: الملفُّ يذهب والحسابُ يبقى (`closeAccount` لا يوقف الفاعلَ نفسَه)
        static::deleting(fn (self $e) => abort_if(\App\Support\Workforce\Staff::own($e->user_id), 403,
            'ملفُّك الوظيفيّ لا تحذفه أنت: يحذفه غيرُك ممّن يحذف ملفّات الموظفين، أو مالكُ النظام'));

        /*
         * **بريدٌ واحدٌ لملفٍّ واحد** (الجولة 2 · G13) — الطرفُ الغائبُ من قاعدة
         * «البريد هو الهوية».
         *
         * حُفظ موظّفٌ جديدٌ ببريدِ موظّفٍ قائم فجاء «أُضيف السجل بنجاح» بلا كلمة،
         * بينما منطقُ الربطِ كلُّه (`Staff::makeAccountResult` و`linkByEmail`)
         * يقرأ البريدَ هويّةً: فبقي ملفّان يتنازعان حساباً واحداً، أوّلُهما يظفر
         * به والثاني بلا وصولٍ أبداً ولا أحدَ يعلم لِمَ. «لا حساب يُقتسَم» كان
         * مفروضاً على طرفِ الحساب وحدَه، وهذا نظيرُه على طرفِ الملفّ.
         *
         * **ليس تضييقاً تحسينيّاً بل إغلاقُ عيبٍ مثبَت** — ومع ذلك يلزمه نمطُ
         * «من كان يقدر يبقى يقدر»: الحارسُ يقع على **بابِ الإنسان**
         * (`auth()->check()`) كنظيرِه فوقه حرفياً، فالبذّارُ والسكربتاتُ والهجراتُ
         * وما بُني من بياناتٍ قبل اليوم لا تُمسّ — وأيُّ صفٍّ تاريخيٍّ مكرّرٍ يبقى
         * محفوظاً قابلاً للتحرير. والرفضُ **خطأُ تحقّقٍ على حقل البريد** لا 403:
         * الرسالةُ تعود إلى النموذج مع المدخلات وتُسمّي صاحبَ البريد، فيعرف
         * المستخدمُ أين يذهب بدل صفحةِ منعٍ لا تدلّ.
         */
        static::saving(function (self $e) {
            if (! $e->isDirty('email') || blank($e->email) || ! auth()->check()) return;

            $other = \App\Support\Workforce\Staff::fileHoldingEmail((string) $e->email, $e->exists ? $e->getKey() : null);
            if (! $other) return;

            throw \Illuminate\Validation\ValidationException::withMessages(['email' =>
                'هذا البريد لملفّ «' . $other->name . '» الوظيفيّ — والبريدُ هو هويةُ الحساب فلا يقتسمه ملفّان.'
                . ' استعمل بريداً آخر لهذا الملفّ، أو عدّل الملفَّ القائم إن كان الشخصَ نفسَه.']);
        });

        // إضافةُ ملفٍّ لبريدٍ له حسابٌ حرّ تربطهما فوراً — لا إنشاء ولا سرقةَ مربوط
        static::created(fn (self $e) => \App\Support\Workforce\Staff::linkByEmail($e));

        static::updated(function (self $e) {
            $was = (string) $e->getOriginal('status');
            $now = (string) $e->status;
            if ($was === $now) return;

            $openBefore = in_array($was, \App\Support\Workforce\Staff::OPEN, true);
            $openNow = in_array($now, \App\Support\Workforce\Staff::OPEN, true);

            // انتهت خدمتُه أو أُوقف: يُغلق البابُ فوراً، لا حين يتذكّر أحد
            if ($openBefore && ! $openNow) \App\Support\Workforce\Staff::closeAccount($e, 'حالة الملف: ' . $now);
            // وعاد: يُبلَّغ من يدير المستخدمين — إعادةُ الوصول قرارٌ لا أثرٌ جانبي
            if (! $openBefore && $openNow) \App\Support\Workforce\Staff::announceReturn($e);
        });

        static::deleted(fn (self $e) => \App\Support\Workforce\Staff::closeAccount($e, 'حُذف ملفه الوظيفي'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Company::class, 'company_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'manager_id');
    }

    /* ────────── العهدة المالية (Work OS · الطور E · WP-E.1) ────────── */

    /**
     * حركاتُ عهدةِ الموظف المالية — دفترٌ ثابتٌ يُضاف ولا يُعدَّل. ترتيبٌ حتميّ
     * (زمنُ الحركة ثم id) فلا قرعةَ عند تساوي الأزمنة (درسُ CLAUDE.md · C13).
     */
    public function custodyMoves(): HasMany
    {
        return $this->hasMany(\App\Models\EmployeeCustodyMove::class, 'employee_id')
            ->orderBy('at')->orderBy('id');
    }

    /**
     * رصيدُ العهدة **مشتقٌّ لا مخزَّن** — مجموعُ (الإشارة × المبلغ) يُحسَب على
     * القراءة. لا عمودَ رصيدٍ يُحرَّر أو يُزوَّر (نمطُ الرصيد المشتقّ)؛ حركةُ العكس
     * تُصافي الأصلَ إلى صفرٍ بلا مسحِ الأثر. الاستعلامُ يختار **مُجمَّعاً فقط** فهو
     * آمنٌ تحت `ONLY_FULL_GROUP_BY` (C13).
     */
    public function getCustodyBalanceAttribute(): float
    {
        $row = \App\Models\EmployeeCustodyMove::query()
            ->where('employee_id', $this->getKey())
            ->selectRaw('COALESCE(SUM(sign * amount), 0) AS bal')
            ->first();

        return round((float) ($row->bal ?? 0), 3);
    }
}
