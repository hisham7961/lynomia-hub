<?php

namespace App\Models;

use App\Support\Access\AccountHands;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasUuid, SoftDeletes, Auditable;
    public $incrementing = false;
    protected $keyType = 'string';

    public const MODULE = 'users';

    /**
     * **حالةُ الحساب ثابتةٌ لا نصٌّ حرّ** (الجولة 1 · F31) — enum التطبيق (درس C10).
     *
     * `users.status` كان يُكتب حرّاً ويُقرأ على غير مقياس: الدخولُ يحجب «موقوف»
     * وحدها، وحارسُ الجلسة لا يقبل إلا «نشط» حرفاً بحرف — فقيمةٌ مكسورةُ الترميز
     * كُتبت يوماً جعلت الحسابَ يدخل ثم يُطرد فوراً، بينما شاشاتٌ تعدّه نشطاً
     * (`!= 'موقوف'`). القاعدة: الكتّابُ يمرّون بـ`in:` على هذه الثوابت، والقرّاءُ
     * يحكمون بـ`isActive()` وحدها — مقياسٌ واحدٌ للجميع.
     */
    public const STATUS_ACTIVE = 'نشط';
    public const STATUS_SUSPENDED = 'موقوف';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    /** محامٍ أو محاسبٌ من خارج المنشأة: لا دورَ له ولا وحدة، وله ما سُلِّم إليه بعينه (`App\Support\Law\Advisers`) */
    public const ADVISER = 'adviser';

    /** من خارج المنشأة: لا يُختار مسؤولاً ولا موافقاً ولا يُعدّ من الفريق */
    public const OUTSIDE = ['client', self::ADVISER];

    /**
     * أعمدةٌ لا تُكتب قيمتُها في سجل التدقيق أبداً — تُستبدَل ببصمة (Auditable::auditRedact).
     * كان تجزيءُ كلمة المرور ورمزُ «تذكّرني» يُختمان في `audits.after` إلى الأبد (v2.399).
     */
    public const AUDIT_SECRET = ['password', 'remember_token', 'totp_secret_cipher', 'recovery_codes'];

    protected $guarded = ['id'];
    protected $hidden = ['password', 'totp_secret_cipher', 'recovery_codes', 'remember_token'];

    protected $casts = [
        'notify_prefs' => 'array',
        'prefs' => 'array',
        'companies' => 'array',
        'clients' => 'array',      // عزل العملاء — نظير عزل الشركات
        'recovery_codes' => 'array',
        'totp_enabled' => 'boolean',
        'totp_secret_cipher' => \App\Casts\EncryptedOrPlain::class,
        'locked_until' => 'datetime',
        'password_changed_at' => 'datetime',
        'email_settled_at' => 'datetime',
        'last_login_at' => 'datetime',
        'company_reach_at' => 'datetime',
        'recovering_until' => 'datetime',
        'company_reach_ok_at' => 'datetime',
        'password' => 'hashed',
    ];

    /** الكلمةُ التي تُحفظ الآن من رابطٍ وصل بريدَه، لا من داخل حسابه */
    private bool $fromOutside = false;

    /** حسابٌ جديد يجد ملفَّه الوظيفي الذي ينتظره — البريد هو الهوية */
    protected static function booted(): void
    {
        static::created(fn (self $u) => \App\Support\Workforce\Staff::linkWaitingFile($u));

        // حارسُ الثوابت — يرفض حالةً خارج allowlist قبل أي كتابة (نمطُ
        // ClientMembership نفسه). يُفحص **المتغيّرُ فقط**: صفٌّ قديمٌ بقيمةٍ
        // مكسورة يبقى قابلاً للحفظ في أعمدةٍ أخرى (عدّادُ الدخول مثلاً)،
        // لكن لا أحدَ يكتب حالةً جديدةً خارج الثوابت بعد اليوم.
        static::saving(function (self $u): void {
            if ($u->isDirty('status') && $u->status !== null
                && ! in_array((string) $u->status, self::STATUSES, true)) {
                throw new \InvalidArgumentException('حالةُ مستخدمٍ غيرُ صالحة: ' . $u->status);
            }
        });

        // من فتح الحساب، ومن يدخله غيرُ صاحبه: من وضع كلمتَه أو كتب بريدَه
        static::creating(function (self $u): void {
            if (! $u->isDirty('made_by') && auth()->id() !== null && hub_has_col('users', 'made_by')) $u->made_by = (string) auth()->id();
        });
        static::saving(AccountHands::mark(...));
        static::saving(\App\Support\Access\CompanyReach::mark(...));
        static::saving(\App\Support\Access\Recovery\RecoveryTerms::guard(...));
        static::saving(\App\Support\Law\Advisers\AdviserAccount::guard(...));

        // سجلُّ كلمات المرور (بندُ الدَّين #15 · AUTH-08): كلُّ كتابةٍ على `password`
        // — من أيِّ مسار — تُدوَّن تجزيئاً هنا لا في كلِّ متحكّمٍ على حدة، فلا مسارَ ينساه.
        static::saved(function (self $u): void {
            if ($u->wasRecentlyCreated ? filled($u->getAttributes()['password'] ?? null) : $u->wasChanged('password')) {
                \App\Support\Security\PasswordHistory::record($u);
            }
            // وتفضيلاتُ الإشعار وحالُ صاحبها محفوظةٌ في الطلب: ما كُتب منها الآن هو ما يُقرأ بعده
            if ($u->wasChanged(['prefs', 'notify_prefs', 'status', 'expires_at'])) \App\Support\Collaboration\NotificationChannels::forget();
        });

        // حسابٌ أُوقف أو حُذف — من أيِّ مسار — يُغلق كلُّ ما فُتح باسمه، فلا يعود حيّاً إن أُعيد تفعيله
        static::updated(function (self $u): void {
            if ($u->wasChanged('status') && ! $u->isActive()) \App\Support\Security\Sessions::closeAll($u, 'إيقافُ الحساب');
            // كلمةٌ جاءت من خارج الحساب: ما رُبط به قبلها قد يكون لمن أُخرج منه
            if ($u->wasChanged('password') && ($u->fromOutside || $u->password_set_by !== null)) \App\Support\Access\Sso\SsoLinks::endAll($u);
            // شركةٌ نُزعت من قائمته، أو دورٌ تبدّل، أو حسابٌ أُوقف: ينتهي ما زِيد له في شركاته
            \App\Support\Access\CompanyGrantDesk::afterAccount($u);
        });
        static::updating(\App\Support\Access\CompanyGrantDesk::beforeReach(...));
        static::deleted(function (self $u): void {
            \App\Support\Security\Sessions::closeAll($u, 'حذفُ الحساب');
            \App\Support\Access\CompanyGrantDesk::afterAccount($u);
        });
    }

    /* ────────── الحالة: تطبيعٌ عند الكتابة وحكمٌ موحّد عند القراءة (F31) ────────── */

    /**
     * تشذيبُ الفراغات ومحارفِ الاتجاه غير المرئية (RTL/LTR marks، NBSP، ZWSP، BOM)
     * — نسخُ «نشط» من مستندٍ أو محادثةٍ يجرّ معه محرفاً خفيّاً فيفشل الحرفيّ.
     */
    public static function normalizeStatus(?string $v): ?string
    {
        if ($v === null) return null;

        $s = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x{00A0}]/u', '', $v);

        return trim($s);
    }

    /** التطبيعُ الدفاعيّ يقع عند المنبع — كلُّ كاتبٍ (نموذج/استيراد/سكربت) يمرّ به */
    public function setStatusAttribute(?string $v): void
    {
        $this->attributes['status'] = self::normalizeStatus($v);
    }

    /**
     * **الحكمُ الواحد**: أنشطٌ هذا الحساب؟ — به يقارن الدخولُ وحارسُ الجلسة
     * وشاشةُ الجدول وفجواتُ التدقيق، فلا يفترق قارئان بعد اليوم.
     * `null` يُقرأ نشطاً (سلوكُ حارس الجلسة التاريخي لصفوفِ ما قبل العمود)،
     * وكلُّ ما سواه يُطبَّع ثم يُقارَن على الثابت — المجهولُ يفشل مغلقاً.
     */
    public function isActive(): bool
    {
        // ومن فُتح استردادُ حسابه مغلقٌ حتى يكتمل أو يُوقف: على كلِّ بابٍ يسأل هنا (`Recoveries`)
        return ! $this->isRecovering() && ($this->status === null || self::normalizeStatus((string) $this->status) === self::STATUS_ACTIVE);
    }

    public function isRecovering(): bool
    {
        return $this->recovering_until?->isFuture() === true;
    }

    /** كلمةٌ اختارها صاحبُ الحساب، فلا يُطلب منه تبديلُها: `$inside` من داخل حسابه بكلمته الحالية، وإلا فمن رابطٍ وصل بريدَه */
    public function choosePassword(string $plain, bool $inside = false): static
    {
        $this->fromOutside = ! $inside;

        return $this->forceFill(['password' => $plain, 'password_changed_at' => now(), 'must_change_password' => false] + AccountHands::chosen($this, $inside));
    }

    /** موقوفٌ أو بقيمةٍ مجهولة — عكسُ `isActive` حرفياً (المجهول يفشل مغلقاً) */
    public function isSuspended(): bool
    {
        return ! $this->isActive();
    }

    /** أيدخل صاحبُه اليوم؟ نشطٌ لم يُحذف ولم تنتهِ مدّتُه. وما لا يدخل لا يُرسَل إليه */
    public function isOpen(): bool
    {
        return $this->deleted_at === null && $this->isActive()
            && ! ($this->expires_at && now()->toDateString() > substr((string) $this->expires_at, 0, 10));
    }

    /**
     * رابطُ الاستعادة يسلك صندوقَ الصادر (قناةُ البريد) لا إشعارَ الإطار — المسارُ
     * الصادرُ الوحيد (بندُ الدَّين #15 · AUTH-09 · PasswordResetController::deliver).
     */
    public function sendPasswordResetNotification($token): void
    {
        \App\Http\Controllers\Web\PasswordResetController::deliver($this, (string) $token);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** من فتح هذا الحساب، ولو حُذف بعده */
    public function madeBy(): BelongsTo
    {
        return $this->evenIfGone('made_by');
    }

    /** من وضع كلمةَ مروره ولم يبدّلها بعد */
    public function passwordSetBy(): BelongsTo
    {
        return $this->evenIfGone('password_set_by');
    }

    private function evenIfGone(string $column): BelongsTo
    {
        $person = $this->belongsTo(self::class, $column);
        $person->withoutGlobalScope(SoftDeletingScope::class);

        return $person;
    }

    /** الملفّ الوظيفي المرتبط بهذا الحساب */
    public function employee(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    /**
     * عضويّاتُه عند العملاء كلُّها، بالمعلَّق والمحذوف. تُحمَّل دفعةً حين يُسأل عن حسابات كثيرة، فيقرؤها `hub_client_ids`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<ClientMembership, $this>
     */
    public function memberships(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        $all = $this->hasMany(ClientMembership::class);
        $all->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)->orderBy('client_id')->orderBy('id');

        return $all;
    }

    public function isOwner(): bool
    {
        return (bool) ($this->role?->is_owner);
    }

    /**
     * حسابُ عميلٍ خارجيّ — المصنِّفُ الصلب (Work OS · SF-1): يُقرأ من عمود
     * `account_type` مباشرةً، ولا يُستنتج من `users.clients` (قد تكون فارغةً
     * لعميلٍ جديدٍ أو مأهولةً لموظفٍ داخليٍّ مخصَّصٍ لعملاء). التصنيفُ بنيويٌّ لا نطاقيّ.
     */
    public function isClientAccount(): bool
    {
        return $this->account_type === 'client';
    }

    /** من يعمل داخل المنشأة وحدَهم: لا عميلَ ولا مستشار. ولا يُقارَن نوعُ الحساب بيدٍ في غير هذا الملفّ (`AccountKindsTest`) */
    public static function inside($q)
    {
        return hub_has_col('users', 'account_type') ? $q->where(fn ($w) => $w->whereNull('users.account_type')->orWhereNotIn('users.account_type', self::OUTSIDE)) : $q;
    }

    public function scopeTeam($q)
    {
        return self::inside($q);
    }

    public function scopeClientAccounts($q)
    {
        return $q->where('users.account_type', 'client');
    }

    /** لقوائمَ تعرض العملاءَ مع الفريق: المستشارُ لا يُختار ولا يُذكر فيها */
    public static function notAdviser($q)
    {
        return hub_has_col('users', 'account_type') ? $q->where(fn ($w) => $w->whereNull('users.account_type')->orWhere('users.account_type', '!=', self::ADVISER)) : $q;
    }

    /** معرّفاتُ المستشارين، لـ`whereIn` */
    public static function advisers(): \Illuminate\Contracts\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('users')->where('account_type', self::ADVISER)->select('id');
    }

    public function scopeNotAdvisers($q)
    {
        return self::notAdviser($q);
    }

    public function isAdviser(): bool
    {
        return $this->account_type === self::ADVISER;
    }

    /** دورُ المستشار لا يُقرأ ولو كُتب على صفِّه: لا مصفوفةَ ولا رايةَ ولا ملكية */
    public function getRoleAttribute(): ?Role
    {
        return $this->isAdviser() ? null : $this->getRelationValue('role');
    }

    /** صلاحية على وحدة: v=عرض a=إضافة e=تعديل d=حذف */
    public function can2(string $module, string $action): bool
    {
        return hub_can($this, $module, $action);
    }

    public function flag(string $f): bool
    {
        return $this->isOwner() || (bool) ($this->role?->flags[$f] ?? false);
    }

    /** المشاريع التي يراها المستخدم عند نطاق "مشاريعه فقط" */
    public function visibleProjectIds(): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            "user:{$this->id}:projects", 300,
            fn () => Project::query()
                ->where('manager_id', $this->id)
                ->orWhereJsonContains('members', $this->id)
                ->pluck('id')->all()
        );
    }
}