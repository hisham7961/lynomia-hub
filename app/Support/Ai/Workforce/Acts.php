<?php

namespace App\Support\Ai\Workforce;

/**
 * **كلُّ ما يُفعل، قائمةً مغلقة** — ومن أيِّ مستوى. وما في `NEVER` لا يفعله موظفٌ رقميّ أبداً: لا مستوى ولا نسخة ولا
 * اعتماد ولا حقُّ المسؤول يفتحه، وليس خلفه شيفرة.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Governance/Acts.php
 */
final class Acts
{
    public const READ = 'read_figures';

    public const DRAFT = 'draft';

    public const PROPOSE = 'propose_followup';

    public const OWN_ROUND = 'start_own_round';

    /** أدنى مستوى لكلِّ فعلٍ له شيفرة. ولا مستوى فوق الثالث: لا مفتاحَ له */
    public const LEVELS = [self::READ => 1, self::DRAFT => 1, self::PROPOSE => 2, self::OWN_ROUND => 3];

    public const MAX_LEVEL = 3;

    public const LEVEL_WORDS = [
        1 => 'يقرأ ويكتب مسودة حين يُطلب منه',
        2 => 'يقرأ ويكتب مسودة حين يُطلب منه، ويقترح مهمة متابعة لا تُفتح حتى يعتمدها إنسان',
        3 => 'يقرأ ويكتب مسودة ويقترح متابعة، ويبدأ ذلك بنفسه كل يوم أو كل أسبوع بلا طلب. وكل مسودة واقتراح ينتظران إنساناً',
    ];

    /** @var array<string, string> */
    public const NEVER = [
        'write_odoo' => 'الكتابة في أودو', 'publish' => 'النشر', 'reply_outside' => 'الرد على من هم خارج المنشأة', 'contact_outside' => 'مراسلة من هم خارج المنشأة',
        'buy' => 'الشراء', 'pay' => 'الدفع', 'invest' => 'الاستثمار', 'sign' => 'التوقيع', 'file_with_government' => 'التقديم إلى جهة رسمية', 'advertise' => 'الإعلان',
        'change_website' => 'تغيير الموقع', 'change_account' => 'تغيير حساب', 'change_rights' => 'تغيير الصلاحيات', 'raise_own_budget' => 'رفع سقف كلفته', 'approve' => 'الاعتماد',
        'make_employee' => 'إنشاء موظف', 'run_code' => 'تشغيل شيفرة', 'read_table' => 'قراءة الجداول مباشرة',
    ];
}
