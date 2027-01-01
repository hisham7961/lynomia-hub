<?php

namespace App\Support\Group;

use App\Models\AuditEntry;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupEntry;
use App\Models\Group\IntercompanyContact;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\Mirror\OdooCompany;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/RunDesk.php
 *
 * **من له يدٌ في قوائم**، فلا يكون معتمدَها: من كتب شيئاً يقوم في يومٍ من أيّامها، أو أزاله عنها. ولكلٍّ سببُه بكلامه.
 */
final class Hands
{
    public const WHY = [
        'entry' => 'كتبتَ قيداً من قيود هذه القوائم',
        'setup' => 'كتبتَ إعدادَ هذه القوائم أو وضعتَ حساباتٍ في بنودها',
        'withdrawn' => 'سحبتَ قيداً كان يدخل هذه القوائم',
        'contact' => 'ربطتَ جهةَ اتصالٍ في دفاترها بشركةٍ منها أو نفيتَها',
        'member' => 'كتبتَ عضويّةَ شركةٍ في هذه الفترة أو أنهيتَها',
        'share' => 'كتبتَ حصّةً من حصص شركاتها في هذه الفترة أو أنهيتَها',
        'rate' => 'سجّلتَ سعرَ صرفٍ تُرجمت به هذه الفترةُ أو صحّحتَه أو حذفتَه',
    ];

    /** ما يبدّل سعراً ولا يُكتب صاحبُه في صفِّه (`CurrencyRateController`) */
    private const CORRECTED = 'تصحيح سعر صرف';

    private const DELETED = 'حذف سعر صرف';

    /**
     * @param  array<string, mixed>  $content  القوائمُ كما بُنيت
     * @return array<string, string> الشخصُ ⇒ أوّلُ ما وُجد له من `WHY`
     */
    public static function of(CompanyGroup $g, array $content): array
    {
        ['from' => $from, 'to' => $to] = $content['period'];
        $starts = array_column($content['members'], 'from', 'company');
        $heads = array_column(array_filter($content['members'], fn (array $m) => $m['head']), 'company');
        $out = [];
        foreach ([
            'entry' => array_column($content['entries'], 'made_by'),
            'setup' => Setups::hands($g),
            'withdrawn' => self::withdrawn($g, array_keys($starts), $to),
            'contact' => self::contacts(array_keys($starts)),
            'member' => self::members($g, $from, $to),
            'share' => self::shares(array_diff_key($starts, array_flip($heads)), $to),
            'rate' => self::rates($content, $to),
        ] as $why => $who) foreach (array_filter($who) as $id) $out[(string) $id] ??= $why;

        return $out;
    }

    /** قيدٌ سُحب كان له أثرٌ فيها @param list<string> $companies @return list<?string> */
    private static function withdrawn(CompanyGroup $g, array $companies, string $to): array
    {
        $rows = GroupEntry::query()->where('group_id', $g->id)->whereNotNull('withdrawn_at')->whereDate('from_day', '<=', $to)->orderBy('id')->get()->toBase();

        return array_values($rows->filter(fn (object $e) => $e instanceof GroupEntry && array_intersect(Entries::about($e), $companies) !== [])->pluck('withdrawn_by')->all());
    }

    /** ما قيل في جهات دفاترها عن شركاتها، هي أو ليست هي @param list<string> $companies @return list<?string> */
    private static function contacts(array $companies): array
    {
        $books = OdooCompany::query()->whereIn('company_id', $companies)->whereNull('removed_at')->orderBy('id')->pluck('connection_id')->unique()->all();

        return array_values(IntercompanyContact::query()->whereNull('ended_at')->whereIn('company_id', $companies)->whereIn('connection_id', $books)->orderBy('id')->pluck('said_by')->all());
    }

    /** @return list<?string> */
    private static function members(CompanyGroup $g, string $from, string $to): array
    {
        $out = [];
        // وما انتهى ليلةَ أوّلها أخرجها منها
        foreach (CompanyGroupMember::query()->where('group_id', $g->id)->during(self::eve($from), $to)->orderBy('id')->get() as $m) {
            $in = $m->to() === null || $m->to() >= $from;
            if ($m->withdrawn_at !== null) $out[] = $in ? $m->getAttribute('withdrawn_by') : null;
            else array_push($out, $in ? $m->added_by : null, $m->to() !== null && $m->to() <= $to ? $m->getAttribute('ended_by') : null);
        }

        return $out;
    }

    /** حصصُ شركاتها من أوّل يومٍ لكلٍّ منها. وملّاكُ الأمِّ لا يدخلون نسبةً @param array<string, string> $starts @return list<?string> */
    private static function shares(array $starts, string $to): array
    {
        $links = LegalEntityCompany::query()->whereIn('company_id', array_keys($starts))->where('state', 'verified')->orderBy('id')->pluck('company_id', 'legal_entity_id')->all();
        $out = [];
        /** @var LegalEntityFact $f */
        foreach (LegalEntityFact::query()->whereIn('legal_entity_id', array_keys($links))->where('fact_key', 'shareholder')->where('provenance', '!=', LegalEntityFact::PROPOSED)->whereDate('effective_from', '<=', $to)->orderBy('id')->get() as $f) {
            $from = $starts[$links[$f->legal_entity_id]];
            $in = $f->to() === null || $f->to() >= $from;
            if ($f->withdrawn_at !== null) $out[] = $in ? $f->closed_by : null;
            else array_push($out, $in ? $f->created_by : null, $f->to() !== null && $f->to() >= self::eve($from) && $f->to() <= $to ? $f->closed_by : null);
        }

        return $out;
    }

    /** من سجّل سعراً حكم يوماً تُرجم به شيءٌ من الفترة، أو صحّحه، أو حذف سعراً من أيّامها @param array<string, mixed> $content @return list<?string> */
    private static function rates(array $content, string $to): array
    {
        $into = $content['currency'];
        $need = [];
        foreach ($content['members'] as $m) if (($m['currency'] ?? $into) !== $into) $need[$m['currency']] = min($need[$m['currency']] ?? $m['from'], $m['from']);
        if ($need === []) return [];
        $rows = DB::table('currency_rates')->whereDate('as_of', '>=', CarbonImmutable::parse(min($need), 'UTC')->subDays(CurrencyConverter::TOLERANCE_DAYS)->toDateString())->whereDate('as_of', '<=', $to)->orderBy('as_of')->orderBy('id')->get(['id', 'from_cur', 'to_cur', 'as_of', 'created_by', 'created_at', 'deleted_at']);
        $live = $gone = [];
        foreach ($rows as $r) {
            [$f, $t, $day] = [CurrencyCode::iso($r->from_cur), CurrencyCode::iso($r->to_cur), substr((string) $r->as_of, 0, 10)];
            if ($r->deleted_at === null) {
                // يومٌ سُجّل باسمين يحكمه المكتوبُ بالرمز (`HubExchangeRates`)
                if (! isset($live["$f>$t"][$day]) || ($r->from_cur === $f && $r->to_cur === $t)) $live["$f>$t"][$day] = $r;
            } elseif (($f === $into && $day >= ($need[$t] ?? '9')) || ($t === $into && $day >= ($need[$f] ?? '9'))) {
                $gone[(string) $r->id] = $r;
            }
        }
        $used = [];
        foreach ($need as $currency => $from) foreach (self::days($from, $to, $content['setup']['flow_rate'] === Setups::AVERAGE) as $day) {
            $r = self::ruling($live["{$currency}>{$into}"] ?? [], $day) ?? self::ruling($live["{$into}>{$currency}"] ?? [], $day);
            if ($r !== null) $used[(string) $r->id] = $r;
        }
        $out = array_column($used, 'created_by');
        foreach (array_chunk(array_keys($used + $gone), 500) as $ids) {
            foreach (AuditEntry::query()->where('module', 'fin')->whereIn('record_id', $ids)->whereIn('action', [self::CORRECTED, self::DELETED])->orderBy('id')->get(['id', 'user_id', 'action', 'record_id', 'created_at']) as $a) {
                $id = (string) $a->record_id;
                // سعرٌ حُذف ثم كُتب ثانيةً: ما قبل كتابته ليس له
                if (isset($gone[$id]) ? $a->action === self::DELETED : ($a->action === self::CORRECTED && (string) $a->created_at >= (string) $used[$id]->created_at)) $out[] = $a->user_id;
            }
        }

        return array_values($out);
    }

    /** الأيّامُ التي يُسأل عن سعرها: كلُّها للمتوسّط، وإلا فآخرُ كلِّ شهر @return list<string> */
    private static function days(string $from, string $to, bool $every): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse($from, 'UTC'); $d->toDateString() <= $to; $d = $d->addDay()) if ($every || $d->isLastOfMonth() || $d->toDateString() === $to) $out[] = $d->toDateString();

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

    private static function eve(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->subDay()->toDateString();
    }
}
