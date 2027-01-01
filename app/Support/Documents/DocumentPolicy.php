<?php

namespace App\Support\Documents;

use App\Models\Attachment;
use App\Models\User;
use App\Support\Insights\Duties\Filings\FilingPapers;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **سياسةُ الوصولِ للوثائق على مستوى المورد** (Permissions 360 · وثائق · المستوى 5/6).
 *
 * **لا محرّكُ توثيقٍ ثانٍ:** القرارُ الأساسُ يبقى في المحرّكِ القائم — رؤيةُ السجلِّ الأمِّ
 * ونطاقُه وحدُّ العميل عبر `AttachmentService::guardRecord` (يُستدعى قبلَ هذه الطبقةِ في
 * سكّةِ التنزيلِ/المعاينة). هنا **طبقةُ استثناءٍ صريحةٍ فوقَه فقط**: يمنحُ المالكُ سماحاً أو
 * منعاً **لوثيقةٍ بعينها** لدورٍ أو مستخدمٍ — مربوطاً بمعرِّفِ الموردِ المستقرّ (لا باسم الملف).
 *
 * **الأسبقيّةُ الحتميّة** (تُطبَّق بعدَ نجاحِ guardRecord):
 *   1) المالك ⇒ سماح.
 *   2) قاعدةُ المستخدمِ الصريحة (الأخصّ): منعٌ يعلو سماحاً.
 *   3) قاعدةُ الدورِ الصريحة: منعٌ يعلو سماحاً.
 *   4) بوّابةُ تصنيفِ السجلِّ الأمّ (الجولة 1 · F21): سجلٌّ موسومٌ «سري» في حقلِ `secrecy`
 *      يستلزمُ (docsec) على وحدتِه — إلا لرافعِ الوثيقةِ نفسِه (والمالكُ تجاوزَ في 1).
 *   5) بوّابةُ الحساسية: نوعٌ حسّاسٌ (config/hub_docs · sec) بلا قاعدةٍ صريحةٍ أعلاه يستلزمُ
 *      تصريحَ (docsec) للوحدة (config/hub_permissions) — وإلا مُنع.
 *   6) الافتراض ⇒ سماح (السجلُّ الأمُّ مرئيٌّ أصلاً).
 *
 * فلا توسيعٌ صامتٌ: بلا قاعدةٍ صريحة، يبقى السلوكُ كما كان (وصولٌ بصلاحيةِ السجل).
 *
 * **وقبل ذلك كلِّه السريةُ المهنية** (الأصل: premier-dash bcbd06372 backend/app/Models/Scopes/PrivilegeScope.php): ورقةٌ بين
 * الشركة ومحاميها لا وجودَ لها لمن لا يحمل إذنَها، ولا يفتحها له سماحٌ صريحٌ ولا أنه رافعُها. غائبةٌ لا محجوبة: قولُ «هنا ورقةٌ لا
 * تراها» يخبره أنّ محامياً استُشير. وما يخرج من النظام (نموذجٌ ورابطٌ وحزمةٌ وتصديرٌ وتكامل) لا يحملها ولو كان الطالبُ مالكاً.
 */
class DocumentPolicy
{
    /** إذنُها على وحدة `companies`، مع أذون الملف القانوني (config/hub_permissions.php) */
    public const PRIVILEGED = 'lawPrivileged';

    /** ليست له: يُجاب كمن سأل عن رقمٍ لا وجودَ له */
    public const HELD = 'DENIED_PRIVILEGED';

    /** مرفقٌ ⇒ أسريٌّ مهنياً هو؟ للطلب الواحد @var array<string, bool> */
    protected static array $heldMemo = [];

    /** أيُبنى الآن استعلامٌ يحتاج أن يعرف بها؟ (`withHeld`) */
    private static bool $counted = false;

    /** مذكّرةُ قواعدِ المرفقاتِ للطلبِ الواحد — منعُ N+1 عند سردِ مرفقاتٍ كثيرة */
    protected static array $memo = [];

    /** مذكّرةُ تصنيفِ السجلِّ الأمّ للطلب الواحد (module|record_id ⇒ «سري»؟) */
    protected static array $secrecyMemo = [];

    /** قواعدُ الوصولِ لهذا المرفق (مصفوفةٌ من صفوفٍ خام) — مخزّنةٌ للطلب */
    public static function rulesFor(string $attachmentId): array
    {
        if (array_key_exists($attachmentId, self::$memo)) return self::$memo[$attachmentId];
        if (! Schema::hasTable('document_access_rules')) return self::$memo[$attachmentId] = [];

        return self::$memo[$attachmentId] = DB::table('document_access_rules')
            ->where('resource_type', 'attachment')->where('resource_id', $attachmentId)
            ->get(['principal_type', 'principal_id', 'effect', 'action'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /**
     * **تحميلٌ دفعيٌّ** لقواعدِ مجموعةِ مرفقاتٍ في استعلامٍ واحد — يملأ المذكّرةَ مسبقاً
     * كي لا يضربَ سردُ قائمةٍ (فلترةُ الرؤية/العدّ) قاعدةَ البيانات مرّةً لكلِّ مرفق.
     * المعرِّفاتُ التي لا قاعدةَ لها تُخزَّن مصفوفةً فارغةً فلا تُعاد استعلاماً.
     *
     * @param  iterable<string>  $attachmentIds
     */
    public static function primeMemo(iterable $attachmentIds): void
    {
        $attachmentIds = is_array($attachmentIds) ? $attachmentIds : iterator_to_array($attachmentIds, false);
        FilingPapers::prime(array_values(array_unique(array_filter(array_map('strval', $attachmentIds)))));
        $ids = [];
        foreach ($attachmentIds as $id) {
            $id = (string) $id;
            if ($id !== '' && ! array_key_exists($id, self::$memo)) $ids[$id] = true;
        }
        if (! $ids) return;
        $held = array_flip(self::heldAmong(array_map('strval', array_keys($ids))));
        foreach ($ids as $id => $_) self::$heldMemo[$id] = isset($held[$id]);
        if (! Schema::hasTable('document_access_rules')) {
            foreach ($ids as $id => $_) self::$memo[$id] = [];

            return;
        }

        $grouped = DB::table('document_access_rules')
            ->where('resource_type', 'attachment')
            ->whereIn('resource_id', array_keys($ids))
            ->get(['resource_id', 'principal_type', 'principal_id', 'effect', 'action'])
            ->groupBy('resource_id');

        foreach ($ids as $id => $_) {
            self::$memo[$id] = ($grouped[$id] ?? collect())
                ->map(fn ($r) => ['principal_type' => $r->principal_type, 'principal_id' => $r->principal_id,
                    'effect' => $r->effect, 'action' => $r->action])->all();
        }
    }

    /** يُبطِل المذكّرةَ لمرفقٍ (يُستدعى بعدَ إضافةِ/حذفِ قاعدة) */
    public static function forget(?string $attachmentId = null): void
    {
        FilingPapers::forget($attachmentId);
        if ($attachmentId === null) { self::$memo = []; self::$secrecyMemo = []; self::$heldMemo = []; }
        else unset(self::$memo[$attachmentId], self::$heldMemo[$attachmentId]);
    }

    // ── السريةُ المهنية ──

    /** أله أن يعرف بها؟ حسابُ العميل ومفتاحُ التكامل لا، أيّاً كان صاحبُهما */
    public static function opensPrivileged(?User $user): bool
    {
        return $user !== null && ! hub_is_client($user) && hub_can($user, 'companies', self::PRIVILEGED) && ! request()->attributes->has('api_token');
    }

    /** ما لهذا القارئ أن يعرف بوجوده من جدول `documents` أو `attachments` @param 'documents'|'attachments' $table */
    public static function known($q, ?User $user, string $table)
    {
        if (self::$counted) return $q;
        if (! self::opensPrivileged($user)) $q = self::unprivileged($q, $table);

        // وورقةُ التقديم لأهل شركته، والخاصُّ لمن يراه
        return $table === 'attachments' ? FilingPapers::known($q, $user) : $q;
    }

    /**
     * استعلامٌ يُبنى ومعه السريُّ مهنياً، لمن يقول عنه «لم يعد موجوداً» ولا يقول ما هو (مزامنةُ الجوال).
     *
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    public static function withHeld(callable $build): mixed
    {
        self::$counted = true;
        try {
            return $build();
        } finally {
            self::$counted = false;
        }
    }

    /** المرفقُ بمعرّفه لأبواب التنزيل والمعاينة والحذف والضبط: ما ليس له أن يعرف به كرقمٍ لا وجودَ له، حرفاً */
    public static function find(string $id): Attachment
    {
        return self::known(Attachment::query(), auth()->user(), 'attachments')->findOrFail($id);
    }

    /** ما يجوز أن يخرج من النظام: لا يُستثنى منه أحد، ولا المالك @param 'documents'|'attachments' $table */
    public static function outward($q, string $table)
    {
        $q = self::unprivileged($q, $table);

        return $table === 'attachments' ? FilingPapers::outward($q) : $q;
    }

    private static function unprivileged($q, string $table)
    {
        if (! SchemaCache::hasColumn($table, 'privileged_at')) return $q;

        return $table === 'documents' ? $q->whereNull('documents.privileged_at') : $q->whereNot(fn ($w) => self::held($w));
    }

    /** بوسمه، أو بوسم الوثيقة التي هو ملفُّها: فما يُرفع على وثيقةٍ موسومةٍ موسومٌ من ساعته */
    private static function held($attachments): void
    {
        $attachments->whereNotNull('attachments.privileged_at')->orWhere(fn ($w) => $w->where('attachments.module', 'files')
            ->whereIn('attachments.record_id', DB::table('documents')->whereNotNull('privileged_at')->select('id')));
    }

    public static function privileged(Attachment $a): bool
    {
        $id = (string) $a->getKey();

        // من الجدول لا من النموذج: قد يكون حُمل ببعض أعمدته
        return self::$heldMemo[$id] ??= self::heldAmong([$id]) !== [];
    }

    /** أيجوز أن يخرج من النظام؟ */
    public static function mayLeave(Attachment $a): bool
    {
        return ! self::privileged($a) && ! FilingPapers::stays((string) $a->getKey());
    }

    public static function privilegedDocument(string $id): bool
    {
        return SchemaCache::hasColumn('documents', 'privileged_at') && DB::table('documents')->where('id', $id)->whereNotNull('privileged_at')->exists();
    }

    /** معرّفاتُ الوثائق السرية مهنياً @return array<string, true> */
    public static function privilegedDocuments(): array
    {
        return SchemaCache::hasColumn('documents', 'privileged_at') ? array_fill_keys(DB::table('documents')->whereNotNull('privileged_at')->pluck('id')->all(), true) : [];
    }

    /** @param list<string> $ids @return list<string> السريُّ منها، ومنها المحذوف */
    private static function heldAmong(array $ids): array
    {
        if (! SchemaCache::hasColumn('attachments', 'privileged_at')) return [];
        $held = [];
        foreach (array_chunk($ids, 500) as $some) {
            array_push($held, ...DB::table('attachments')->whereIn('id', $some)->where(fn ($w) => self::held($w))->orderBy('id')->pluck('id')->map('strval')->all());
        }

        return $held;
    }

    /**
     * **هل السجلُّ الأمُّ موسومٌ «سري»؟** (الجولة 1 · F21) — يقرأ حقلَ `secrecy` من
     * تعريفِ الوحدة (أيُّ وحدةٍ تحمله، لا `files` بعينها — نظيرُ `auditClassifiedAccess`)
     * ثم قيمةَ السجلِّ الأمّ. «سري» **حصراً**: «داخلي»/«عام» لا يمسّهما هذا التضييق.
     * مُذكَّرٌ بالسجلِّ (module|record_id) فمرفقاتُ السجلِّ الواحدِ استعلامٌ واحد.
     */
    public static function parentRecordSecret(Attachment $a): bool
    {
        $key = (string) $a->module . '|' . (string) $a->record_id;
        if (array_key_exists($key, self::$secrecyMemo)) return self::$secrecyMemo[$key];

        $def = hub_mod((string) $a->module);
        if (! $def || ! $a->record_id
            || ! collect($def['fields'] ?? [])->firstWhere('col', 'secrecy')) {
            return self::$secrecyMemo[$key] = false;
        }
        $class = '\\App\\Models\\' . ($def['model'] ?? '');
        if (! class_exists($class)) return self::$secrecyMemo[$key] = false;

        return self::$secrecyMemo[$key] =
            (string) ($class::whereKey($a->record_id)->value('secrecy') ?? '') === 'سري';
    }

    /**
     * **مرئيٌّ في القوائم؟** الوثيقةُ تُعرَض إن أمكن للمستخدمِ معاينتُها **أو** تنزيلُها.
     * تُخفى فقط حين يُمنَع كلاهما صراحةً (قاعدةُ منعٍ `*`) — فلا يُكشَف اسمُها ولا وجودُها
     * ولا تُعدُّ. (المالكُ يتجاوز، فيرى الكلَّ ويُدير القواعد.)
     */
    public static function listable(?User $user, Attachment $a): bool
    {
        return self::allows($user, $a, 'preview') || self::allows($user, $a, 'download');
    }

    /**
     * يُرشِّح مجموعةَ مرفقاتٍ إلى ما يجوزُ لهذا المستخدمِ **رؤيتُه في قائمة** — بتحميلٍ
     * دفعيٍّ للقواعدِ أوّلاً (بلا N+1). يُعيد نوعَ المجموعةِ نفسَه (Eloquent/Support).
     */
    public static function filterListable(?User $user, $attachments)
    {
        // بلا مستخدمٍ لا قاعدةَ طرفٍ تُقيَّم (الطبقةُ لكلِّ طرفٍ بعينه)، والمحتوى نفسُه
        // يظلّ محروساً بالمصادقةِ عند att.dl/att.view. فلا نُخفي القائمةَ كلَّها لغياب طرف.
        if (! $user) return $attachments;
        self::primeMemo($attachments->pluck('id'));

        return $attachments->filter(fn ($a) => self::listable($user, $a))->values();
    }

    /**
     * **القرارُ الاستثنائيُّ المجرَّد** (لا يُغني عن guardRecord — يُطبَّق فوقَه).
     * @return array{allowed:bool, state:string, reason:string}
     */
    public static function decide(?User $user, Attachment $a, string $action = 'download'): array
    {
        if (! $user) return ['allowed' => false, 'state' => 'DENIED_NO_USER', 'reason' => 'لا مستخدم'];
        // قبل كلِّ قاعدةٍ وكلِّ استثناء: لا يفتحها سماحٌ صريحٌ ولا أنه رافعُها
        if (! self::opensPrivileged($user) && self::privileged($a)) {
            return ['allowed' => false, 'state' => self::HELD, 'reason' => 'ورقةٌ سريةٌ مهنياً، ولا يحمل المستخدمُ إذنَها'];
        }
        if (FilingPapers::held($user, (string) $a->getKey())) return ['allowed' => false, 'state' => self::HELD, 'reason' => 'ورقةُ تقديمٍ عن شركةٍ أخرى، أو فيها بيانٌ خاصٌّ لا يظهر له'];
        if (hub_is_owner($user)) {
            return ['allowed' => true, 'state' => 'OWNER', 'reason' => 'المالكُ يتجاوز قواعدَ الوثائق'];
        }

        $rules = self::rulesFor((string) $a->id);
        $match = fn (array $r) => in_array($r['action'], ['*', $action], true);

        // 1) قواعدُ المستخدمِ الصريحة (الأخصّ) — المنعُ يعلو
        $userRules = array_filter($rules, fn ($r) => $r['principal_type'] === 'user'
            && (string) $r['principal_id'] === (string) $user->id && $match($r));
        if ($userRules) {
            foreach ($userRules as $r) if ($r['effect'] === 'deny') {
                return ['allowed' => false, 'state' => 'DENIED_DOC_USER', 'reason' => 'منعٌ صريحٌ لهذه الوثيقةِ على المستخدم'];
            }
            return ['allowed' => true, 'state' => 'ALLOWED_DOC_USER', 'reason' => 'سماحٌ صريحٌ لهذه الوثيقةِ على المستخدم'];
        }

        // 2) قواعدُ الدورِ الصريحة — المنعُ يعلو
        $roleId = $user->role_id ?? ($user->role->id ?? null);
        if ($roleId !== null) {
            $roleRules = array_filter($rules, fn ($r) => $r['principal_type'] === 'role'
                && (string) $r['principal_id'] === (string) $roleId && $match($r));
            if ($roleRules) {
                foreach ($roleRules as $r) if ($r['effect'] === 'deny') {
                    return ['allowed' => false, 'state' => 'DENIED_DOC_ROLE', 'reason' => 'منعٌ صريحٌ لهذه الوثيقةِ على دورِ المستخدم'];
                }
                return ['allowed' => true, 'state' => 'ALLOWED_DOC_ROLE', 'reason' => 'سماحٌ صريحٌ لهذه الوثيقةِ على دورِ المستخدم'];
            }
        }

        // 3) بوّابةُ تصنيفِ السجلِّ الأمّ (الجولة 1 · F21): «سري» كان وعداً معلَناً على
        //    الشاشة («الاطّلاع لقسم الموارد البشريّة فقط») بلا أيّ فرضٍ — فموظفُ مبيعاتٍ
        //    فتح مسيرَ الرواتب كاملاً. يُعامَل الآن كالنوعِ الحسّاسِ تماماً (نفسُ المحرّك،
        //    نفسُ الأسبقيّة): يلزم docsec على وحدةِ الوثيقة — إلا لرافعِها نفسِه (يديرُ ما
        //    رفع)، والمالكُ تجاوزَ في الصدر، والقاعدةُ الصريحةُ أعلاه تعلو كنظيرتها في
        //    بوّابةِ النوع. «داخلي»/«عام» لا يمسّهما شيء.
        if (self::parentRecordSecret($a)
            && (string) $a->uploaded_by !== (string) $user->id
            && ! hub_can($user, (string) $a->module, 'docsec')) {
            return ['allowed' => false, 'state' => 'DENIED_SECRET_RECORD',
                'reason' => 'سجلٌّ مصنَّفٌ «سري» يستلزمُ تصريحَ الوثائقِ الحسّاسةِ لوحدته (docsec)'];
        }

        // 4) بوّابةُ الحساسية (Permissions 360 · م5c): نوعٌ حسّاسٌ **بلا قاعدةٍ صريحةٍ أعلاه**
        //    يستلزمُ تصريحَ (docsec) للوحدة. القاعدةُ الصريحةُ (سماحُ المستخدم/الدور) تعلو هذه
        //    البوّابةَ لأنّها مرّت أعلاه؛ والمنعُ الصريحُ منعَ أصلاً. المالكُ تجاوزَ في الصدر.
        if (hub_doc_sensitive((string) $a->module, $a->kind)
            && ! hub_can($user, (string) $a->module, 'docsec')) {
            return ['allowed' => false, 'state' => 'DENIED_SENSITIVE',
                'reason' => 'نوعٌ حسّاسٌ يستلزمُ تصريحَ الوثائقِ الحسّاسةِ لهذه الوحدة (docsec)'];
        }

        // 5) الافتراض: السجلُّ الأمُّ مرئيٌّ (guardRecord مرّ) ⇒ سماح
        return ['allowed' => true, 'state' => 'ALLOWED_INHERITED', 'reason' => 'وراثةٌ من رؤيةِ السجلِّ الأمِّ (لا قاعدةَ وثيقةٍ صريحة)'];
    }

    /**
     * **استثناءُ صاحبِ الشأن — تعريفٌ واحدٌ يقرؤه الرادارُ والبوّابة** (N-5).
     *
     * وثيقةُ الموظّفِ على ملفِّه: إقامتُه وجوازُه وعقدُه. وكلُّ أنواعِ وثائقِ
     * الموارد البشريّةِ المؤرَّخةِ موسومةٌ `sec => true`، فبوّابةُ `docsec` تحجبها
     * عن **صاحبِها نفسِه** — وهو من يُطالَب بتجديدها. والمبدأُ الذي قام عليه
     * استثناءُ الرادار: **«إقامتُها ليست سرّاً عنها»**.
     *
     * فيُستثنى صاحبُ الشأنِ من **بوّابةِ الحساسيّةِ وحدَها**، و**المنعُ الصريحُ
     * يعلو** (قاعدةٌ على المستخدمِ أو دورِه): منشأةٌ قيّدت وثيقةً عن شخصٍ بعينِه
     * قرارُها مُحترَم، ولا يُنقض باستثناءٍ عامّ.
     *
     * **شرطُ الاستدعاء:** أن يكون المُنادي قد أثبت أنّ الوثيقةَ على سجلِّ هذا
     * المستخدمِ نفسِه (ارتباطُ `employees.user_id`) — هذه الدالّةُ لا تُثبت
     * الصفةَ بل تقرأ القاعدةَ لمن أُثبتت له. (نظيرُ `AttachmentService::serve`:
     * «ليس بديلاً عن التخويل — شرطُ استدعاءٍ أن يكون المُنادي حرَس».)
     *
     * وكان هذا المنطقُ مكتوباً في `hub_expiry_self_scan` وحدَه؛ ولمّا احتاجته
     * بوّابةُ الموظّفِ أيضاً استُخرج إلى هنا بدل أن يُنسَخ — فنسختان لقاعدةٍ
     * واحدةٍ تصيران تعريفَين، وذلك أصلُ ما يلاحقه المجلس.
     */
    public static function subjectMay(?User $user, Attachment $a, string $action = 'download'): bool
    {
        if (! $user) return false;

        $d = self::decide($user, $a, $action);
        if ($d['allowed']) return true;

        // حجبٌ **بالحساسيّةِ وحدَها** ⇒ يُستثنى صاحبُ الشأن. وما عداه يُحترَم كما هو.
        return in_array($d['state'], ['DENIED_SENSITIVE', 'DENIED_SECRET_RECORD'], true);
    }

    /**
     * أيُّ الفعلَين متاحٌ لصاحبِ الشأنِ على وثيقتِه — «معاينةٌ أو تنزيل»، كما
     * تفعل `listable()`. القصرُ على `preview` وحدَها ضيّق الباب: وثيقةٌ مُنعت
     * معاينتُها صراحةً وسُمح تنزيلُها كانت ستختفي من رادارِ صاحبِها.
     */
    public static function subjectMayAny(?User $user, Attachment $a): bool
    {
        foreach (['preview', 'download'] as $act) {
            if (self::subjectMay($user, $a, $act)) return true;
        }

        return false;
    }

    /** قرارٌ منطقيٌّ مجرَّد (للواجهةِ/البحثِ/العدّ) — لا يرمي */
    public static function allows(?User $user, Attachment $a, string $action = 'download'): bool
    {
        return self::decide($user, $a, $action)['allowed'];
    }

    /**
     * **يفرض** الطبقةَ الاستثنائيّة — يُستدعى **بعدَ** `guardRecord` في سكّةِ التنزيل/المعاينة.
     * منعٌ صريحٌ ⇒ ٤٠٣ (الوجودُ مُثبَتٌ أصلاً بمرورِ guardRecord، فلا داعيَ لإخفائه).
     * والسريةُ مهنياً ⇒ جوابُ رقمٍ لا وجودَ له، حرفاً: وجودُها هو ما يُخفى.
     */
    public static function authorize(?User $user, Attachment $a, string $action = 'download'): void
    {
        FilingPapers::forget();   // بابُ ورقةٍ بعينها يسأل كما هو الآن
        $d = self::decide($user, $a, $action);
        if ($d['state'] === self::HELD) throw (new ModelNotFoundException)->setModel(Attachment::class, [(string) $a->getKey()]);
        abort_unless($d['allowed'], 403, 'وصولُ هذه الوثيقةِ مقيَّدٌ بقاعدةٍ صريحة');
    }
}
