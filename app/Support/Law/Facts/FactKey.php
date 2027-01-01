<?php

namespace App\Support\Law\Facts;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/{LegalFactKey,FactField}.php وStrategy/Profile/{Section,Facts/FactShape}.php
 *
 * **ما يُكتب عن الكيان وعن الشركة، في مكانٍ واحد:** لكلِّ مفتاحٍ عمَّن هو، وحقولُه، وأهو خاصّ، وما يُسنده. الحساسيةُ من المفتاح لا
 * من عمود، والمفتاحُ غيرُ المعلَن خاصّ.
 *
 * وما له سجلٌّ في Hub لا مفتاحَ له هنا: الرخصُ والسجلات في «سجل الامتثال»، والعلاماتُ والمواقع والخدمات والمنافسون والأهداف في
 * وحداتها. الكيانُ يقرؤها ولا ينسخها.
 *
 * @phpstan-type Field array{0: string, 1: string, 2?: bool, 3?: array<string, string>}
 * @phpstan-type Kind array{of: string, label: string, many?: string, in: string, private?: bool, by: string, must?: bool, one?: list<string>, fields: array<string, Field>}
 */
final class FactKey
{
    public const SECTIONS = [
        'ownership' => 'الملكية ورأس المال', 'people' => 'الأشخاص', 'life' => 'دورة حياته', 'presence' => 'المكان والموظفون', 'activity' => 'النشاط', 'money' => 'المال', 'absent' => 'ما ليس له',
        'model' => 'كيف نربح', 'market' => 'أين ولمن نبيع', 'position' => 'ما يميّزنا', 'limits' => 'حدودُنا وما لا نعمله',
    ];

    /** ما يُنتظر خلف الحقيقة: وثيقةٌ في النظام، أو مصدرٌ ولو قولاً، أو كلمةُ كاتبها */
    public const PAPER = 'paper';

    public const SOURCE = 'source';

    public const WORD = 'word';

    /**
     * `of`: عن الكيان أو الشركة. `must`: لا تُحفظ بلا وثيقتها (`PAPERS`): قولٌ بلا ورقةٍ لا ينقل منصباً ولا يوقف كياناً. `one`: حالٌ واحدةٌ في اليوم (الجديدةُ تُنهي ما قبلها)، والقائمةُ ما يميّز حالاً عن أختها.
     *
     * @var array<string, Kind>
     */
    public const KEYS = [
        // ── الكيان ──
        'shareholder' => ['of' => 'entity', 'label' => 'مالك', 'many' => 'الملاك', 'in' => 'ownership', 'private' => true, 'by' => self::PAPER, 'fields' => [
            'name' => ['text', 'الاسم', true], 'percentage' => ['percent', 'النسبة ٪', true], 'share_class' => ['text', 'فئة الحصص'], 'country' => ['country', 'الجنسية أو بلد التسجيل'],
            'identifier' => ['text', 'رقم الهوية أو السجل'], 'holder_entity_id' => ['entity', 'كيانٌ مسجَّلٌ عندنا']]],
        'share_capital' => ['of' => 'entity', 'label' => 'رأس المال', 'in' => 'ownership', 'private' => true, 'by' => self::PAPER, 'one' => ['share_class'], 'fields' => [
            'amount' => ['amount', 'المصدَر', true], 'currency' => ['currency', 'العملة', true], 'share_class' => ['text', 'فئة الحصص'], 'authorised' => ['amount', 'المصرَّح به'],
            'paid_up' => ['amount', 'المدفوع'], 'shares' => ['whole', 'عدد الحصص'], 'nominal' => ['amount', 'القيمة الاسمية للحصّة']]],
        'beneficial_owner' => ['of' => 'entity', 'label' => 'مستفيد نهائي', 'many' => 'المستفيدون النهائيون', 'in' => 'ownership', 'private' => true, 'by' => self::PAPER, 'fields' => [
            'name' => ['text', 'الاسم', true], 'control' => ['choice', 'كيف يسيطر', false, ['ownership' => 'بالملكية', 'voting' => 'بحقوق التصويت', 'other' => 'بطريقٍ آخر', 'manager' => 'لأنه أكبرُ المديرين']],
            'percentage' => ['percent', 'النسبة ٪'], 'nationality' => ['country', 'الجنسية'], 'identifier' => ['text', 'رقم الهوية'], 'basis' => ['text', 'كيف عُرف']]],
        'related_party' => ['of' => 'entity', 'label' => 'طرف ذو علاقة', 'many' => 'أطرافٌ ذوو علاقة', 'in' => 'ownership', 'private' => true, 'by' => self::PAPER, 'fields' => [
            'name' => ['text', 'الاسم', true], 'relationship' => ['text', 'العلاقة'], 'country' => ['country', 'البلد'], 'identifier' => ['text', 'رقم الهوية أو السجل']]],
        'director' => ['of' => 'entity', 'label' => 'مدير أو عضو مجلس', 'many' => 'المديرون', 'in' => 'people', 'private' => true, 'by' => self::PAPER, 'fields' => [
            'name' => ['text', 'الاسم', true], 'role' => ['text', 'الصفة'], 'appointed_on' => ['date', 'يوم التعيين'], 'term_ends_on' => ['date', 'نهاية الولاية'], 'nationality' => ['country', 'الجنسية'], 'identifier' => ['text', 'رقم الهوية']]],
        'adviser' => ['of' => 'entity', 'label' => 'مستشار', 'many' => 'المستشارون', 'in' => 'people', 'private' => true, 'by' => self::WORD, 'fields' => [
            'name' => ['text', 'الاسم', true], 'firm' => ['text', 'المكتب'], 'discipline' => ['text', 'التخصص'], 'email' => ['email', 'البريد'], 'engaged_on' => ['date', 'بداية العمل معه']]],
        // مقعدٌ يشغله واحد: من جاء بعده أنهى ما قبله، فيُقرأ تعاقبُهم. ومن كان معه غيرُه في الصفة نفسِها سُمّي مقعدُه
        'office' => ['of' => 'entity', 'label' => 'منصب', 'many' => 'المناصب', 'in' => 'people', 'private' => true, 'by' => self::PAPER, 'must' => true, 'one' => ['role', 'seat'], 'fields' => [
            'role' => ['choice', 'المنصب', true, ['chair' => 'رئيس مجلس الإدارة', 'general_manager' => 'المدير العام', 'signatory' => 'المفوَّض بالتوقيع', 'secretary' => 'أمين السر', 'auditor' => 'مدقّق الحسابات', 'liquidator' => 'المصفّي']],
            'name' => ['text', 'من يشغله', true], 'seat' => ['text', 'أيُّ مقعد، إن شغله أكثرُ من واحد'], 'ends_on' => ['date', 'نهاية ولايته كما في الوثيقة']]],
        // الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Governance/{LifecycleCases,LifecyclePlan,Successions}.php
        'life_stage' => ['of' => 'entity', 'label' => 'مرحلة في حياته', 'many' => 'دورة حياته', 'in' => 'life', 'by' => self::PAPER, 'must' => true, 'one' => [], 'fields' => [
            'stage' => ['choice', 'ما الذي حدث', true, ['formed' => 'تأسَّس', 'suspended' => 'أُوقف', 'resumed' => 'عاد إلى العمل', 'liquidating' => 'دخل التصفية', 'dissolved' => 'انحلّ']],
            'authority' => ['text', 'الجهة التي قيّدته'], 'number' => ['text', 'رقم القيد']]],
        'successor' => ['of' => 'entity', 'label' => 'خلافةٌ بين كيانين', 'many' => 'من خلَفه ومن خلَف', 'in' => 'life', 'private' => true, 'by' => self::PAPER, 'must' => true, 'fields' => [
            'side' => ['choice', 'الاتجاه', true, ['to' => 'انتقل عملُه إلى', 'from' => 'انتقل إليه عملُ']], 'name' => ['text', 'الكيان الآخر', true],
            'how' => ['choice', 'كيف', true, ['merger' => 'اندماج', 'transfer' => 'نقل أعمال', 'division' => 'انقسام', 'conversion' => 'تغيير الشكل القانوني']]]],
        'registered_address' => ['of' => 'entity', 'label' => 'العنوان المسجَّل', 'in' => 'presence', 'by' => self::PAPER, 'one' => [], 'fields' => [
            'address' => ['text', 'العنوان', true], 'country' => ['country', 'الدولة']]],
        'branch' => ['of' => 'entity', 'label' => 'فرع', 'many' => 'الفروع', 'in' => 'presence', 'by' => self::PAPER, 'fields' => [
            'label' => ['text', 'اسم الفرع', true], 'country' => ['country', 'الدولة', true], 'address' => ['text', 'العنوان'], 'number' => ['text', 'رقم تسجيله']]],
        'employee_count' => ['of' => 'entity', 'label' => 'عدد الموظفين', 'in' => 'presence', 'by' => self::SOURCE, 'one' => [], 'fields' => [
            'count' => ['whole', 'العدد', true], 'basis' => ['text', 'من يدخل في العدّ']]],
        'licensed_activity' => ['of' => 'entity', 'label' => 'نشاطٌ مرخَّص', 'many' => 'الأنشطة المرخَّصة', 'in' => 'activity', 'by' => self::PAPER, 'fields' => [
            'label' => ['text', 'النشاط', true], 'code' => ['text', 'رمزه عند الجهة'], 'authority' => ['text', 'الجهة التي رخّصته']]],
        'actual_activity' => ['of' => 'entity', 'label' => 'نشاطٌ يُعمل به', 'many' => 'الأنشطة الفعلية', 'in' => 'activity', 'by' => self::SOURCE, 'fields' => [
            'label' => ['text', 'النشاط', true], 'code' => ['text', 'رمز النشاط المرخَّص الذي يغطّيه'], 'evidence' => ['text', 'ما يدلّ عليه']]],
        'bank_account' => ['of' => 'entity', 'label' => 'حساب بنكي', 'many' => 'الحسابات البنكية', 'in' => 'money', 'private' => true, 'by' => self::PAPER, 'fields' => [
            'bank' => ['text', 'البنك', true], 'label' => ['text', 'اسم الحساب'], 'country' => ['country', 'بلد الحساب'], 'currency' => ['currency', 'العملة'], 'last_four' => ['four', 'آخر أربعة من رقمه'],
            'state' => ['choice', 'حاله', false, ['active' => 'يعمل', 'dormant' => 'خامل', 'frozen' => 'مجمَّد']]]],
        'fiscal_year' => ['of' => 'entity', 'label' => 'السنة المالية', 'in' => 'money', 'by' => self::SOURCE, 'one' => [], 'fields' => [
            'month' => ['month', 'شهر البداية', true], 'day' => ['day', 'يوم البداية', true], 'basis' => ['text', 'من أين عُرفت']]],
        'has_none' => ['of' => 'entity', 'label' => 'ليس له', 'in' => 'absent', 'by' => self::WORD, 'fields' => [
            'what' => ['choice', 'ما الذي ليس له', true, ['branch' => 'فرع', 'employee_count' => 'موظفون', 'licence' => 'رخصة سارية']],
            'where' => ['text', 'أين، إن كان في مكانٍ دون غيره']]],
        'has_none_private' => ['of' => 'entity', 'label' => 'ليس له (خاصّ)', 'in' => 'absent', 'private' => true, 'by' => self::WORD, 'fields' => [
            'what' => ['choice', 'ما الذي ليس له', true, ['bank_account' => 'حساب بنكي', 'related_party' => 'طرف ذو علاقة', 'beneficial_owner' => 'مستفيد نهائي غير الملاك']],
            'where' => ['text', 'أين، إن كان في مكانٍ دون غيره']]],

        // ── الشركة ──
        'business_model' => ['of' => 'company', 'label' => 'مصدر دخل', 'many' => 'مصادر الدخل', 'in' => 'model', 'by' => self::WORD, 'fields' => [
            'kind' => ['choice', 'النوع', true, ['goods' => 'بيع بضاعة', 'services' => 'خدمات', 'subscriptions' => 'اشتراكات', 'licences' => 'تراخيص', 'projects' => 'مشاريع', 'commission' => 'عمولة', 'advertising' => 'إعلانات', 'rent' => 'تأجير']],
            'text' => ['text', 'كيف يعمل عندنا']]],
        'segment' => ['of' => 'company', 'label' => 'شريحة عملاء', 'many' => 'شرائح العملاء', 'in' => 'market', 'by' => self::WORD, 'fields' => [
            'label' => ['text', 'من هم', true], 'kind' => ['choice', 'نوعهم', false, ['consumer' => 'أفراد', 'business' => 'شركات', 'public_body' => 'جهات حكومية', 'other' => 'غير ذلك']], 'need' => ['text', 'ما الذي يحتاجونه']]],
        'market' => ['of' => 'company', 'label' => 'سوق', 'many' => 'الأسواق', 'in' => 'market', 'by' => self::SOURCE, 'fields' => [
            'country' => ['country', 'الدولة', true], 'stage' => ['choice', 'الحال', true, ['present' => 'نعمل فيها', 'planned' => 'نخطّط لها']], 'text' => ['text', 'ملاحظة']]],
        'channel' => ['of' => 'company', 'label' => 'قناة بيع', 'many' => 'قنوات البيع', 'in' => 'market', 'by' => self::SOURCE, 'fields' => [
            'kind' => ['choice', 'النوع', true, ['own_site' => 'موقعنا', 'shop' => 'محلّ', 'marketplace' => 'سوق إلكتروني', 'app' => 'تطبيق', 'social' => 'منصات التواصل', 'wholesale' => 'جملة', 'distributor' => 'موزّع', 'direct' => 'بيع مباشر', 'other' => 'غير ذلك']],
            'label' => ['text', 'اسمها']]],
        'positioning' => ['of' => 'company', 'label' => 'تموضع', 'in' => 'position', 'by' => self::WORD, 'one' => ['aspect'], 'fields' => [
            'aspect' => ['choice', 'ماذا تكتب', true, ['statement' => 'من نحن في جملة', 'value' => 'ما يأخذه العميل منّا', 'difference' => 'بمَ نختلف', 'price' => 'مستوى أسعارنا']], 'text' => ['text', 'النص', true]]],
        'limit' => ['of' => 'company', 'label' => 'حدّ', 'many' => 'الحدود', 'in' => 'limits', 'private' => true, 'by' => self::WORD, 'one' => ['kind'], 'fields' => [
            'kind' => ['choice', 'النوع', true, ['budget' => 'ميزانية', 'working_capital' => 'رأس مال عامل', 'capacity' => 'طاقة عمل', 'risk' => 'مخاطرة']], 'text' => ['text', 'الحدّ', true],
            'amount' => ['amount', 'المبلغ'], 'currency' => ['currency', 'عملته']]],
        'exclusion' => ['of' => 'company', 'label' => 'ما لا نعمله', 'many' => 'ما لا نعمله', 'in' => 'limits', 'by' => self::WORD, 'fields' => [
            'kind' => ['choice', 'النوع', true, ['market' => 'سوق', 'party' => 'طرف', 'domain' => 'مجال', 'activity' => 'نشاط']], 'label' => ['text', 'ما هو', true], 'text' => ['text', 'لماذا']]],
    ];

    /** المرحلةُ ⇒ حالُ الملفّ التي توافقها (`LegalEntity::STATUSES`) */
    public const STAGES = ['formed' => ['active', 'dormant'], 'resumed' => ['active', 'dormant'], 'suspended' => ['suspended'], 'liquidating' => ['liquidating'], 'dissolved' => ['dissolved']];

    /** ما يُقرأ تعاقباً لا حالاً واحدة */
    public const COURSE = ['life_stage', 'office', 'successor'];

    /** ما يقول شخصٌ إنه ليس له، بيومٍ. وما كان عن خاصٍّ فهو خاصّ */
    public const NONE = ['has_none', 'has_none_private'];

    /** المفتاحُ الذي يُحفظ به الاسمُ والأرقامُ قبل أن تتغيّر. يكتبه `EntityDesk` وحدَه */
    public const WAS = 'identity';

    /** @return list<string> ما يُكتب عن كيان (`entity`) أو عن شركة (`company`) */
    public static function of(string $holder): array
    {
        return array_keys(array_filter(self::KEYS, fn (array $k) => $k['of'] === $holder));
    }

    public static function isPrivate(string $key): bool
    {
        return $key !== self::WAS && (! isset(self::KEYS[$key]) || (self::KEYS[$key]['private'] ?? false));
    }

    /** @return list<string> ما يُقرأ بلا إذن الخاصّ */
    public static function open(): array
    {
        return array_values(array_filter(array_keys(self::KEYS), fn (string $k) => ! self::isPrivate($k)));
    }

    public static function label(string $key): string
    {
        return self::KEYS[$key]['label'] ?? $key;
    }

    /** عنوانُ البند. والرخصُ بندٌ يُقرأ من سجل الامتثال */
    public static function many(string $key): string
    {
        return $key === 'licence' ? 'الرخص التجارية' : self::KEYS[$key]['many'] ?? self::label($key);
    }

    /** أحالٌ واحدةٌ هما؟ (رأسُ مالِ الفئة نفسِها، والعنوانُ المسجَّل) @param array<string, string> $a @param array<string, string> $b */
    public static function sameState(string $key, array $a, array $b): bool
    {
        $by = self::KEYS[$key]['one'] ?? null;
        if ($by === null) return false;
        foreach ($by as $f) if (mb_strtolower(trim($a[$f] ?? '')) !== mb_strtolower(trim($b[$f] ?? ''))) return false;

        return true;
    }

    public static function isOneState(string $key): bool
    {
        return isset(self::KEYS[$key]['one']);
    }

    /** المفتاحُ الذي يُقال فيه إن هذا ليس له، أو null لما لا يُقال فيه */
    public static function noneOf(string $key): ?string
    {
        foreach (self::NONE as $n) if (isset(self::KEYS[$n]['fields']['what'][3][$key])) return $n;

        return null;
    }
}
