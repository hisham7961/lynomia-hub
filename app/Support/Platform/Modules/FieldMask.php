<?php

namespace App\Support\Platform\Modules;

use App\Models\User;
use App\Support\Ops\AlertEngine;
use Illuminate\Database\Eloquent\Model;

/**
 * الحجبُ عند القراءة — الأداةُ الواحدة لكلِّ شاشةٍ تقرأ جدولَ وحدةٍ وتطبع منه مباشرةً.
 *
 * محرّكُ الوحدات يحترم حجبَ الحقول من نفسه (`hub_visible_fields`)، أمّا الشاشاتُ المتخصّصة
 * فكانت تقرأ الصفَّ وتطبع القيمة لمن حُجبت عنه. فكلُّ شاشةٍ منها تسأل واحداً من ثلاثة:
 *
 *   `hidden('fin', ['total', 'paid'])` — أيُحجَب واحدٌ منها؟ فالمشتقُّ من حقلين (متبقٍّ، نسبة،
 *       مجموع) محجوبٌ إن حُجب أحدُهما.
 *   `rows('fin', $rows)` — الصفوفُ نفسُها بلا قيم المحجوب، بقرارٍ واحدٍ للمجموعة لا لكلِّ صفّ.
 *   `text('fin', 'total', $shown)` — ما يُكتب موضعَ القيمة: هي، أو «محجوب عن دورك».
 *
 * **والقراءةُ فقط (`ro`) ليست حجباً**: صاحبُها يرى القيمةَ ولا يعدّلها.
 * وبلا مستخدمٍ (طرفيّةٌ ومهمّةٌ مجدولة) لا حجب — كما في `hub_field_mode`.
 */
final class FieldMask
{
    public const TEXT = 'محجوب عن دورك';

    /** أيُحجَب عن القارئ واحدٌ من هذه الحقول؟ @param string|list<string> $keys */
    public static function hidden(string $module, string|array $keys, $user = null): bool
    {
        foreach ((array) $keys as $key) {
            if (hub_field_mode($user, $module, $key) === 'hide') return true;
        }

        return false;
    }

    /** أيقول هذا محجوباً؟ مفاتيحُ من وحدته، أو وحداتٌ أخرى ⇒ مفاتيحُها @param array<int|string, string|list<string>> $from */
    public static function says(string $module, array $from, $user = null): bool
    {
        foreach (array_is_list($from) ? [$module => $from] : $from as $m => $keys) {
            if (self::hidden((string) $m, $keys, $user)) return true;
        }

        return false;
    }

    /** ما يُكتب موضعَ القيمة: القيمةُ نفسُها، أو «محجوب عن دورك» @param string|list<string> $keys */
    public static function text(string $module, string|array $keys, mixed $shown, $user = null): mixed
    {
        return self::hidden($module, $keys, $user) ? self::TEXT : $shown;
    }

    /** اسمُ السجلّ كما يُعرض: حقلُ عنوانه، أو «محجوب عن دورك» إن حُجب العنوانُ نفسُه */
    public static function title(string $module, ?object $row, $user = null): string
    {
        $col = hub_display_col($module);

        return in_array($col, self::columns($module, $user), true) ? self::TEXT : (string) ($row->{$col} ?? '');
    }

    /** اسمُ سجلٍّ محفوظٌ خارجَ جدوله (قيدُ تدقيقٍ، تنبيهٌ، مدخلُ سجلّ): يُحجب بحجبِ حقلِ العنوان نفسِه */
    public static function named(?string $module, ?string $text, $user = null): string
    {
        $def = $module ? hub_mod($module) : null;

        return $def ? (string) self::text($module, (string) ($def['display'] ?? 'name'), (string) $text, $user) : (string) $text;
    }

    /** أفعالٌ يكتب قيدُها أكثرَ من عنوان السجلّ (مبلغَ الدفعة، نوعَ الإجازة): الفعلُ ⇒ الحقولُ التي يقولها */
    private const ENTRY_SAYS = [
        'دفعة' => ['fin' => ['paid', 'total', 'currency']],
        'عكس دفعة' => ['fin' => ['paid', 'total', 'currency']],
        'سكّ فاتورة معلم' => ['quotes' => ['total'], 'fin' => ['total']],
        'تعديل مسيّر' => ['payroll' => ['total']],
        'قرار إجازة' => ['leaves' => ['type']],
        'تسجيل حضور' => ['attend' => ['empId']],
        'تسجيل انصراف' => ['attend' => ['empId']],
        'سكُّ رمزِ تسجيلِ جهازٍ طرفيّ' => ['assets' => ['code']],
        'إعادة تفعيل حساب تبعاً للملف الوظيفي' => ['hr' => ['status']],
        'إيقاف حساب تبعاً للملف الوظيفي' => ['hr' => ['status']],
        'إنشاء حساب لموظف جديد' => ['users' => ['roleId']],
        'ربط ملف وظيفي بحساب' => ['hr' => ['userId']],
        'تطبيق أمر تغيير' => ['changeorders' => ['projectId']],
        'إنشاء ملحق عقد' => ['contracts' => ['doc_no']],
        'بدء تجديد عقد' => ['contracts' => ['doc_no']],
        'إضافة بند عرض' => ['quotes' => ['items']],
        'زيادة كمية بند عرض' => ['quotes' => ['items']],
        'تحويل عرض إلى مشروع' => ['quotes' => ['projectId']],
        'قبول عرض سعر' => ['quotes' => ['status']],
        'تسجيل بالمسح' => ['assets' => ['productId']],
        'قضية قرار' => ['decisions' => ['status']],
        'نسخة مكتوبة' => ['policies' => ['status', 'ver']],
        'رفض موافقة عبر التوقيع الإلكتروني' => ['approvals' => ['status']],
        'استثناء المالك: خطوةُ غيره في سلسلة الموافقة' => ['approvals' => ['status', 'chain']],
        'إسناد مهمة إلى موظف رقمي' => ['tasks' => ['assigneeId']],
        'سحب مهمة من موظف رقمي' => ['tasks' => ['assigneeId']],
        'إعادة تشغيل عمل موظف رقمي' => ['tasks' => ['assigneeId']],
    ];

    /** اسمُ قيد التدقيق كما يُعرض: يُحجب بحجب عنوان السجلّ، وبحجب ما كتبه الفعلُ فيه */
    public static function entry(?string $module, ?string $action, ?string $name, $user = null): string
    {
        if (self::says((string) $module, self::ENTRY_SAYS[(string) $action] ?? [], $user)) return self::TEXT;
        // وإجراءُ الجوال يكتب الحالةَ التي انتقل إليها السجلّ
        if ($module && str_starts_with((string) $name, 'status → ')) {
            return in_array(hub_mod($module)['status'] ?? null, self::columns($module, $user), true) ? self::TEXT : (string) $name;
        }

        return self::named($module, $name, $user);
    }

    /** بحثٌ في أسماء القيود يلزمه هذا: لا يقع على اسمٍ حجبه `entry`، فوجودُ النتيجة يقول النصَّ */
    public static function whereNamed($q, $user = null)
    {
        $open = fn ($w, callable $shut) => $w->orWhereNull('audits.module')
            ->orWhereNotIn('audits.module', array_values(array_filter(array_keys(hub_modules()), $shut)));

        return $q->whereNotIn('audits.action', array_keys(array_filter(self::ENTRY_SAYS, fn ($from) => self::says('', $from, $user))))
            ->where(fn ($w) => $open($w, fn ($m) => self::hidden($m, (string) (hub_mod($m)['display'] ?? 'name'), $user)))
            ->where(fn ($w) => $open($w->where('audits.name', 'not like', 'status → %'),
                fn ($m) => in_array(hub_mod($m)['status'] ?? null, self::columns($m, $user), true)));
    }

    /** أيُحجَب واحدٌ منها عن صاحب هذا الحساب؟ يُسأل عند كتابة إشعارٍ له: النصُّ يُخزَّن ويُدفع إلى جواله @param string|list<string> $keys */
    public static function hiddenFrom(?string $userId, string $module, string|array $keys): bool
    {
        $u = $userId ? User::with('role')->find($userId) : null;

        return $u !== null && self::hidden($module, $keys, $u);
    }

    /** مبلغٌ كما يكتبه `Currency::text`: بمنازله وعملته، وعملةٌ بلا منازل تُعرف برمزها */
    private const MONEY = '/\d[\d,]*(?:\.\d{2,}(?: [^\s():]+)?| (?:JPY|KRW|VND|CLP|ISK)\b)/u';

    /**
     * إشعارٌ يكتب نصُّه قيمةَ حقل: نوعُه في وحدته ⇒ [الحقولُ التي يقولها، موضعُ القيمة في نصّه].
     * وما لا موضعَ له فالإشعارُ كلُّه قولٌ عن المحجوب («بلغت الميزانيةُ حدَّها»).
     */
    private const NOTE_SAYS = [
        'quotes' => ['quote.won' => [['quotes' => ['total', 'currency']], self::MONEY], 'approval' => [['quotes' => ['total', 'currency']], self::MONEY]],
        'fin' => ['recur' => [['fin' => ['total', 'amount', 'currency'], 'recur' => ['amount', 'currency']], self::MONEY]],
        'recur' => ['recur-manual' => [['recur' => 'next'], '/\d{4}-\d{2}-\d{2}/']],
        'budgets' => ['budget' => [['budgets' => ['amount', 'alertPct', 'currency'], 'fin' => ['total', 'currency']], null]],
        'contracts' => ['contract-exp' => [['contracts' => ['end', 'status']], null]],
    ];

    /** نصُّ إشعارٍ مخزونٍ كما يُعرض: كُتب يومَ كان صاحبُه يرى الحقل، وقد يُحجب عنه بعدها */
    public static function note(?string $module, ?string $kind, string $text, $user = null): string
    {
        $kind = (string) $kind;
        if (! $module || $kind === '') return $text;
        $veil = '🔒 إشعارٌ فيه ما حُجب عن دورك';
        if (str_starts_with($kind, 'rule:')) {
            return array_intersect(AlertEngine::ruleColumns(substr($kind, 5)), self::columns($module, $user)) ? $veil : $text;
        }
        [$says, $at] = self::NOTE_SAYS[$module][strtok($kind, ':')] ?? [[], null];
        foreach ($says as $m => $keys) {
            if (self::hidden($m, $keys, $user)) return $at ? (string) preg_replace($at, self::TEXT, $text) : $veil;
        }

        return $text;
    }

    /** أمحجوبٌ عن القارئ الحقلُ الذي عمودُه هذا؟ (حالةُ الوحدة وربطُها يُعرفان بالعمود لا بالمفتاح) */
    public static function column(string $module, ?string $col, $user = null): bool
    {
        foreach ($col ? hub_mod($module)['fields'] ?? [] : [] as $f) {
            if (($f['col'] ?? $f['key']) === $col) return self::hidden($module, (string) $f['key'], $user);
        }

        return false;
    }

    /** أعمدةُ الوحدة المحجوبةُ عن القارئ @return list<string> */
    public static function columns(string $module, $user = null): array
    {
        $out = [];
        foreach (hub_mod($module)['fields'] ?? [] as $f) {
            if (self::hidden($module, (string) $f['key'], $user)) $out[] = (string) ($f['col'] ?? $f['key']);
        }

        return $out;
    }

    /**
     * الصفوفُ بلا قيم المحجوب: نماذجُ Eloquent، أو صفوفُ `DB::table`، أو صفٌّ واحد.
     *
     * وتُفرَّغ الكائناتُ في مكانها. فاستدعِها على ما يُعرَض، بعد أن يفرغ منه كلُّ حسابٍ داخليّ.
     *
     * @template T
     * @param  T  $rows
     * @return T
     */
    public static function rows(string $module, mixed $rows, $user = null): mixed
    {
        $cols = self::columns($module, $user);
        if ($cols && $rows) {
            foreach ($rows instanceof Model || $rows instanceof \stdClass ? [$rows] : $rows as $row) self::blank($row, $cols);
        }

        return $rows;
    }

    /**
     * والنموذجُ يُنزَع منه العمودُ **من القيم ومن أصلها معاً**، لا يُكتب فيه فراغ: فلو حُفظ بعدها
     * لم يُعَدَّ الحقلُ معدَّلاً فلا يُمحى في القاعدة، ولم يدخل لقطةَ الإصدار فراغاً تُعيده الاستعادة.
     *
     * @param  list<string>  $cols
     */
    private static function blank(object $row, array $cols): void
    {
        if ($row instanceof Model) {
            $drop = array_flip($cols);
            $now = array_diff_key($row->getAttributes(), $drop);
            $row->setRawAttributes(array_diff_key($row->getRawOriginal(), $drop), true);
            $row->setRawAttributes($now);

            return;
        }
        foreach ($cols as $c) if (property_exists($row, $c)) $row->{$c} = null;
    }
}
