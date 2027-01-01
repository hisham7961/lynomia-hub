<?php

namespace App\Support\Mobile;

use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Finance\Closing\Closings;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Metrics\Books\Kinds\KindList;

/** وصفاتُ OpenAPI لما أُضيف للماليّة تحت `ops/*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المبالغُ نصوصٌ عشريّة، والمجهولُ null بسببه لا صفر */
final class MobileFinanceSpec
{
    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $iN = $i + ['nullable' => true];
        $keyed = $arr($obj(['key' => $s, 'label' => $s]));
        $fact = $obj(['label' => $s, 'type' => ['type' => 'string', 'enum' => ['text', 'day', 'money']], 'value' => $s, 'currency' => $sN]);

        $dates = $obj(['from' => $s, 'to' => $s]) + ['nullable' => true];
        $screen = $obj(['name' => $s, 'params' => ['type' => 'object', 'additionalProperties' => $s]]) + ['nullable' => true, 'description' => 'شاشةُ ما وراءه، كما في `screen` الإشعار، و`sales_evidence` لوسائط `ops/sales/evidence`'];
        $number = $obj(['label' => $s, 'type' => ['type' => 'string', 'enum' => ['money', 'percent', 'number', 'text', 'day']], 'value' => $sN + ['description' => 'null = غيرُ معلوم'], 'currency' => $sN]);

        return [
            'OpsChange' => $obj(['what' => ['type' => 'string', 'enum' => array_keys(ChangeCatalogue::ALL)], 'of' => $s + ['description' => 'هويّةُ ما تغيّر: تُعاد مع `what` في `ops/changes/one`'], 'title' => $s, 'body' => $s, 'severity' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                'facts' => $arr($number) + ['description' => 'الرقمُ أوّلاً ثم ما يُقاس عليه'], 'source' => $s, 'period' => $dates, 'against' => $dates, 'open' => $screen, 'open_label' => $sN,
                'alert' => $obj(['since' => $s, 'by' => $sN + ['description' => 'من أقرّ به'], 'on' => $sN]) + ['nullable' => true, 'description' => 'null = لا تنبيهَ مفتوحاً عنها']]),
            'OpsChangeLook' => $obj(['what' => $s, 'title' => $s, 'rule' => $s, 'state' => ['type' => 'string', 'enum' => ['ok', 'unknown', 'idle']], 'reason' => $sN + ['description' => 'لماذا لا يُعرف أو لا يُسأل'], 'period' => $dates, 'against' => $dates, 'notes' => $arr($s),
                'judged' => $b + ['description' => 'false = يُعرض ولا يُنبَّه عليه حتى يكتمل مصدرُه'], 'changes' => $arr(['$ref' => '#/components/schemas/OpsChange'])]),
            'OpsPlanDrift' => $obj(['key' => $s, 'title' => $s, 'body' => $s, 'facts' => $arr($number), 'source' => $s, 'open' => $screen, 'open_label' => $s]),
            'OpsSourceCheck' => $obj(['measure' => ['type' => 'string', 'enum' => array_keys(\App\Support\Sources\Odoo\SourceCheck::MEASURES + \App\Support\Sources\Odoo\SourceCheck::AS_NOW)], 'label' => $s, 'now' => $b + ['description' => 'لا تاريخَ له في أودو: قورن كما هو ساعتَها، لا شهراً شهراً'],
                'done' => $b + ['description' => 'false = لم تُقارَن بعد'], 'differs' => $i, 'moved' => $i + ['description' => 'تبدّل في أودو بعد آخر استيراد: ليس خطأً'], 'agrees' => $i, 'failed' => $i, 'from' => $sN, 'to' => $sN, 'at' => $sN,
                'amounts' => $b + ['description' => 'false = المبالغُ محجوبةٌ عن هذا الحساب و`totals` فارغة'], 'months' => $arr($obj(['month' => $sN + ['description' => 'null لما لا تاريخَ له'], 'words' => $s, 'reason' => $sN, 'totals' => $arr($obj(['key' => $s, 'source' => $s, 'mirror' => $s]))]))]),
            'OpsSourceMonth' => $obj(['day' => $s, 'currency' => $sN, 'source' => $sN + ['description' => 'ما قاله أودو'], 'mirror' => $sN + ['description' => 'ما عندنا'], 'diff' => $sN + ['description' => 'عندنا ناقص أودو'],
                'state' => ['type' => 'string', 'enum' => ['agrees', 'differs', 'moved', 'unavailable', 'pending']], 'text' => $s, 'records' => $obj(['source' => $iN, 'mirror' => $iN]), 'at' => $s]),
            'OpsBooksFinding' => $obj(['id' => $s, 'check' => ['type' => 'string', 'enum' => array_keys(AuditCatalogue::ALL)], 'title' => $s, 'severity' => ['type' => 'string', 'enum' => array_keys(AuditCatalogue::SEVERITY)], 'severity_label' => $s,
                'sure' => $b + ['description' => 'false = يستحقّ نظرةً وقد يكون السجلُّ صحيحاً'], 'condition' => $s + ['description' => 'ما لوحظ'], 'kind' => ['type' => 'string', 'enum' => ['entry', 'document', 'payment', 'account', 'company', 'month', 'series', 'order']], 'reference' => $s, 'day' => $sN,
                'amount' => $sN + ['description' => 'null = لا مبلغَ لهذه الملاحظة'], 'currency' => $sN, 'amount_label' => $s, 'facts' => $arr($fact), 'party' => $sN, 'party_hidden' => $b, 'rule' => $s, 'do' => $s,
                'open' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => $s, 'description' => 'وسائطُ `ops/books/lines` للسطور خلفها'],
                'seen' => $s + ['description' => 'تُعاد مع القرار: قرارٌ على ما تبدّل يُردّ ٤٠٩'], 'state' => ['type' => 'string', 'enum' => array_keys(BooksFindings::STATES)], 'first_seen' => $s, 'gone_at' => $sN, 'back_at' => $sN,
                'decision' => $obj(['what' => $s, 'label' => $s, 'reason' => $sN, 'by' => $sN, 'at' => $sN, 'holds' => $b + ['description' => 'false = تبدّل السجلُّ بعده فعاد إلى الانتظار']]) + ['nullable' => true],
                'task' => $obj(['id' => $s, 'title' => $s, 'status' => $s, 'open' => $b]) + ['nullable' => true, 'description' => 'null مع `has_task` = مهمّةٌ لا يراها هذا الحساب'], 'has_task' => $b]),
            'OpsBooksFindingRecord' => $obj(['finding' => ['$ref' => '#/components/schemas/OpsBooksFinding'], 'may_decide' => $b, 'why' => $sN + ['description' => 'لماذا لا يقرّر هذا الحساب'], 'may_open_task' => $b, 'decisions' => $keyed, 'people' => $keyed,
                'document' => $obj(['name' => $sN, 'head' => $arr($fact), 'items' => $arr($obj(['name' => $s, 'quantity' => $s, 'amount' => $s, 'currency' => $s, 'unit_cost' => $sN + ['description' => 'في أوامر البيع وحدَها. null = لم تُكتب']])), 'entry' => $arr($obj(['account' => $s, 'party' => $sN, 'debit' => $s, 'credit' => $s, 'currency' => $s])),
                    'notes' => $arr($s), 'withheld' => $b + ['description' => 'true = في القيد سطرُ نقدٍ محجوبٌ عن هذا الحساب']])]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $i, $b, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $list = $arr($obj(['key' => $s, 'label' => $s]));
        $qp = fn (string $n, string $t, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => $t], 'description' => $d];
        $op = fn (string $sum, array $ok, array $params) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404'], 'params' => $params,
            'ok' => ['type' => 'object', 'properties' => ['data' => $obj($ok), 'request_id' => $sN]]];
        $company = $qp('company', 'string', 'معرّفُ الشركة');
        $write = fn (string $sum, array $ok, array $body, array $need) => ['tag' => 'operations', 'summary' => $sum, 'errors' => ['403', '404', '409', '422'], 'params' => ['Idempotency-Key'], 'bodyRequired' => true, 'body' => $obj($body) + ['required' => $need],
            'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]];

        return [
            'mobile.ops.changes' => $op('ما تغيّر في شركة ولم ينتبه له أحد: الملاحظاتُ بأرقامها وفترتها ومصدرها، وما نُظر فيه، وما لا يُعرف بسببه', ['company' => $s, 'companies' => $list, 'says' => $s, 'count' => $i,
                'groups' => $arr($obj(['key' => $s + ['description' => '`what` في `ops/changes/followup`'], 'label' => $s, 'items' => $arr($ref('OpsChangeLook')), 'followup' => $ref('OpsSalesFollowUp')])), 'hidden' => $arr($s) + ['description' => 'ما لا يقرؤه هذا الحساب'],
                'plan' => $arr($ref('OpsPlanDrift')) + ['description' => 'الخطةُ والموازنة: التنبيهُ عنهما من شاشتيهما'], 'payment_limit' => $obj(['amount' => $s, 'currency' => $s]) + ['nullable' => true, 'description' => 'حدُّ الدفعة الكبيرة، يكتبه المالكُ من الويب']], [$company]),
            'mobile.ops.changes.one' => $op('ملاحظةٌ واحدةٌ كما تُحسب الآن. و`change` فارغٌ = زالت', ['item' => $ref('OpsChangeLook'), 'change' => ['allOf' => [$ref('OpsChange')], 'nullable' => true],
                'behind' => $obj(['items' => $arr($obj(['order' => $s, 'day' => $s, 'item' => $s, 'quantity' => $s, 'unit' => $sN, 'price' => $sN, 'amount' => $s, 'currency' => $s])), 'count' => $i, 'page' => $i, 'pages' => $i]) + ['nullable' => true, 'description' => 'بنودُ الشراء خلف ملاحظة مورّد']],
                [$company, $qp('what', 'string', 'من الملاحظة'), $qp('of', 'string', 'من الملاحظة'), $qp('page', 'integer', 'صفحةُ `behind`')]),
            'mobile.ops.changes.followup' => $write('مهمّةُ مراجعةٍ واحدةٌ لمجموعةٍ بقرار إنسان (Idempotency). والإعادةُ تعيد المهمّةَ نفسَها (`created: false`)', ['allOf' => [$obj(['created' => $b]), $ref('OpsSalesFollowUp')]],
                ['company' => $s, 'what' => ['type' => 'string', 'enum' => array_keys(ChangeCatalogue::GROUPS)], 'title' => $sN, 'assignee_id' => $sN, 'due' => $sN], ['company', 'what']),
            'mobile.ops.changes.followup_reject' => $write('رفضُ الاقتراح بسببه، ولا يعود لهذه الحالات نفسِها (Idempotency)', $obj(['rejected' => $b]),
                ['company' => $s, 'what' => ['type' => 'string', 'enum' => array_keys(ChangeCatalogue::GROUPS)], 'reason' => $s], ['company', 'what', 'reason']),
            'mobile.ops.sources' => $op('جودةُ ما استُورد من أودو لشركة: إلى متى اكتمل، وما ينقص، وهل يطابق أودو في كلِّ مقياس', ['company' => $s, 'companies' => $list,
                'parts' => $arr($obj(['key' => $s, 'label' => $s, 'on' => $b, 'tone' => $s, 'state' => $s, 'through' => $sN, 'since' => $sN, 'gaps' => $arr($s), 'check' => $arr($ref('OpsSourceCheck')), 'open' => $sN + ['description' => '`figure` في `ops/sources/months`']]))], [$company]),
            'mobile.ops.sources.months' => $op('رقمٌ واحدٌ شهراً شهراً: ما قاله أودو وما عندنا والفرق. والمتبقّي لنا وعلينا والمخزونُ سطرٌ واحدٌ كما هو ساعةَ المقارنة', ['company' => $s, 'companies' => $list, 'figures' => $list, 'figure' => $s, 'label' => $s, 'now' => $b,
                'money' => $b + ['description' => 'false = كميّاتٌ لا مبالغ'], 'off' => $i, 'rows' => $arr($ref('OpsSourceMonth'))], [$company, $qp('figure', 'string', 'مفتاحٌ من `figures`')]),
            'mobile.ops.exchange_rates' => $op('آخرُ سعر صرفٍ مسجَّلٍ لكلِّ زوجٍ حتى يوم، بيومه ومن نشره — للمالك', ['day' => $s, 'rates' => $arr($obj(['from' => $s, 'to' => $s, 'rate' => $s + ['description' => 'نصٌّ عشريّ: كم من to بوحدةٍ من from'], 'day' => $s, 'source' => $sN + ['description' => 'null = لم يُسجَّل مصدرُه'], 'inverted' => $b, 'age' => $i,
                'old' => $b + ['description' => 'فوق ٣١ يوماً: لا تُحوَّل به مبيعاتُ أودو ودفاترُه']]))], [$qp('day', 'string', 'YYYY-MM-DD، وبلاه اليوم')]),
            'mobile.ops.closing' => $op('حتى متى أُقفلت دفاترُ الشركة، وطلبُ الإقفال المنتظر، وما يملكه هذا القارئ', ['company' => $s, 'companies' => $list, 'closed_through' => $sN + ['description' => 'null = لا فترةَ مقفلة'],
                'waiting' => $obj(['id' => $s, 'through' => $s, 'note' => $sN, 'asked_by' => $s, 'asked_at' => $sN, 'covers' => $obj(['entries' => $i, 'documents' => $i]), 'blockers' => $obj(['entries' => $i, 'documents' => $i])]) + ['nullable' => true],
                'can' => $obj(['ask' => $b, 'approve' => $b, 'refuse' => $b, 'withdraw' => $b, 'reopen' => $b]), 'why' => $sN + ['description' => 'لماذا لا يعتمد الطلبَ المنتظر'], 'suggest' => $sN,
                'history' => $arr($obj(['id' => $s, 'version' => $i + ['nullable' => true, 'description' => 'نسخةُ أرصدته: تُفتح من `ops/closing/{id}/balances`، وnull = لا نسخة'], 'balanced' => $b + ['nullable' => true, 'description' => 'false = دفاترُ أودو لم تتوازن يومَ الإقفال، والفرقُ في `off_by` من `ops/closing/{id}/balances`'], 'through' => $s, 'state' => $s, 'label' => $s, 'asked_by' => $s, 'decided_by' => $sN, 'decision_reason' => $sN, 'reopened_by' => $sN, 'reopened_at' => $sN, 'reopen_reason' => $sN])), 'step_up_purpose' => $s], [$company]),
            'mobile.ops.closing.balances' => $op('أرصدةُ دفاتر أودو التي أُقفلت عليها الفترة (`version` في `ops/closing` ليست null)، وما تبدّل منها في أودو بعدها حساباً حساباً', ['company' => $s, 'through' => $s, 'number' => $i + ['description' => 'رقمُ النسخة لهذا اليوم'], 'taken_at' => $s, 'currency' => $sN,
                'stop' => $sN + ['description' => 'لماذا لا أرصدةَ تُعرض'], 'intact' => $b + ['nullable' => true, 'description' => 'false = سطورُها ليست كما حُفظت'], 'note' => $sN, 'accounts' => $i + ['nullable' => true], 'off_by' => $sN + ['description' => 'مجموعُ الأرصدة: غيرُ الصفر دفاترُ لم تتوازن، ويُقال في `note`'], 'unmeasured' => $arr($s) + ['description' => 'شركاتٌ في أودو رُبطت بعد الإقفال فلم تُقَس، ولا تدخل `differs`'], 'now' => $sN + ['description' => 'لماذا لا يُعرف ما في أودو الآن'],
                'differs' => $arr($obj(['code' => $sN, 'name' => $s, 'kept' => $s, 'now' => $s, 'difference' => $s, 'open' => $obj(['account' => $s, 'to' => $s]) + ['description' => 'وسائطُ `ops/books/lines`']])) + ['nullable' => true, 'description' => 'null = غيرُ معلوم، وفارغةٌ = لا فرق'],
                'before' => $obj(['number' => $i, 'count' => $i]) + ['nullable' => true, 'description' => 'النسخةُ التي قبلها وعددُ الحسابات المختلفة'], 'before_partial' => $b + ['description' => 'شركةٌ قيست في إحداهما وحدَها لم تُقابَل']], []),
            'mobile.ops.closing.act' => $write('طلبُ إقفالٍ (`ask` ومعه `through`) أو `approve` · `refuse` · `withdraw` للطلب المنتظر، أو `reopen` لآخر إقفال (Idempotency). والطلبُ والاعتمادُ وإعادةُ الفتح بتأكيد الهويّة (٤٢٨)', $obj(['state' => $s, 'closed_through' => $sN]),
                ['company' => $s, 'do' => ['type' => 'string', 'enum' => array_keys(Closings::DOES)], 'id' => $sN, 'through' => $sN, 'text' => $sN], ['company', 'do']),
            'mobile.ops.books.kinds' => $op('حساباتُ الإيراد أو المصروف بما صُنّفت به، وما لم يُصنَّف أوّلاً ومعه اقتراحٌ ودليلُه', ['company' => $s, 'companies' => $list, 'side' => ['type' => 'string', 'enum' => array_keys(KindList::SIDES)], 'kinds' => $list,
                'may' => $b + ['description' => 'يحقّ له التصنيف'], 'currency' => $sN, 'reason' => $sN + ['description' => 'لماذا لا أرقام'], 'period' => $obj(['from' => $s, 'to' => $s]) + ['nullable' => true], 'waiting' => $i + ['nullable' => true, 'description' => 'ما لم يُصنَّف'], 'notes' => $arr($s),
                'items' => $arr($obj(['key' => $s + ['description' => '`account` عند التصنيف'], 'code' => $sN, 'name' => $s, 'amount' => $s, 'kind' => $sN + ['description' => 'null = غيرُ مصنَّف'], 'kind_label' => $sN, 'by' => $sN + ['description' => 'given قاله إنسان · stated يقوله نوعُ الحساب في أودو'],
                    'person' => $sN, 'at' => $sN, 'note' => $sN, 'seen' => $s + ['description' => 'تُعاد مع التصنيف'], 'suggestion' => $obj(['kind' => $s, 'label' => $s, 'why' => $s]) + ['nullable' => true]]))],
                [$company, $qp('side', 'string', 'expense · income')]),
            'mobile.ops.books.kinds.give' => $write('نوعُ حسابٍ كما يقوله من يحرّر القيود (Idempotency). و`kind` فارغٌ يمحو ما قيل، وما صنّفه زميلٌ بعد القراءة يُردّ ٤٠٩', $obj(['account' => $s, 'kind' => $sN]),
                ['company' => $s, 'account' => $s, 'kind' => $sN, 'note' => $sN, 'seen' => $s], ['company', 'account']),
            'mobile.ops.books.choices' => $op('أنواعُ الضرائب (`of=tax`) أو حساباتُ المالك والقروض (`of=role`): المعتمدُ، وما ينتظر شخصاً ثانياً، وما سُجّل لكلِّ ضريبةٍ بجانب نسبتها في سنةٍ حتى أمس', ['company' => $s, 'companies' => $list, 'of' => $s, 'sections' => $list + ['description' => 'ما يُفتح لهذا الحساب'], 'choices' => $list, 'currency' => $sN,
                'reason' => $sN + ['description' => 'لماذا لا شيءَ يُعرض'], 'can' => $obj(['ask' => $b, 'decide' => $b]), 'waiting' => $i, 'unsaid' => $i, 'period' => $obj(['from' => $s, 'to' => $s]) + ['nullable' => true, 'description' => 'null = المسجَّلُ غيرُ معلوم'],
                'totals' => $arr($obj(['label' => $s, 'amount' => $s])) + ['description' => 'المسجَّلُ بتصنيفه المعتمد'], 'accounts' => $arr($obj(['key' => $s, 'label' => $s, 'allowed' => $arr($s)])) + ['description' => 'حساباتٌ لم يُقل فيها شيء'], 'step_up_purpose' => $s,
                'items' => $arr($obj(['key' => $s, 'code' => $sN, 'name' => $s, 'facts' => $s + ['description' => 'ما يقوله أودو فيه'], 'allowed' => $arr($s) + ['description' => 'فارغةٌ = لا يُصنَّف'], 'choice' => $sN + ['description' => 'المعتمدُ الساري، وnull = غيرُ مصنَّف'], 'choice_label' => $sN,
                    'by' => $sN, 'second' => $sN, 'confirmed_at' => $sN, 'note' => $sN, 'lapsed' => $sN + ['description' => 'كان معتمداً ثم تبدّل في أودو فسقط'],
                    'asked' => $obj(['id' => $s, 'choice' => $s, 'label' => $s, 'by' => $s, 'at' => $s, 'note' => $sN, 'why' => $sN + ['description' => 'لماذا لا يعتمده هذا الحساب'], 'confirm' => $b, 'refuse' => $b, 'withdraw' => $b]) + ['nullable' => true],
                    'recorded' => $obj(['recorded' => $s, 'count' => $i, 'expected' => $sN + ['description' => 'null = لا تُقابَل، والسببُ في `why`'], 'difference' => $sN, 'off' => $i, 'why' => $sN]) + ['nullable' => true, 'description' => 'null = لا شيءَ سُجّل لها، أو `period` فارغ']]))],
                [$company, $qp('of', 'string', 'tax · role')]),
            'mobile.ops.books.choices.act' => $write('اقتراحُ تصنيف (`ask` ومعه `key` و`choice`، و`none` يزيله)، أو `confirm` · `refuse` · `withdraw` لما ينتظر ومعه `id` (Idempotency). والاعتمادُ لشخصٍ ثانٍ بتأكيد الهويّة (٤٢٨)، وما تبدّل يُردّ ٤٠٩', $obj(['state' => $s]),
                ['company' => $s, 'of' => $s, 'do' => ['type' => 'string', 'enum' => array_keys(\App\Support\Insights\Books\Choices\ChoiceDesk::DOES)], 'key' => $sN, 'choice' => $sN, 'id' => $sN, 'text' => $sN], ['company', 'of', 'do']),
            'mobile.ops.books.audit' => $op('تدقيقُ الدفاتر لشركة: ما لوحظ وينتظر قراراً، وما فُحص في كلِّ سنةٍ وما لم يُفحص بسببه', ['company' => $s, 'companies' => $list, 'state' => $s, 'states' => $list,
                'counts' => $obj(['waiting' => $i, 'said' => $i, 'gone' => $i]), 'names' => $b + ['description' => 'false = أسماءُ الأطراف محجوبة'], 'items' => $arr($ref('OpsBooksFinding')), 'count' => $i, 'page' => $i, 'pages' => $i,
                'checks' => $arr($obj(['key' => $s, 'title' => $s, 'severity' => $s, 'severity_label' => $s, 'sure' => $b, 'rule' => $s, 'do' => $s, 'now' => $b, 'waiting' => $i, 'status' => ['type' => 'string', 'enum' => ['found', 'clean', 'not_checked', 'pending']], 'why' => $sN,
                    'years' => $arr($obj(['year' => $sN + ['description' => 'null = يُسأل عن حاله الآن'], 'to' => $s, 'status' => $s, 'code' => $sN, 'said' => $sN, 'examined' => $i, 'affected' => $i, 'notes' => $arr($s), 'at' => $s]))])),
                'hidden' => $arr($s) + ['description' => 'فحوصٌ حُجبت مع رصيد البنوك']],
                [$company, $qp('state', 'string', implode(' · ', array_keys(BooksFindings::STATES))), $qp('check', 'string', 'مفتاحُ فحصٍ من `checks`'), $qp('page', 'integer', 'الصفحة (' . BooksFindings::PER_PAGE . ')')]),
            'mobile.ops.books.audit.finding' => ['ok' => ['type' => 'object', 'properties' => ['data' => $ref('OpsBooksFindingRecord'), 'request_id' => $sN]]] + $op('ملاحظةٌ بمستندها كما هو في المستورد، وما قيل فيها', [], []),
            'mobile.ops.books.audit.decide' => $write('قرارُ إنسانٍ في ملاحظة (Idempotency): `fine` السجلُّ صحيح، و`accepted` يُقبل كما هو بسبب، و`task` مهمّةٌ لمن يصحّحه في أودو، و`again` تعود إلى الانتظار', $ref('OpsBooksFindingRecord'),
                ['decision' => ['type' => 'string', 'enum' => [...array_keys(FindingDecision::WHAT), FindingDecision::AGAIN]], 'seen' => $s, 'reason' => $sN, 'title' => $sN, 'assignee_id' => $sN, 'due' => $sN], ['decision', 'seen']),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: \Closure, 5: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'integer'], ['type' => 'boolean'], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
