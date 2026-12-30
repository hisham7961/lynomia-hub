<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;

/**
 * ما تقوله حالةٌ لقارئها بالعربية: للشاشة والجوال والمساعد، فلا يُسمّى الشيءُ اسمين.
 *
 * الأصل: premier-dash bcbd06372 backend/lang/ar/enterprise_cases.php
 */
final class CaseWords
{
    public const STATES = [
        ReconciliationCase::OPEN => 'مفتوحة', ReconciliationCase::REOPENED => 'فُتحت من جديد', ReconciliationCase::EXPLAINED => 'مفسَّرة', ReconciliationCase::SETTLED => 'سُوّيت من تلقاء نفسها', ReconciliationCase::ACCEPTED => 'قبلها شخص',
    ];

    public const REASONS = [
        'timing' => 'في الطريق ولم تتجاوز المدة المعتادة', 'split' => 'وصل جزء والباقي في الطريق', 'fee' => 'تفسّرها الرسوم', 'given_back' => 'يفسّرها ما أُعيد للعميل', 'reserve' => 'يحتجزها مزوّد الدفع',
        'discrepancy' => 'الطرفان غير متطابقين', 'not_enough_evidence' => 'لا يمكن الحكم بعد', 'agreed' => 'الطرفان متطابقان', 'gone' => 'لم يبقَ ما يُقارن',
    ];

    public const PARTS = ['fee' => 'الرسوم', 'given_back' => 'المُعاد والمعترض عليه', 'reserve' => 'المحتجز', 'other' => 'خصومات وتعديلات أخرى', 'not_here' => 'دفعات غير معروفة هنا'];

    /** لماذا لا يُحكم */
    public const LIMITS = [
        'one_side_says_too_little' => 'لا يذكر أحد الطرفين كم منه يخص هذا السجل', 'two_currencies' => 'المبلغان بعملتين مختلفتين', 'usual_days_unknown' => 'لم تُعرف بعد المدة المعتادة لهذا المصدر',
        'not_read_that_far' => 'لم يُقرأ الطرف الآخر حتى يوم الاستحقاق', 'no_bank_is_connected' => 'لا يوجد حساب بنكي متصل لهذه الشركة', 'payments_not_here' => 'في التحويل دفعات لا تُعرف هنا',
        'fee_unknown' => 'لا تُعرف رسوم بعض الدفعات', 'no_payout_is_known' => 'حركة من مزوّد دفع لا يُعرف لها تحويل',
    ];

    public const STEPS = ['opened' => 'فُتحت', 'moved' => 'تغيّرت المبالغ', 'explained' => 'فُسّرت', 'settled' => 'سُوّيت من تلقاء نفسها', 'reopened' => 'فُتحت من جديد', 'accepted' => 'قُبلت'];

    /** اسمُ كلِّ طرف: ما كان يُنتظر، وما رُئي */
    public const SIDES = [
        ReconciliationCase::ORDER_BOOKS => ['في المتجر', 'في أودو'], ReconciliationCase::ORDER_PAYMENT => ['قيمة الطلب', 'ما دُفع'],
        ReconciliationCase::PAYOUT_PARTS => ['ما تقوله دفعاته بعد الخصم', 'ما حُوّل'], ReconciliationCase::PAYOUT_BANK => ['ما حُوّل', 'ما قيّده البنك'],
    ];

    /** والطرفُ الثاني حين لا يُعرف منه شيء: ليس قولاً إنه لم يقع */
    public const MISSING = [
        ReconciliationCase::ORDER_BOOKS => 'لا أمر معروف في أودو بعد', ReconciliationCase::ORDER_PAYMENT => 'لا دفعة معروفة بعد', ReconciliationCase::PAYOUT_PARTS => 'لا تحويل معروف بعد', ReconciliationCase::PAYOUT_BANK => 'لم يقيّد البنك شيئاً بعد',
    ];

    /** ما يُغلقها بلا أحد */
    public const CLOSES = [
        ReconciliationCase::ORDER_BOOKS => 'تُغلق من تلقاء نفسها حين يتساوى الطلب وأمره في أودو.', ReconciliationCase::ORDER_PAYMENT => 'تُغلق من تلقاء نفسها حين يتساوى الطلب وما دُفع عنه.',
        ReconciliationCase::PAYOUT_PARTS => 'تُغلق من تلقاء نفسها حين يتساوى التحويل ودفعاته بعد الخصم.', ReconciliationCase::PAYOUT_BANK => 'تُغلق من تلقاء نفسها حين يقيّد البنك مبلغ التحويل.',
    ];

    /** ما قد يساويه الفرق: يدلّ القارئَ ولا يفسّر */
    public const LIKE = ['shipping' => 'يساوي الفرق قيمة التوصيل', 'tax' => 'يساوي الفرق قيمة الضريبة', 'reduction' => 'يساوي الفرق قيمة التخفيض', 'other_charges' => 'يساوي الفرق الرسوم الأخرى في الطلب'];

    /** ما يُعدّ في الحالة @var array<string, string> */
    public const COUNTED = [
        'orders' => 'أوامر مؤكدة في أودو', 'quotes' => 'عروض أسعار لم تؤكَّد', 'cancelled' => 'أوامر ملغاة في أودو', 'payments' => 'دفعات', 'authorised' => 'مبالغ محجوزة لم تُقبض', 'behind' => 'دفعات ذكرها مصدر آخر',
        'payouts' => 'تحويلات في حركة واحدة', 'movements' => 'حركات مقيّدة', 'pending' => 'حركات معلّقة', 'reversed' => 'حركات عُكست', 'asked' => 'أسئلة ربط تنتظر جواباً', 'lines' => 'مكوّنات ذكرها التحويل', 'not_here' => 'دفعات غير معروفة هنا', 'usual_days' => 'المدة المعتادة بالأيام',
    ];
}
