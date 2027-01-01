<?php

namespace App\Support\Group;

use App\Http\Controllers\Web\OdooSourceController;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupEntry;
use App\Models\Group\IntercompanyContact;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\Mirror\OdooCompany;
use App\Support\Law\EntityDesk;
use App\Support\Law\Hands as Written;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/RunDesk.php
 *
 * **من له يدٌ في قوائم**، فلا يكون معتمدَها. القيدُ يُعدّ متى مسّ أرقامَها. وما سواه ممّا تقرؤه (`READS`) يُعدّ إن مسّها وكان يومُه (دخولٌ أو خروجٌ أو
 * سعر) من أيّامها، أو كُتب من أوّل يومٍ فيها فصاعداً ولو بتاريخٍ أقدم. وما كُتب وسرى قبلها لا يُعدّ: من أنشأ المجموعةَ قديماً يعتمد.
 */
final class Hands
{
    /** المفتاحُ ⇒ ما يُقال له، وما يُقال عنه */
    public const WHY = [
        'prepared' => ['أعددتَ هذه القوائم', 'أعدّها'],
        'entry' => ['كتبتَ قيداً من قيود هذه القوائم', 'كتب قيداً من قيودها'],
        'setup' => ['كتبتَ إعدادَ هذه القوائم أو وضعتَ حساباتٍ في بنودها', 'كتب إعدادَها أو وضع حساباتٍ في بنودها'],
        'withdrawn' => ['سحبتَ قيداً كان يدخل هذه القوائم', 'سحب قيداً كان يدخلها'],
        'contact' => ['ربطتَ جهةَ اتصالٍ في دفاترها بشركةٍ منها أو نفيتَها', 'ربط جهةَ اتصالٍ في دفاترها بشركةٍ منها أو نفاها'],
        'member' => ['كتبتَ عضويّةَ شركةٍ فيها', 'كتب عضويّةَ شركةٍ فيها'],
        'left' => ['أنهيتَ عضويّةَ شركةٍ كانت تدخلها أو سحبتَها', 'أنهى عضويّةَ شركةٍ كانت تدخلها أو سحبها'],
        'share' => ['كتبتَ حصّةً من حصص شركاتها أو أنهيتَها', 'كتب حصّةً من حصص شركاتها أو أنهاها'],
        'link' => ['ربطتَ شركةً منها بكيانها القانونيّ أو أنهيتَ ربطَها', 'ربط شركةً منها بكيانها القانونيّ أو أنهى ربطَها'],
        'source' => ['ربطتَ بشركةٍ منها شركةً من أودو أو فككتَها', 'ربط بشركةٍ منها شركةً من أودو أو فكّها'],
        'name' => ['غيّرتَ اسمَ شركةٍ منها أو اسمَ كيانها، وبه تُعرف جهاتُها في الدفاتر', 'غيّر اسمَ شركةٍ منها أو اسمَ كيانها، وبه تُعرف جهاتُها في الدفاتر'],
        'rate' => ['سجّلتَ سعرَ صرفٍ تُرجمت به أو صحّحتَه أو حذفتَه', 'سجّل سعرَ صرفٍ تُرجمت به أو صحّحه أو حذفه'],
    ];

    /**
     * **كلُّ جدولٍ تقرؤه القوائم** ⇒ ما يُعدّ به من كتب فيه (من `WHY`)، أو لماذا لا يُعدّ. وما لم يُذكر هنا يُسقط `HandsTest`.
     */
    public const READS = [
        'company_group_members' => ['member', 'left'], 'company_group_setups' => ['setup'], 'company_group_entries' => ['entry', 'withdrawn'], 'intercompany_contacts' => ['contact'],
        'legal_entity_companies' => ['link'], 'legal_entity_facts' => ['share'], 'legal_entities' => ['name'], 'companies' => ['name'], 'odoo_companies' => ['source'], 'currency_rates' => ['rate'],
        'odoo_ledger_lines' => 'يكتبه الاستيرادُ من أودو وحدَه، ولا بابَ لإنسانٍ هنا',
        'odoo_accounts' => 'يكتبه الاستيرادُ من أودو وحدَه، وبندُ الحساب في الإعداد',
        'odoo_partners' => 'يكتبه الاستيرادُ من أودو وحدَه، وما يُقال في الجهة في جدولها',
        'odoo_connections' => 'عنوانُ أودو ومفتاحُه. ومن نقله إلى غيره سقط ربطُ شركاته، فيُعدّ من يعيد الربط',
        'odoo_sync_cursors' => 'أين وصل الاستيراد: يوقف القوائمَ ولا يغيّر رقماً',
        'odoo_sync_rejects' => 'ما لم يُحفظ من الاستيراد: يوقف القوائمَ ولا يغيّر رقماً',
        'books_closings' => 'إقفالُ الدفتر بشخصين من بابه: يفتح القوائمَ أو يوقفها ولا يغيّر رقماً',
        'company_groups' => 'اسمُ المجموعة وأرشفتُها، ولا رقمَ منهما',
        'settings' => 'يُسأل أالقدرةُ متاحةٌ في هذا التثبيت: يفتح القوائمَ أو يوقفها ولا يغيّر رقماً',
        'company_features' => 'تفعيلُ القدرة للمالك: يفتح القوائمَ أو يوقفها ولا يغيّر رقماً',
    ];

    /** ما يُقال على شاشات الحصص والعضويّة والأسعار قبل الكتابة */
    public const BEFORE = 'من يغيّر هذا لا يعتمد قوائمَ المجموعة للفترات التي يمسّها.';

    /** ما يبدّل سعراً ولا يُكتب صاحبُه في صفِّه (`CurrencyRateController`) */
    private const CORRECTED = 'تصحيح سعر صرف';

    private const DELETED = 'حذف سعر صرف';

    private readonly string $from;

    private readonly string $to;

    /** @param array<string, mixed> $content القوائمُ كما بُنيت */
    private function __construct(private readonly CompanyGroup $group, private readonly array $content)
    {
        ['from' => $this->from, 'to' => $this->to] = $content['period'];
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, list<string>> الشخصُ ⇒ كلُّ ما له فيها من `WHY`
     */
    public static function of(CompanyGroup $g, array $content): array
    {
        $me = new self($g, $content);
        $starts = array_column($content['members'], 'from', 'company');
        $heads = array_column(array_filter($content['members'], fn (array $m) => $m['head']), 'company');
        [$wrote, $left] = $me->members();
        $out = [];
        foreach ([
            'entry' => array_column($content['entries'], 'made_by'),
            'setup' => Setups::hands($g, $me->from),
            'withdrawn' => $me->withdrawn(array_keys($starts)),
            'contact' => $me->contacts(array_keys($starts)),
            'member' => $wrote,
            'left' => $left,
            'share' => $me->shares(array_diff_key($starts, array_flip($heads))),
            'link' => $me->links(array_keys($starts)),
            'source' => $me->sources(array_keys($starts)),
            'name' => $me->names(array_keys($starts)),
            'rate' => $me->rates(),
        ] as $why => $who) foreach (array_unique(array_filter($who)) as $id) $out[(string) $id][] = $why;

        return $out;
    }

    /** أتُقال `BEFORE`؟ حيث فُعِّلت المجموعاتُ لشركة */
    public static function isTold(): bool
    {
        return Groups::areReady() && CompanyFeatures::onlyEnabled(Groups::FEATURE) !== [];
    }

    /** أيومُه من أيّامها، أو كُتب من أوّلها فصاعداً؟ */
    private function counts(?string $day, mixed $written): bool
    {
        return ($day !== null && $day >= $this->from && $day <= $this->to) || ($written !== null && substr((string) $written, 0, 10) >= $this->from);
    }

    /** قيدٌ سُحب كان له أثرٌ فيها @param list<string> $companies @return list<?string> */
    private function withdrawn(array $companies): array
    {
        $rows = GroupEntry::query()->where('group_id', $this->group->id)->whereNotNull('withdrawn_at')->whereDate('from_day', '<=', $this->to)->orderBy('id')->get()->toBase();

        return array_values($rows->filter(fn (object $e) => $e instanceof GroupEntry && array_intersect(Entries::about($e), $companies) !== [])->pluck('withdrawn_by')->all());
    }

    /** ما قيل في جهات دفاترها عن شركاتها، هي أو ليست هي. ولا يومَ له غيرُ يومِ قيل @param list<string> $companies @return list<?string> */
    private function contacts(array $companies): array
    {
        $books = OdooCompany::query()->whereIn('company_id', $companies)->whereNull('removed_at')->orderBy('id')->pluck('connection_id')->unique()->all();
        $rows = IntercompanyContact::query()->whereNull('ended_at')->whereIn('company_id', $companies)->whereIn('connection_id', $books)->orderBy('id')->get()->toBase();

        return array_values($rows->filter(fn (object $c) => $c instanceof IntercompanyContact && $this->counts(null, $c->getAttribute('created_at')))->pluck('said_by')->all());
    }

    /** @return array{0: list<?string>, 1: list<?string>} من كتب عضويّةً، ومن أنهاها أو سحبها */
    private function members(): array
    {
        $wrote = $left = [];
        /** @var CompanyGroupMember $m */
        foreach (CompanyGroupMember::query()->where('group_id', $this->group->id)->whereDate('from_day', '<=', $this->to)->orderBy('id')->get() as $m) {
            $in = $m->to() === null || $m->to() >= $this->from;
            if ($m->withdrawn_at !== null) {
                if ($in && $this->counts($m->from(), $m->withdrawn_at)) $left[] = $m->getAttribute('withdrawn_by');
                continue;
            }
            if ($in && $this->counts($m->from(), $m->getAttribute('created_at'))) $wrote[] = $m->added_by;
            if ($m->to() !== null && $m->to() <= $this->to && $this->counts($m->to(), $m->getAttribute('ended_at'))) $left[] = $m->getAttribute('ended_by');
        }

        return [$wrote, $left];
    }

    /** حصصُ شركاتها من أوّل يومٍ لكلٍّ منها. وملّاكُ الأمِّ لا يدخلون نسبةً @param array<string, string> $starts @return list<?string> */
    private function shares(array $starts): array
    {
        $links = LegalEntityCompany::query()->whereIn('company_id', array_keys($starts))->where('state', 'verified')->orderBy('id')->pluck('company_id', 'legal_entity_id')->all();
        $out = [];
        /** @var LegalEntityFact $f */
        foreach (LegalEntityFact::query()->whereIn('legal_entity_id', array_keys($links))->where('fact_key', 'shareholder')->where('provenance', '!=', LegalEntityFact::PROPOSED)->whereDate('effective_from', '<=', $this->to)->orderBy('id')->get() as $f) {
            $in = $f->to() === null || $f->to() >= $starts[$links[$f->legal_entity_id]];
            if ($f->withdrawn_at !== null) {
                if ($in && $this->counts($f->from(), $f->withdrawn_at)) $out[] = $f->closed_by;
                continue;
            }
            if ($in && $this->counts($f->from(), $f->getAttribute('created_at'))) $out[] = $f->created_by;
            // يومُ الإنهاء لا يُحفظ، فيُؤخذ آخرُ ما كُتب على الصفّ. وما تلته حصّةٌ يُعدّ بها
            if ($f->to() !== null && $f->to() <= $this->to && $this->counts($f->to(), $f->superseded_by_id === null && (string) $f->getAttribute('updated_at') !== (string) $f->getAttribute('created_at') ? $f->getAttribute('updated_at') : null)) $out[] = $f->closed_by;
        }

        return $out;
    }

    /** من اقترح ربطَ شركةٍ منها بكيانها ومن تحقّق منه ومن أنهاه: به يُعرف أيُّ سجلِّ ملّاكٍ سجلُّها. ولا يومَ له غيرُ يومِ كُتب @param list<string> $companies @return list<?string> */
    private function links(array $companies): array
    {
        $out = [];
        /** @var LegalEntityCompany $l */
        foreach (LegalEntityCompany::query()->whereIn('company_id', $companies)->whereNotNull('verified_at')->orderBy('id')->get() as $l) {
            if ($l->state === 'verified') {
                if ($this->counts(null, $l->created_at)) $out[] = $l->created_by;
                if ($this->counts(null, $l->verified_at)) $out[] = $l->verified_by;
            } elseif ($this->counts(null, $l->ended_at)) {
                $out[] = $l->ended_by;
            }
        }

        return $out;
    }

    /** من ربط شركةَ أودو بشركةٍ منها أو نقلها منها: دفترُها هو ما رُبط بها. والفكُّ لا يبقى إلا في التدقيق @param list<string> $companies @return list<?string> */
    private function sources(array $companies): array
    {
        $out = OdooCompany::query()->whereIn('company_id', $companies)->whereNull('removed_at')->whereNotNull('mapped_by')->where('mapped_at', '>=', $this->from)->orderBy('id')->pluck('mapped_by')->all();
        /** @var AuditEntry $a */
        foreach (AuditEntry::query()->where('module', 'companies')->where('action', OdooSourceController::AUDIT_LINK)->where('created_at', '>=', $this->from)->orderBy('id')->get(['id', 'user_id', 'before', 'after']) as $a) {
            if (array_intersect([$a->before['company_id'] ?? null, $a->after['company_id'] ?? null], $companies) !== []) $out[] = $a->user_id;
        }

        return array_values($out);
    }

    /** الاسمُ لا يُحسب به، لكنّ تبديلَه يُسكت سؤال «أهذه الجهةُ شركتُنا؟» (`Contacts::unsure`) @param list<string> $companies @return list<?string> */
    private function names(array $companies): array
    {
        $out = [];
        $since = CarbonImmutable::parse($this->from);
        foreach ($companies as $c) array_push($out, ...Written::changed(Company::MODULE, $c, ['name_ar', 'name_en'], $since));
        // أثرُ الكيان بلا رقمه: شركتُه، وما تغيّر منه بأسمائه
        /** @var AuditEntry $a */
        foreach (AuditEntry::query()->where('action', EntityDesk::AUDIT)->whereIn('company_id', $companies)->where('created_at', '>=', $this->from)->orderBy('id')->get(['id', 'user_id', 'name']) as $a) {
            foreach (['name_ar', 'name_en'] as $f) if (str_contains((string) $a->name, EntityDesk::SAYS[$f])) $out[] = $a->user_id;
        }

        return $out;
    }

    /** من سجّل سعراً تُرجمت به أو صحّحه، أو حذف سعراً كانت تُترجم به @return list<?string> */
    private function rates(): array
    {
        $into = (string) $this->content['currency'];
        $days = [];
        foreach ($this->content['members'] as $m) if (($m['currency'] ?? $into) !== $into) $days[$m['currency']] = ($days[$m['currency']] ?? []) + $this->days($m);
        if ($days === []) return [];
        $first = min(array_map(fn (array $d) => (string) min(array_keys($d)), $days));
        $rows = DB::table('currency_rates')->whereDate('as_of', '>=', CarbonImmutable::parse($first, 'UTC')->subDays(CurrencyConverter::TOLERANCE_DAYS)->toDateString())->whereDate('as_of', '<=', $this->to)->orderBy('as_of')->orderBy('id')->get(['id', 'from_cur', 'to_cur', 'as_of', 'created_by', 'created_at', 'deleted_at']);
        $live = $gone = [];
        foreach ($rows as $r) {
            [$f, $t, $day] = [CurrencyCode::iso($r->from_cur), CurrencyCode::iso($r->to_cur), substr((string) $r->as_of, 0, 10)];
            if ($r->deleted_at !== null) $gone[$f === $into ? (string) $t : ($t === $into ? (string) $f : '')][$day] = $r;
            // يومٌ سُجّل باسمين يحكمه المكتوبُ بالرمز (`HubExchangeRates`)
            elseif (! isset($live["$f>$t"][$day]) || ($r->from_cur === $f && $r->to_cur === $t)) $live["$f>$t"][$day] = $r;
        }
        $used = $lost = [];
        foreach ($days as $currency => $some) foreach (array_keys($some) as $day) {
            $r = self::ruling($live["{$currency}>{$into}"] ?? [], $day) ?? self::ruling($live["{$into}>{$currency}"] ?? [], $day);
            if ($r !== null) $used[(string) $r->id] = $r;
            $x = self::ruling($gone[$currency] ?? [], $day);
            if ($x !== null && ($r === null || (string) $x->as_of >= (string) $r->as_of)) $lost[(string) $x->id] = $x;   // كان يحكم ذلك اليوم
        }
        $out = [];
        foreach ($used as $r) if ($this->counts(substr((string) $r->as_of, 0, 10), $r->created_at)) $out[] = $r->created_by;
        foreach (array_chunk(array_keys($used + $lost), 500) as $ids) {
            foreach (AuditEntry::query()->where('module', 'fin')->whereIn('record_id', $ids)->whereIn('action', [self::CORRECTED, self::DELETED])->orderBy('id')->get(['id', 'user_id', 'action', 'record_id', 'created_at']) as $a) {
                $r = $used[$id = (string) $a->record_id] ?? $lost[$id];
                // سعرٌ حُذف ثم كُتب ثانيةً: ما قبل كتابته ليس له
                $its = isset($used[$id]) ? $a->action === self::CORRECTED && (string) $a->created_at >= (string) $r->created_at : $a->action === self::DELETED;
                if ($its && $this->counts(substr((string) $r->as_of, 0, 10), $a->created_at)) $out[] = $a->user_id;
            }
        }

        return $out;
    }

    /**
     * الأيّامُ التي قُرئ سعرُها لشركة: أشهرُ الفترة وما كُسب قبلها منذ دخولها، ويومُ الدخول إن اختير لحقوق الملكيّة، وآخرُ يوم.
     *
     * @param  array<string, mixed>  $m
     * @return array<string, true>
     */
    private function days(array $m): array
    {
        $joined = (string) (collect($this->content['inputs']['members'])->last(fn (array $x) => $x[0] === $m['company'] && $x[2] <= $this->to)[2] ?? $m['from']);
        $every = $this->content['setup']['flow_rate'] === Setups::AVERAGE;
        $out = [$this->to => true] + ($this->content['setup']['equity_rate'] === Setups::JOINED ? [$joined => true] : []);
        foreach (array_keys($m['rates']['months'] ?? []) as $month) {
            $first = CarbonImmutable::parse($month . '-01', 'UTC');
            $last = min($first->endOfMonth()->toDateString(), $this->to);
            for ($d = CarbonImmutable::parse($every ? max($first->toDateString(), $joined) : $last, 'UTC'); $d->toDateString() <= $last; $d = $d->addDay()) $out[$d->toDateString()] = true;
        }

        return $out;
    }

    /** @param array<string, object> $series بترتيب أيّامها */
    private static function ruling(array $series, string $day): ?object
    {
        $on = null;
        foreach (array_keys($series) as $x) {
            if ($x > $day) break;
            $on = $x;
        }

        return $on === null || CarbonImmutable::parse($on, 'UTC')->addDays(CurrencyConverter::TOLERANCE_DAYS)->toDateString() < $day ? null : $series[$on];
    }
}
