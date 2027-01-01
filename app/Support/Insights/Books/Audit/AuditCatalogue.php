<?php

namespace App\Support\Insights\Books\Audit;

use App\Support\Platform\CompanyFeatures;

/**
 * **فحوصُ الدفاتر** — كلُّ فحصٍ سؤالٌ بقاعدةٍ معلنةٍ وجوابٍ يُعاد، وما يُعمل به يُعمل في أودو.
 *
 * `sure` = رقمان مسجَّلان كان يجب أن يتّفقا ولم يتّفقا؛ وغيرُه يستحقّ نظرةً وقد يكون صحيحاً. و`needs` ما يجب أن يكتمل
 * استيرادُه قبل الحكم. و`now` يُسأل عن حاله الآن لا سنةً سنة. و`cash` لا يُقرأ لمن حُجب عنه رصيدُ البنوك.
 *
 * وما تحتاجه بقيّةُ فحوص الأصل ليس في المستورد (كشفُ البنك، والأصولُ الثابتة، وما سُلّم وما فُوتر من كلِّ أمر (فلا يُقال «سُلّم ولم يُفوتر»)، والمرفقات).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/{LedgerCheck,Checks/*}.php
 */
final class AuditCatalogue
{
    /** فحوصُ ما يضيع من المال في البيع (E-038): بميزتها فوق ميزة التدقيق */
    public const LEAKS = 'books.leaks';

    public const HIGH = 'high';
    public const MEDIUM = 'medium';
    public const LOW = 'low';

    public const SEVERITY = [self::HIGH => 'عاجل', self::MEDIUM => 'مهمّ', self::LOW => 'للعلم'];

    /** ما يُرصد كلَّ صباحٍ وله تنبيهُه (`BooksWatch`): الفحصُ ⇒ قاعدتُه هناك */
    public const WATCHED = ['entries_balance' => 'unbalanced', 'overdue' => 'overdue', 'suspense' => 'suspense', 'cash_negative' => 'cash_negative'];

    /** بترتيب عرضها: ما يُفسد رقماً أوّلاً */
    public const ALL = [
        'entries_balance' => ['title' => 'توازن القيود', 'severity' => self::HIGH, 'sure' => true, 'needs' => ['books'],
            'rule' => 'مجموعُ مدينِ كلِّ قيدٍ مرحَّلٍ يُقابَل بمجموع دائنه.',
            'do' => 'افتح القيدَ في أودو. إن كان متوازناً هناك فقد وصل بعضُه فقط: أعِد الاستيراد. وإن لم يكن فاعرضه على محاسبك قبل إقفال الشهر.',
            'conditions' => ['debits_differ' => 'مدينُ القيد لا يساوي دائنَه']],
        'document_totals' => ['title' => 'مجموع الفاتورة', 'severity' => self::HIGH, 'sure' => true, 'needs' => ['invoices'],
            'rule' => 'كلُّ فاتورة بيعٍ ومرتجعٍ يُجمع مرّتين بعملته: ما قبل الضريبة مع الضريبة في مقابل الإجماليّ، ثم بنودُه في مقابل ما قبل الضريبة. ويُسمح في الثانية بأصغر وحدةٍ لكلِّ بند.',
            'do' => 'قارن البنودَ بالإجماليّ في أودو. إن اتّفقا هناك فقد وصل بعضُ البنود فقط. وإن كان في الفاتورة سطرُ تقريبٍ نقديٍّ فالفرقُ منه.',
            'conditions' => ['parts_differ' => 'الإجماليُّ لا يساوي ما قبل الضريبة مع الضريبة', 'lines_differ' => 'مجموعُ البنود لا يساوي ما قبل الضريبة']],
        'payment_status' => ['title' => 'حالة السداد والمتبقّي', 'severity' => self::MEDIUM, 'sure' => true, 'needs' => ['invoices'],
            'rule' => 'الفاتورةُ الموسومةُ مدفوعةً لا يبقى عليها مبلغ، وغيرُ المدفوعة يبقى عليها مبلغ.',
            'do' => 'اقرأ حالةَ الفاتورة والمتبقّيَ عليها في أودو. إن اختلفا هناك فألغِ مطابقةَ دفعتها وأعِدها.',
            'conditions' => ['paid_with_balance' => 'موسومةٌ مدفوعةً وعليها متبقٍّ', 'open_without_balance' => 'لا متبقّيَ عليها وليست موسومةً مدفوعة']],
        'over_settled' => ['title' => 'تسويات فوق المبلغ', 'severity' => self::MEDIUM, 'sure' => true, 'needs' => ['aging'], 'now' => true,
            'rule' => 'ما سُوّي من سطرِ ذمّةٍ لا يزيد على مبلغه.',
            'do' => 'افتح السطرَ في أودو واقرأ تسوياتِه. إن كانت سليمةً هناك فأعِد استيرادَ التسويات.',
            'conditions' => ['settled_beyond' => 'سُوّي من السطر أكثرُ من مبلغه']],
        'revenue_agreement' => ['title' => 'إيراد الدفاتر والمفوتر', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['books', 'invoices'],
            'rule' => 'في كلِّ شهر: ما رُحّل إلى حسابات إيراد النشاط في مقابل المفوتر قبل الضريبة في «مبيعات الشركة».',
            'do' => 'اقرأ قيودَ حسابات الإيراد في ذلك الشهر. التأجيلُ والاستحقاقُ يفسّران نفسَيهما، وقيدُ إيرادٍ بلا فاتورةٍ يحتاج مستنداً.',
            'conditions' => ['month_differs' => 'إيرادُ الدفاتر لا يساوي المفوتر في هذا الشهر']],
        'exchange_rates' => ['title' => 'عملة أجنبيّة بلا سعر', 'severity' => self::MEDIUM, 'sure' => true, 'needs' => ['books', 'invoices'],
            'rule' => 'كلُّ مستندٍ أو سطرٍ بعملةٍ غيرِ عملة الدفاتر له قيمةٌ بعملة الدفاتر.',
            'do' => 'أدخِل سعرَ ذلك اليوم في أودو وأعِد حسابَ المستند. وحتى ذلك لا يدخل في أيِّ رقمٍ محوَّل.',
            'conditions' => ['document_without_rate' => 'فاتورةٌ بعملةٍ أجنبيّةٍ بلا سعر', 'line_without_value' => 'سطرٌ بعملةٍ أجنبيّةٍ قيمتُه بعملة الدفاتر صفر']],
        'overdue' => ['title' => 'ذمم متأخّرة', 'severity' => self::MEDIUM, 'sure' => true, 'needs' => ['aging'], 'now' => true,
            'rule' => 'ما تأخّر على العملاء أكثرَ من ٦٠ يوماً لا يبلغ العتبةَ من المستحقّ لنا.',
            'do' => 'افتح أعمارَ الذمم لترى على من ومنذ متى.',
            'conditions' => ['above_threshold' => 'بلغ المتأخّرُ فوق ٦٠ يوماً العتبة']],
        'suspense' => ['title' => 'حسابات معلَّقة', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['aging'], 'now' => true,
            'rule' => 'بندٌ رحّله دفترُ بنكٍ أو صندوقٍ إلى حسابٍ وسيطٍ يُطابَق خلال ٣٠ يوماً.',
            'do' => 'طابِق البنودَ في أودو مع كشف البنك، أو ألغِ الدفعةَ إن لم تتمّ.',
            'conditions' => ['left_open' => 'في الحساب بنودٌ مضى عليها أكثرُ من ٣٠ يوماً بلا مطابقة']],
        'cash_negative' => ['title' => 'نقد دفتريّ سالب', 'severity' => self::MEDIUM, 'sure' => true, 'needs' => ['books'], 'now' => true, 'cash' => true,
            'rule' => 'رصيدُ حساب النقد في الدفتر لا ينزل عن الصفر.',
            'do' => 'إمّا سحبٌ على المكشوف، وإمّا قبضٌ لم يُقيَّد بعد. راجع آخرَ سطور الحساب.',
            'conditions' => ['below_zero' => 'رصيدُ الحساب الدفتريُّ سالب']],
        'unmatched_payments' => ['title' => 'دفعات بلا مستند', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['payments', 'aging'],
            'rule' => 'كلُّ دفعةٍ مضى عليها أسبوعٌ تُطابَق بفاتورةٍ، وتسمّي طرفَها. والمطابَقةُ جزئيّاً والتحويلُ بين حسابات الشركة لا يُذكران.',
            'do' => 'طابِق الدفعةَ في أودو بما تسدّده. وإن لم يكن له مستندٌ فأرفق سببَ المبلغ.',
            'conditions' => ['no_party' => 'لا تسمّي الدفعةُ طرفاً', 'unmatched' => 'لم تُطابَق الدفعةُ بشيء']],
        'duplicates' => ['title' => 'سجلات قد تكون مكرَّرة', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['books', 'invoices', 'payments'],
            'rule' => 'مستندان من نوعٍ واحد، أو دفعتان في اتجاهٍ واحد، للطرف نفسِه وبالمبلغ نفسِه، بينهما ثلاثةُ أيّامٍ أو أقلّ. ويُذكر الأحدثُ بجانب أقرب ما يشبهه. وما عُكس بمرتجعٍ لا يُذكر.',
            'do' => 'قارن السجلّين بأوراقهما. إن كانا حدثين فلا شيءَ يلزم. وإن كانا واحداً فاعكس الأحدثَ في أودو ولا تحذفه.',
            'conditions' => ['same_document' => 'فاتورةٌ أخرى للعميل نفسِه بالمبلغ نفسِه', 'same_bill' => 'فاتورةُ مورّدٍ أخرى للمورّد نفسِه بالمبلغ نفسِه', 'same_payment' => 'دفعةٌ أخرى للطرف نفسِه بالمبلغ نفسِه']],
        'credit_notes' => ['title' => 'مرتجعات وأصولها', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['invoices'],
            'rule' => 'كلُّ مرتجعِ بيعٍ يسمّي الفاتورةَ التي يعكسها، ويخصّ عميلَها، ولا يزيد ما رُدّ عليها عن إجماليّها.',
            'do' => 'ابحث في أودو عن الفاتورة التي قُصد عكسُها. وإن رُدّ أكثرُ ممّا فُوتر فلعلّ مرتجعاً أُدخل مرّتين.',
            'conditions' => ['no_original' => 'لا يسمّي المرتجعُ فاتورةً يعكسها', 'original_removed' => 'الفاتورةُ التي يعكسها حُذفت من أودو', 'other_party' => 'المرتجعُ والفاتورةُ التي يعكسها لعميلين مختلفين', 'beyond_original' => 'رُدّ على الفاتورة أكثرُ من إجماليّها']],
        'numbering' => ['title' => 'تسلسل الأرقام', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['books'],
            'rule' => 'أرقامُ القيود والفواتير في كلِّ دفتر يوميةٍ ولكلِّ بادئةٍ متتابعة، وتُحسب المسوّداتُ والملغاة. والتسلسلُ الكثيرُ الفجوات يُذكر مرّةً كاملاً.',
            'do' => 'ابحث في أودو عن الأرقام الناقصة بين الملغاة، واسأل من يملك الحذف. وقد يكون الرقمُ عند فرعٍ لا تُستورد دفاترُه. والرقمُ المكرّرُ يُعاد ترقيمُ أحد سجلّيه.',
            'conditions' => ['numbers_missing' => 'أرقامٌ لا يحملها سجلٌّ قبل هذا القيد', 'often_broken' => 'تنقص أرقامٌ على امتداد التسلسل كلِّه', 'used_twice' => 'يحمل الرقمَ قيدان مرحَّلان في دفترٍ واحد']],
        'cutoff' => ['title' => 'فاتورة في شهر وقيدها في آخر', 'severity' => self::LOW, 'sure' => true, 'needs' => ['books', 'invoices'],
            'rule' => 'تاريخُ الفاتورة وتاريخُ قيدها في شهرٍ واحد.',
            'do' => 'إن كان التأجيلُ مقصوداً فلا شيءَ يلزم. وهو سببُ اختلافٍ بين مبيعات الشهر وإيراد دفاتره.',
            'conditions' => ['two_months' => 'تاريخُ الفاتورة في شهرٍ وقيدُها في شهرٍ آخر']],
        'posting_dates' => ['title' => 'قيود بتاريخ لم يحن', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['books'], 'now' => true,
            'rule' => 'لا قيدَ مرحَّلاً بتاريخٍ بعد اليوم.',
            'do' => 'راجع التاريخَ في أودو: قد تكون السنةُ كُتبت خطأً. وإن رُحّل مقدَّماً عن قصدٍ فلا شيءَ يلزم.',
            'conditions' => ['after_today' => 'القيدُ مرحَّلٌ بتاريخٍ لم يحن']],
        'unusual_entries' => ['title' => 'قيود غير معتادة', 'severity' => self::LOW, 'sure' => false, 'needs' => ['books'],
            'rule' => 'قيدٌ يدويٌّ في دفترٍ تملؤه الفواتير، وقيدٌ متنوّعٌ بعددٍ صحيحٍ من الآلاف من أكبر عُشرٍ في سنته ولا مثيلَ لمبلغه.',
            'do' => 'اسأل من رحّل القيدَ عمّا يسجّله، واحفظ الجوابَ ومستندَه معه في أودو.',
            'conditions' => ['typed_by_hand' => 'قيدٌ يدويٌّ في دفترٍ تملؤه الفواتير', 'large_and_round' => 'مبلغُه عددٌ صحيحٌ من الآلاف ومن أكبر قيود سنته']],
        'left_in_draft' => ['title' => 'مسوّدات قديمة', 'severity' => self::LOW, 'sure' => true, 'needs' => ['books'], 'now' => true,
            'rule' => 'لا مسوّدةَ مضى على تاريخها أكثرُ من أسبوع. والمسوّدةُ خارجَ كلِّ رقمٍ في الدفاتر.',
            'do' => 'رحّلها في أودو إن كانت جاهزة، أو ألغِها إن تُركت.',
            'conditions' => ['still_draft' => 'ما زال مسوّدةً فلا يدخل في أيِّ رقم']],
        'sold_below_cost' => ['title' => 'بيع بأقلّ من التكلفة', 'severity' => self::MEDIUM, 'sure' => false, 'needs' => ['orders'], 'cost' => true, 'feature' => self::LEAKS,
            'rule' => 'كلُّ أمرِ بيعٍ مؤكّدٍ كُتبت تكلفةُ بنوده كلِّها يُقابَل مبيعُه قبل الضريبة بتكلفته يومَ البيع. وما نقصته تكلفةُ بندٍ لا يُحكم فيه هنا، وما رُدّ من بضاعةٍ ليس بيعاً فلا يدخل.',
            'do' => 'راجع السعرَ والخصمَ وتكلفةَ الصنف في أودو. إن كان عرضاً مقصوداً فاقبله بسببه.',
            'conditions' => ['below_cost' => 'مبيعُ الأمر أقلُّ من تكلفة ما فيه']],
        'cost_missing' => ['title' => 'أوامر بيع بلا تكلفة', 'severity' => self::LOW, 'sure' => false, 'needs' => ['orders'], 'cost' => true, 'feature' => self::LEAKS,
            'rule' => 'كلُّ بندِ بضاعةٍ في أمر بيعٍ مؤكّدٍ له تكلفةٌ مكتوبة. والصفرُ عند أودو «لم تُكتب». هذا نقصٌ في البيانات لا خسارة: لا يُعرف أربح الأمرُ أم خسر. وأمرٌ لا ينقصه إلا تكلفةُ خدمةٍ أو صنفٍ لا يُخزَّن لا يُذكر.',
            'do' => 'اكتب تكلفةَ الصنف في أودو ليُحسب ما بعده. وتكلفةُ البند القديم تُصحَّح على البند نفسِه.',
            'conditions' => ['cost_unwritten' => 'في الأمر بندٌ لم تُكتب تكلفتُه']],
    ];

    /** ما الذي يقوله مبلغُ الملاحظة؟ وما ليس هنا مبلغُ سجلِّها */
    private const AMOUNT = ['debits_differ' => 'الفرق', 'parts_differ' => 'الفرق', 'lines_differ' => 'الفرق', 'month_differs' => 'الفرق', 'paid_with_balance' => 'المتبقّي عليها', 'settled_beyond' => 'الزائدُ على المبلغ', 'beyond_original' => 'الزائدُ على الأصل',
        'above_threshold' => 'المتأخّرُ فوق ٦٠ يوماً', 'left_open' => 'ما بقي مفتوحاً', 'below_zero' => 'الرصيدُ الدفتريّ', 'two_months' => 'قبل الضريبة', 'open_without_balance' => 'إجماليُّ الفاتورة', 'document_without_rate' => 'إجماليُّ الفاتورة',
        'below_cost' => 'التكلفةُ فوق المبيع', 'cost_unwritten' => 'مبيعُ ما لا تُعرف تكلفتُه'];

    public static function amount(string $condition): string
    {
        return self::AMOUNT[$condition] ?? 'مبلغُ السجلّ';
    }

    /** @return array{title: string, severity: string, sure: bool, needs: list<string>, rule: string, do: string, conditions: array<string, string>, now?: bool, cash?: bool, cost?: bool, feature?: string} */
    public static function of(string $key): array
    {
        return self::ALL[$key] ?? throw new \InvalidArgumentException("فحصٌ غيرُ معروف: {$key}");
    }

    public static function known(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** ما لا يُقرأ إلا مع رصيد البنوك @return list<string> */
    public static function withCash(): array
    {
        return array_keys(array_filter(self::ALL, fn (array $c) => $c['cash'] ?? false));
    }

    /** ما لا يُقرأ إلا مع التكلفة، ومن وجوده وحدَه يُعرف شيءٌ عنها @return list<string> */
    public static function withCost(): array
    {
        return array_keys(array_filter(self::ALL, fn (array $c) => $c['cost'] ?? false));
    }

    /** فحوصُ هذه الشركة: ما له ميزةٌ فوق التدقيق لا يُسأل ولا يُعرض حتى تُفعَّل لها @return array<string, array<string, mixed>> */
    public static function on(string $companyId): array
    {
        $leaks = CompanyFeatures::on(self::LEAKS, $companyId);

        return array_filter(self::ALL, fn (array $c) => $leaks || ! isset($c['feature']));
    }
}
