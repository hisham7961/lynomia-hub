<?php

namespace App\Support\Mobile;

use App\Models\LawSourceChange;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\LegalEntityGrant;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Law\CaseCosts;
use App\Support\Law\Facts\FactForm;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\Ownership;
use App\Support\Law\Gaps;
use App\Support\Law\Rules\RuleWords;

/** وصفاتُ OpenAPI لمسارات `ops/law*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). ما يُجاب به في `LawShape` */
final class MobileLawSpec
{
    private const MONEY = 'نصٌّ عشريّ بلا فواصل';

    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $i, $iN, $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $maybe = fn (string $n, string $why = '') => ['allOf' => [$ref($n)], 'nullable' => true] + ($why === '' ? [] : ['description' => $why]);
        $of = fn (array $keys) => ['type' => 'string', 'enum' => array_map('strval', $keys)];
        $pair = $arr($obj(['key' => $s, 'label' => $s]));
        $titled = $arr($obj(['id' => $s, 'title' => $s]));
        $named = $arr($obj(['id' => $s, 'name' => $s]));
        $head = ['id' => $s, 'name' => $s, 'kind' => $of(array_keys(LegalEntity::KINDS)), 'status' => $of(array_keys(LegalEntity::STATUSES)), 'status_label' => $s, 'country' => $sN, 'form' => $sN, 'place' => $sN];
        $signed = fn (array $more = []) => $obj(['by' => $sN, 'on' => $sN] + $more) + ['nullable' => true];
        $rows = $arr($obj(['id' => $s, 'title' => $s, 'status' => $sN, 'about' => $s, 'on' => $sN]));
        $open = fn (string $of) => $obj(['open' => $i, 'closed' => $i, 'items' => $rows]) + ['nullable' => true, 'description' => "{$of} المفتوحةُ لشركاته. `null` لمن لا يقرؤها، وعن يومٍ مضى"];
        $money = $sN + ['description' => self::MONEY];
        $told = $arr($obj(['label' => $s, 'text' => $s]));
        $lines = $arr($obj(['line' => $i, 'text' => $s]));
        $spend = ['state' => $of(['paid', 'owed', 'part', 'word', 'unseen', 'void']) + ['description' => '`word` مبلغٌ كُتب بلا مستند، `unseen` مستندٌ لا يظهر لهذا الحساب، `void` لا يُحسب لسببه'], 'why' => $sN, 'day' => $sN, 'currency' => $sN, 'paid' => $money, 'owed' => $money,
            'document' => $obj(['id' => $sN + ['description' => '`null` = حُذف، فيُسمّى ولا يُفتح'], 'number' => $s]) + ['nullable' => true]];
        $field = ['key' => $s, 'label' => $s, 'type' => $s, 'required' => $b, 'value' => $sN, 'options' => $pair + ['nullable' => true]];
        $differ = $arr($obj(['company_id' => $s, 'key' => $s, 'label' => $s, 'here' => $s, 'there' => $s]));
        $adds = $arr($obj(['key' => $s, 'label' => $s, 'section' => $of(array_keys(FactKey::SECTIONS))]));

        return [
            'OpsLawDate' => $obj(['title' => $s, 'kind' => $sN, 'authority' => $sN, 'day' => $sN, 'days' => $iN + ['description' => 'سالبٌ لما فات'], 'late' => $b, 'near' => $b, 'why' => $sN, 'act' => $sN + ['description' => 'المطلوب، لمن يملك فعلَه'],
                'module' => $sN, 'id' => $sN, 'entity_id' => $sN]),
            'OpsLawFact' => $obj(['id' => $s, 'key' => $s, 'label' => $s, 'text' => $s, 'details' => $arr($obj(['label' => $s, 'text' => $s])), 'grade' => $of(array_keys(LegalEntityFact::GRADES)), 'grade_label' => $s, 'from' => $s, 'to' => $sN,
                'source' => $obj(['module' => $s, 'id' => $s, 'title' => $s]) + ['nullable' => true], 'source_hidden' => $b + ['description' => 'لها مصدرٌ لا يظهر لهذا الحساب، ولا يُسمّى'], 'note' => $sN, 'unsourced' => $b + ['description' => 'لا مصدرَ لها ونوعُها يُكتب بمصدره']]),
            'OpsLawFacts' => $obj(['key' => $s, 'label' => $s, 'section' => $of(array_keys(FactKey::SECTIONS)), 'section_label' => $s, 'items' => $arr($ref('OpsLawFact'))]),
            'OpsLawHead' => $obj($head),
            'OpsLawOwnership' => $obj(['state' => $of(array_keys(Ownership::STATES)), 'state_label' => $s, 'classes' => $arr($obj(['class' => $sN, 'total' => $s, 'left' => $sN, 'state' => $of(array_keys(Ownership::STATES)),
                'holders' => $arr($obj(['name' => $s, 'percentage' => $sN, 'entity' => $obj(['id' => $s, 'name' => $s]) + ['nullable' => true, 'description' => 'المالكُ كيانٌ عندنا يصله هذا الحساب'], 'fact' => $ref('OpsLawFact')]))]))]),
            'OpsLawEntity' => $obj($head + ['day' => $s, 'past' => $b, 'private' => $b + ['description' => 'أيقرأ هذا الحسابُ الخاصّ'], 'may' => $obj(['write' => $b, 'grant' => $b, 'discard' => $b]),
                'identity' => $arr($obj(['key' => $s, 'label' => $s, 'value' => $s, 'text' => $s])), 'notes' => $sN, 'companies' => $arr($obj(['id' => $s, 'name' => $s, 'link' => $sN])) + ['nullable' => true, 'description' => '`null` عن يومٍ مضى: الربطُ حالُ اليوم'], 'companies_hidden' => $i,
                'differences' => $differ, 'waiting' => $arr($obj(['link' => $s, 'company' => $sN, 'by' => $sN, 'basis' => $sN, 'compared' => $arr($obj(['key' => $s, 'label' => $s, 'here' => $sN, 'there' => $sN, 'differs' => $b])), 'why_not' => $sN, 'unknown' => $arr($of(['entity', 'company'])) + ['description' => 'هويّةٌ لا يُعرف من كتبها كما هي الآن. تُقال لمن يتحقّق ولا تمنعه'], 'seen' => $sN + ['description' => 'بصمةُ ما عُرض، تُعاد مع `verify`'], 'may_refuse' => $b])),
                'linkable' => $named, 'near' => $arr($ref('OpsLawDate')), 'near_without' => $arr($of(['compliance', 'cases', 'letters'])) + ['description' => 'ما لا يقرؤه هذا الحساب، فلا تدخل مواعيدُه'],
                'registrations' => $arr($obj(['module' => $s, 'id' => $s, 'title' => $s, 'kind' => $sN, 'authority' => $sN, 'state' => $of(array_keys(DutyJudge::STATES)), 'state_label' => $s, 'day' => $sN, 'days' => $iN])) + ['nullable' => true, 'description' => 'من سجل الامتثال لشركاته'],
                'cases' => $open('القضايا'), 'letters' => $open('المراسلات'), 'acts' => $obj(['count' => $i, 'items' => $rows]) + ['nullable' => true], 'ownership' => $maybe('OpsLawOwnership', '`null` لمن لا يقرأ الخاصّ'),
                'facts' => $arr($ref('OpsLawFacts')), 'later' => $arr($ref('OpsLawFact')) + ['description' => 'ما يبدأ بعد اليوم'],
                'course' => $arr($obj(['key' => $of(FactKey::COURSE), 'title' => $s, 'steps' => $arr($obj(['text' => $s, 'from' => $s, 'to' => $sN, 'grade' => $s]))])) + ['description' => 'المناصبُ ومن تعاقب عليها، ومراحلُ حياة الكيان، حيث وقع أكثرُ من واحد'],
                'gaps' => $arr($obj(['key' => $s, 'label' => $s, 'state' => $of(array_keys(Gaps::STATES)), 'state_label' => $s, 'why' => $sN, 'none' => $sN + ['description' => 'مفتاحُ «ليس له» لهذا البند']])), 'adds' => $adds]),
            'OpsLawCompany' => $obj(['id' => $s, 'name' => $s, 'reads' => $b, 'day' => $s, 'past' => $b, 'may' => $obj(['write' => $b, 'start' => $b]),
                'entity' => ['allOf' => [$ref('OpsLawHead'), $obj(['near' => $arr($ref('OpsLawDate')), 'unknown' => $i, 'differences' => $differ])], 'nullable' => true],
                'waiting' => $obj(['entity_id' => $sN]) + ['nullable' => true, 'description' => 'اقتُرح ربطُها ولم يُتحقَّق منه'], 'facts' => $arr($ref('OpsLawFacts')), 'later' => $arr($ref('OpsLawFact')), 'adds' => $adds]),
            'OpsLawGrant' => $obj(['id' => $s, 'person' => $s, 'kind' => $of(array_keys(LegalEntityGrant::KINDS)), 'kind_label' => $s, 'areas' => $arr($s), 'purpose' => $s, 'from' => $sN, 'until' => $sN, 'by' => $sN, 'state' => $of(['standing', 'later', 'ended', 'withdrawn']), 'withdrawn' => $signed(['why' => $s])]),
            'OpsLawFactForm' => $obj(['of' => $of(['entity', 'company']), 'id' => $s, 'name' => $s, 'key' => $s, 'label' => $s, 'fact' => $maybe('OpsLawFact'), 'by' => $sN, 'do' => $of(array_keys(FactForm::DOES)), 'does' => $arr($obj(['key' => $of(array_keys(FactForm::DOES)), 'label' => $s, 'about' => $s])),
                'writes' => $b + ['description' => 'أيكتب قيمةً، أم فعلٌ على الصفِّ وحدَه'], 'why_not' => $sN, 'fields' => $arr($obj($field)), 'from' => $sN, 'to' => $sN, 'source' => $sN, 'note' => $sN, 'sources' => $arr($obj(['ref' => $s, 'title' => $s, 'module_label' => $s])), 'wants_paper' => $b]),
            'OpsLawForm' => $obj(['id' => $sN, 'company' => $obj(['id' => $s, 'name' => $s]) + ['nullable' => true], 'fields' => $arr($obj($field + ['suggestions' => $arr($s)])), 'asks_how' => $b + ['description' => 'يُسأل: تغيّر من يومٍ (`how=change` و`from`)، أم كُتب خطأً (`reason`)']]),
            'OpsLawCase' => $obj(['id' => $s, 'open' => $b + ['nullable' => true, 'description' => '`null` لمن حُجبت عنه الحالة'], 'near' => $arr($ref('OpsLawDate')), 'near_hidden' => $b, 'about' => $titled, 'contested' => $titled, 'about_unknown' => $b + ['description' => 'اعتراضٌ أو استئنافٌ لم يُكتب على أيِّ قضية'],
                'costs' => $obj(['lines' => $arr($obj(['id' => $s, 'kind' => $s, 'note' => $sN, 'by' => $sN] + $spend)), 'totals' => $arr($obj(['currency' => $s, 'paid' => $s, 'owed' => $s])) + ['description' => 'لكلِّ عملةٍ مجموعُها وحدَها، وما دُفع لا يُجمع مع ما لم يُدفع'], 'unseen' => $i, 'void' => $i]) + ['nullable' => true, 'description' => '`null` لمن حُجبت عنه المبالغ'],
                'may_write' => $b, 'documents' => $titled, 'kinds' => $arr($of(CaseCosts::KINDS)), 'currencies' => $arr($s)]),
            'OpsLawMinute' => $obj(['id' => $s, 'hidden' => $b + ['description' => 'حُجبت عنه حالُ المحضر، فلا يُقال ما وراءها'], 'draft' => $b + ['nullable' => true], 'blind' => $b + ['description' => 'حُجب عنه حقلٌ من المحضر، فلا يعتمده ولا يُقال ما ينقصه'], 'lacks' => $arr($obj(['field' => $s, 'text' => $s])), 'paper' => $obj(['id' => $sN, 'name' => $sN]) + ['nullable' => true], 'paper_moved' => $sN,
                'approved' => $signed(), 'cancelled' => $signed(['why' => $sN]), 'refused' => $signed(['why' => $sN]), 'rests' => $arr($s) + ['description' => 'ما يمنع الإلغاء'],
                'waits' => $obj(['for' => $of(['approve', 'cancel']), 'by' => $sN, 'on' => $sN, 'why' => $sN, 'stale' => $b, 'why_not_approve' => $sN, 'why_not_reject' => $sN, 'seen' => $sN + ['description' => 'بصمةُ ما عُرض، تُعاد مع `approve`'], 'asked' => $s + ['description' => 'رقمُ الطلب المعروض، يُعاد مع `approve` و`reject`: طلبٌ حلّ محلَّه غيرُه يُردّ ٤٢٢']]) + ['nullable' => true],
                'may' => $obj(['ask' => $b, 'cancel' => $b, 'pay' => $b, 'unpay' => $b, 'whose' => $b + ['description' => 'يقول لمن دفعةٌ لا يُعرف صاحبُها (`unattached`) أو لم تتبعه إلا باسمه (`by_name_only`)، أو يصحّح ما قيل عنها']]), 'writes' => $obj(['label' => $s, 'entity_id' => $s, 'key' => $s, 'source' => $s]) + ['nullable' => true, 'description' => 'ما يغيّره المحضرُ في ملفِّ الكيان، ويكتبه شخصٌ بنموذج الحقيقة'],
                'dividend' => $obj(['why_not' => $sN, 'currency' => $s, 'total' => $money, 'left' => $money, 'over' => $money + ['description' => 'ما كُتب أنه دُفع فوق ما وُزّع. وفي المالك فوق نصيبه'], 'unseen' => $i, 'unattached' => $money + ['description' => 'ما دُفع ولا يُعرف لمن هو من ملّاك يوم القرار. لا تُكتب دفعةٌ بعده حتى يُقال'], 'entity_id' => $sN, 'owners' => $arr($obj(['id' => $s, 'name' => $s, 'mark' => $sN + ['description' => 'ما يفرّقه عن مالكٍ آخر بالاسم نفسِه'], 'share' => $s, 'due' => $money, 'paid' => $money, 'owed' => $money, 'left' => $money, 'over' => $money])),
                    'payments' => $arr($obj(['id' => $s, 'owner_id' => $sN, 'unattached' => $b, 'not_an_owner' => $b, 'by_name_only' => $b + ['description' => 'تغيّرت حصّةُ صاحبها بعدها ولا رقمَ هويّةٍ يُثبت أنها له'], 'may_say_whose' => $b + ['description' => 'يصلح لها `whose` لمن يملكه (`may.whose`)'], 'said' => $signed(['why' => $s]), 'name' => $sN, 'reference' => $sN, 'by' => $sN] + $spend))]) + ['nullable' => true], 'dividend_hidden' => $b, 'documents' => $titled]),
            'OpsLawLetter' => $obj(['id' => $s, 'hidden' => $b + ['description' => 'حُجبت عنه الحالةُ أو الاتجاهُ أو الردّ'], 'incoming' => $b + ['nullable' => true], 'waits' => $b, 'near' => $arr($ref('OpsLawDate')), 'near_hidden' => $b,
                'answer' => $obj(['id' => $s, 'title' => $s, 'on' => $sN, 'late_days' => $i]) + ['nullable' => true], 'more' => $arr($obj(['id' => $s, 'title' => $s, 'on' => $sN])), 'drafts' => $arr($obj(['id' => $s, 'title' => $s, 'on' => $sN])), 'about' => $arr($obj(['id' => $s, 'title' => $s, 'on' => $sN])),
                'reply' => ['type' => 'object', 'additionalProperties' => $s, 'nullable' => true, 'description' => 'قيمٌ يبدأ بها نموذجُ مراسلةٍ جديدةٍ ردّاً عليها'],
                'papers' => $arr($obj(['id' => $s, 'name' => $s])) + ['description' => 'ما يُقرأ من ملفّاتها. فارغةٌ لمن لا يعدّلها أو أُطفئت القدرة'],
                'read' => $obj(['id' => $s, 'name' => $s, 'why' => $sN + ['description' => 'لماذا لم يُقرأ'], 'fill' => ['type' => 'object', 'additionalProperties' => $s, 'description' => 'يُملأ بها نموذجُ التعديل. لا تُحفظ حتى يراجعها إنسان'],
                    'items' => $arr($obj(['key' => $s, 'label' => $s, 'value' => $sN, 'why' => $sN, 'quotes' => $arr($s)])), 'none' => $arr($s), 'partly' => $b]) + ['nullable' => true, 'description' => 'لمن طلب `paper`: ما اقتُرح من الملفّ، كلٌّ بسطره']]),
            'OpsLawVerdicts' => $obj(['id' => $s, 'name' => $s, 'day' => $s, 'country' => $sN, 'unknown' => $sN + ['description' => 'لماذا لا حكم. إن كُتب فلا يُفهم أن لا شيءَ يلزم'], 'covers' => $sN, 'lacks' => $sN + ['description' => 'ما لا تغطّيه القواعد'],
                'verdicts' => $arr($obj(['rule' => $s, 'version_id' => $s, 'version' => $i, 'title' => $s, 'statement' => $s, 'answer' => $of(array_keys(RuleWords::ANSWERS)), 'answer_label' => $s, 'says' => $told, 'missing' => $told, 'unverified' => $b + ['description' => 'بُني على ما لم يُتحقَّق منه'], 'from' => $sN, 'until' => $sN,
                    'review' => $sN + ['description' => 'تحتاج نظراً، ولماذا'], 'sources' => $arr($obj(['title' => $s, 'article' => $s, 'site' => $sN]))])), 'questions' => $arr($obj(['rule' => $s, 'label' => $s])) + ['description' => 'ما ليس في الملف، ويُجاب عنه من الويب'], 'disclaimer' => $s]),
            'OpsLawChange' => $obj(['id' => $s, 'source_id' => $s, 'title' => $s, 'country' => $sN, 'site' => $sN, 'kind' => $of(array_keys(LawSourceChange::KINDS)), 'kind_label' => $s, 'seen_at' => $s, 'since' => $sN, 'added' => $lines, 'added_count' => $i, 'removed' => $lines, 'removed_count' => $i + ['description' => 'العددُ كلُّه، وقد يزيد على ما حُفظ من السطور'],
                'rules' => $arr($obj(['version_id' => $s, 'version' => $i, 'rule' => $s, 'title' => $s, 'waits' => $b]))]),
            'OpsLawPaper' => $obj(['id' => $s, 'name' => $s, 'module' => $s, 'record_id' => $s, 'privileged' => $b, 'with_document' => $b + ['description' => 'سريتُه من الوثيقة التي هو ملفُّها، فتُرفع عنها'], 'may' => $obj(['mark' => $b, 'lift' => $b]), 'cases' => $titled,
                'note' => $obj(['by' => $sN, 'on' => $sN, 'why' => $sN, 'case' => $obj(['id' => $s, 'title' => $s]) + ['nullable' => true], 'same' => $arr($obj(['module' => $s, 'id' => $s, 'name' => $s])) + ['description' => 'الملفُّ نفسُه في مكانٍ آخر بلا وسم'], 'same_unseen' => $i]) + ['nullable' => true]]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $b, $i, , $obj, $arr] = self::shapes();
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $qp = fn (string $n, string $d) => ['name' => $n, 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => $d];
        $op = fn (string $sum, array $ok, array $err, array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;
        $writes = fn (array $body, array $need, array $more = []) => ['bodyRequired' => true, 'params' => ['Idempotency-Key'], 'body' => $obj($body) + ['required' => $need]] + $more;
        $said = $obj(['said' => $s, 'id' => $s]);
        $do = fn (string ...$x) => ['type' => 'string', 'enum' => $x];
        $on = $qp('on', 'يومٌ مضى (YYYY-MM-DD): كما كان يومَها');
        $asks = '428 `STEP_UP_REQUIRED` بالغرض في `purpose`، ثم يُعاد الطلبُ نفسُه';

        return [
            'mobile.ops.law' => $op('الكياناتُ القانونيةُ التي يصلها هذا الحساب، وما فات أو اقترب في قضاياه ومراسلاته وولايات المديرين. و`reads: false` لمن له المواعيدُ وحدَها',
                $obj(['reads' => $b, 'may_create' => $b, 'waiting' => $i + ['description' => 'اقتراحاتُ ربطٍ لم يُتحقَّق منها'], 'near' => $arr($ref('OpsLawDate')), 'entities' => $arr(['allOf' => [$ref('OpsLawHead'), $obj(['companies' => $arr($obj(['id' => $sN, 'name' => $sN, 'state' => ['type' => 'string', 'enum' => array_keys(LegalEntityCompany::STATES)], 'state_label' => $s]))])]]),
                    'without' => $arr($obj(['id' => $s, 'name' => $s, 'may_start' => $b])) + ['description' => 'شركاتٌ لا كيانَ لها بعد']]), ['403', '404']),
            'mobile.ops.law.entity' => $op("ملفُّ الكيان: من هو، ومن يملكه، وما يقترب موعدُه، وما لا نعرفه عنه. لكلِّ حقيقةٍ درجتُها وتاريخُها ومصدرُها", $ref('OpsLawEntity'), ['403', '404'], ['params' => [$on]]),
            'mobile.ops.law.rules' => $op('ما تقوله القواعدُ المعتمدةُ عن الكيان: لكلِّ حكمٍ قاعدتُه ونسختُها ومصدرُها. وحيث لا قواعدَ معتمدةً يقول `unknown` ولا حكمَ', $ref('OpsLawVerdicts'), ['403', '404'], ['params' => [$on]]),
            'mobile.ops.law.changes' => $op('نصوصٌ رسميةٌ تغيّرت ولم يُنظر فيها، الأقدمُ أولاً، والقواعدُ التي تستند إليها. لا تتغيّر قاعدةٌ بها', $obj(['waiting' => $i, 'disclaimer' => $s, 'items' => $arr($ref('OpsLawChange'))]), ['403', '404']),
            'mobile.ops.law.new' => $op('نموذجُ ملفٍّ جديد، ومن بيانات الشركة إن سُمّيت', $ref('OpsLawForm'), ['403', '404'], ['params' => [$qp('company', 'معرّفُ الشركة')]]),
            'mobile.ops.law.edit' => $op('نموذجُ تعديل الهويّة. وما غاب عن الطلب يبقى كما هو', $ref('OpsLawForm'), ['403', '404']),
            'mobile.ops.law.start' => $op('بدءُ ملفِّ كيان بحقول نموذجه (Idempotency). و`company` يقترح ربطَه بها', $said, ['403', '404', '422'], $writes(['company' => $sN, 'another' => $b + ['description' => 'بعد أن يُقال إن مثلَه مكتوب']], [], ['created' => true])),
            'mobile.ops.law.act' => $op("فعلٌ على الكيان (Idempotency). والاقتراحُ والتحقُّقُ وإنهاءُ ربطٍ متحقَّقٍ والمنحُ والسحبُ بعد تأكيد الهوية: {$asks}", $obj(['said' => $s, 'id' => $s, 'gone' => $b + ['description' => 'لم يعد يصله هذا الحساب']]), ['403', '404', '409', '422', '428'],
                $writes(['do' => $do('save', 'propose', 'verify', 'unlink', 'give', 'take', 'discard'), 'company' => $sN, 'basis' => $sN, 'link' => $sN, 'seen' => $sN, 'user' => $sN, 'purpose' => $sN, 'from' => $sN, 'until' => $sN, 'areas' => $arr($do(...array_keys(LegalEntityGrant::AREAS))), 'grant' => $sN, 'reason' => $sN, 'how' => $do('change', 'correct')], ['do'])),
            'mobile.ops.law.access' => $op('من يصل إلى الكيان بمنحةٍ باسمه أو من شركته، ومن يُعطى — لحامل إذن المنح', $obj(['id' => $s, 'name' => $s, 'grants' => $arr($ref('OpsLawGrant')), 'through' => $arr($obj(['name' => $s, 'role' => $sN])), 'receivers' => $arr($obj(['id' => $s, 'name' => $s])),
                'areas' => $arr($obj(['key' => $do(...array_keys(LegalEntityGrant::AREAS)), 'label' => $s])) + ['description' => 'ما يملك هذا الحسابُ أن يعطيه فوق القراءة']]), ['403', '404']),
            'mobile.ops.law.company' => $op('ما في صفحة الشركة من ملفِّها القانوني: كيانُها، وحقائقُها المؤرَّخة', $ref('OpsLawCompany'), ['404'], ['params' => [$on]]),
            'mobile.ops.law.log' => $op('ما كُتب في الملفِّ ومن كتبه، والأحدثُ أولاً. `of` = entities · companies', $obj(['items' => $arr($obj(['on' => $sN, 'by' => $sN, 'what' => $s, 'text' => $s, 'from' => $sN, 'to' => $sN, 'state' => $s, 'note' => $sN, 'closed_by' => $sN, 'verified_by' => $sN]))]), ['403', '404']),
            'mobile.ops.law.fact' => $op('نموذجُ حقيقةٍ أو فعلٍ على صفٍّ منها. `of` = entities · companies', $ref('OpsLawFactForm'), ['403', '404'],
                ['params' => [$qp('key', 'مفتاحُ حقيقةٍ جديدة'), $qp('fact', 'أو معرّفُ صفٍّ مكتوب'), $qp('do', implode(' · ', array_keys(FactForm::DOES))), $qp('what', 'لِما ليس له: مفتاحُه'), $qp('source', 'وحدة:معرّف')]]),
            'mobile.ops.law.fact.save' => $op('كتابةُ حقيقةٍ أو تغييرُها أو تصحيحُها أو إنهاؤها أو سحبُها أو التحقُّقُ منها (Idempotency). لا يُعدَّل صفٌّ مكانَه', $said, ['403', '404', '409', '422'],
                $writes(['do' => $do(...array_keys(FactForm::DOES)), 'key' => $sN, 'fact' => $sN, 'value' => ['type' => 'object', 'additionalProperties' => $sN], 'from' => $sN, 'to' => $sN, 'source' => $sN, 'note' => $sN, 'last_day' => $sN, 'reason' => $sN], ['do'])),
            'mobile.ops.law.case' => $op('ما فوق حقول القضية: مواعيدُها، وما يتبعها، وكلفتُها. والمبلغُ المربوطُ بمستندٍ يُقرأ منه', $ref('OpsLawCase'), ['403', '404']),
            'mobile.ops.law.case.cost' => $op('سطرُ كلفةٍ (Idempotency): مستندٌ قائم، أو مبلغٌ دُفع بلا مستند. و`replaces` سطرٌ وصل مستندُه', $said, ['403', '404', '409', '422'],
                $writes(['do' => $do('add', 'remove'), 'kind' => $sN, 'document' => $sN, 'amount' => $sN, 'currency' => $sN, 'spent_on' => $sN, 'note' => $sN, 'replaces' => $sN, 'apart' => $sN + ['description' => '1 بعد أن يُقال إن مثلَه مكتوب'], 'line' => $sN, 'reason' => $sN], ['do'])),
            'mobile.ops.law.minute' => $op('ما ينقص المحضرَ ليُعتمد، ومن ينتظر، ومن اعتمده، وقسمةُ أرباحه وما كُتب أنه دُفع', $ref('OpsLawMinute'), ['403', '404']),
            'mobile.ops.law.minute.act' => $op("طلبُ الاعتماد أو الإلغاء وحسمُهما، وما دُفع من الأرباح (Idempotency). لا يدفع شيئاً ولا يرحّل قيداً. و`approve` و`whose` بعد تأكيد الهوية: {$asks}", $said, ['403', '404', '409', '422', '428'],
                $writes(['do' => $do('ask', 'cancel', 'approve', 'reject', 'pay', 'unpay', 'whose'), 'seen' => $sN, 'asked' => $sN, 'note' => $sN, 'reason' => $sN, 'owner' => $sN, 'document' => $sN, 'amount' => $sN, 'paid_on' => $sN, 'reference' => $sN, 'line' => $sN, 'to' => $sN + ['description' => 'مع `whose`: معرّفُ مالكٍ من `owners`، أو `none` لمن ليس منهم']], ['do'])),
            'mobile.ops.law.letter' => $op('من ينتظر من في المراسلة، وما رُدَّ به، وما يُقترح من ملفّها', $ref('OpsLawLetter'), ['403', '404'], ['params' => [$qp('paper', 'معرّفٌ من `papers`: يُقرأ ويُقترح منه')]]),
            'mobile.ops.law.paper' => $op('السريةُ المهنيةُ لوثيقةٍ أو مرفق، لحامل إذنها وحدَه. `of` = document · attachment', $ref('OpsLawPaper'), ['403', '404']),
            'mobile.ops.law.paper.act' => $op("وضعُ السرية المهنية أو رفعُها بسببه (Idempotency). والرفعُ بعد تأكيد الهوية: {$asks}", $said, ['403', '404', '409', '422', '428'], $writes(['do' => $do('mark', 'lift'), 'reason' => $s, 'case' => $sN], ['do', 'reason'])),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: \Closure, 6: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x]];
    }
}
