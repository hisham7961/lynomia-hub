<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Strategy\CapitalOption;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\GroupDesk;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Group/OptionDesk.php
 *
 * خيارٌ يكتبه من يعدّل أهدافَ الشركة، ويقرّر فيه شخصٌ آخر. لا يحرّك مالاً ولا يفتح ميزانية.
 */
final class CapitalDesk
{
    public const AUDIT = 'خيار رأس مال';

    public const ACTS = ['start' => 'نبدأ', 'grow' => 'نوسّع', 'keep' => 'نستمرّ', 'change' => 'نغيّر', 'stop' => 'نوقف'];

    public const BASES = ['verified' => 'أرقامٌ مؤكَّدة', 'quoted' => 'عرضُ سعر', 'estimated' => 'تقدير'];

    public const STATES = [CapitalOption::OPEN => 'مطروح', 'taken' => 'أُخذ به', 'declined' => 'لم يُؤخذ به', 'withdrawn' => 'سُحب', 'replaced' => 'كُتب غيرُه بدلَه'];

    /** سجلّاتُ الاستراتيجية القائمةُ التي يُربط بها */
    public const RECORDS = ['okrs' => 'هدف', 'ideas' => 'فكرة', 'projects' => 'مشروع'];

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('strategic_capital_options');
    }

    /** كاتبُ الخيار يكتب غيرَه بدلَه، فلا يقع قرارٌ على ما تبدّل: القديمُ يُغلق، وصلاتُه تنتقل @param array<string, mixed> $in */
    public static function rewrite(User $u, string $id, array $in): CapitalOption
    {
        abort_unless(CapitalTies::areReady(), 404);

        return DB::transaction(function () use ($u, $id, $in) {
            CapitalOption::query()->whereKey($id)->lockForUpdate()->value('id');
            $o = CapitalOption::query()->findOr($id, fn () => abort(404));
            SectionAccess::demandWrite(SectionAccess::GROUP, $u, $o->company_id);
            abort_unless((string) $o->made_by === (string) $u->id, 403, 'يعدّله من كتبه');
            GroupDesk::must($o->state === CapitalOption::OPEN, 'title', 'قُرّر في هذا الخيار من قبل.');
            $new = self::write($u, $o->company_id, $in, $id);
            $o->update(['state' => 'replaced', 'closed_by' => $u->id, 'closed_at' => now()]);
            CapitalTies::move($id, (string) $new->id, $u);
            self::log($o, self::STATES['replaced']);

            return $new;
        }, 3);
    }

    /** @param array<string, mixed> $in */
    public static function write(User $u, string $company, array $in, ?string $replaces = null): CapitalOption
    {
        SectionAccess::demandWrite(SectionAccess::GROUP, $u, $company);
        abort_unless(PlanAccess::seesMoney($u), 403, 'مبالغُ الخطط محجوبةٌ عن دورك');
        [$act, $basis] = [(string) ($in['act'] ?? ''), (string) ($in['basis'] ?? '')];
        GroupDesk::must(isset(self::ACTS[$act]), 'act', 'اختر ما تريدون فعلَه.');
        GroupDesk::must(isset(self::BASES[$basis]), 'basis', 'اختر مدى الثقة بالأرقام.');
        $title = GroupDesk::text($in['title'] ?? null, 'title', 'اكتب الخيارَ في سطر.', 200);
        $source = GroupDesk::text($in['source'] ?? null, 'source', 'اكتب من أين جاءت الأرقام.', 500);
        $what = trim((string) ($in['what'] ?? ''));
        GroupDesk::must(mb_strlen($what) <= 1000, 'what', 'النصُّ أطولُ من 1000 حرف.');
        $currency = CurrencyCode::iso((string) ($in['currency'] ?? ''));
        GroupDesk::must($currency !== null, 'currency', 'اكتب رمزَ العملة، مثل KWD.');
        GroupDesk::must(! blank($in['need'] ?? null), 'need', 'اكتب كم يلزم. واكتب 0 إن لم يلزم شيء.');
        $decimals = CurrencyCode::decimals($currency);
        $need = (string) Entries::amount($in['need'], $decimals, 'need');
        $back = blank($in['yearly_return'] ?? null) ? null : (string) Entries::amount($in['yearly_return'], $decimals, 'yearly_return');
        [$module, $record] = explode(':', (string) ($in['on'] ?? ''), 2) + [1 => ''];
        if ($module !== '') GroupDesk::must(isset(self::records($u, $company)["$module:$record"]), 'on', 'اختر السجلَّ من القائمة.');

        return DB::transaction(function () use ($u, $company, $act, $title, $what, $currency, $need, $back, $basis, $source, $module, $record, $replaces) {
            $o = CapitalOption::query()->create(['company_id' => $company, 'act' => $act, 'title' => $title, 'what' => $what ?: null, 'currency' => $currency, 'need' => $need, 'yearly_return' => $back, 'basis' => $basis, 'source' => $source,
                'module' => $module ?: null, 'record_id' => $module === '' ? null : $record, 'state' => CapitalOption::OPEN, 'made_by' => $u->id] + ($replaces === null ? [] : ['replaces' => $replaces]));
            self::log($o, 'كُتب');

            return $o;
        });
    }

    /** لماذا لا يقرّر هذا الحسابُ فيه؟ */
    public static function whyNotDecide(User $u, CapitalOption $o): ?string
    {
        if (! TwoPeople::isPerson($u) || ! (hub_is_owner($u) || hub_approver($u)) || ! SectionAccess::mayWrite(SectionAccess::GROUP, $u, $o->company_id) || ! PlanAccess::seesMoney($u)) return 'القرارُ لمن له الاعتمادُ في هذه الشركة ويرى مبالغَ خططها';
        if ((string) $o->made_by === (string) $u->id) return 'من كتب الخيارَ لا يقرّر فيه، ولو كان المالك';

        return ($one = TwoPeople::samePerson($u, [(string) $o->made_by])) === null ? null : ApprovalWords::of($one);
    }

    /** @param 'taken'|'declined'|'withdrawn' $to  و`$seen` بصمةُ الصلات التي كانت أمام من قرّر */
    public static function close(User $u, string $id, string $to, mixed $reason, string $seen = ''): CapitalOption
    {
        abort_unless(in_array($to, ['taken', 'declined', 'withdrawn'], true), 404);
        $why = GroupDesk::text($reason, 'reason', 'اكتب السبب.', 500);

        return DB::transaction(function () use ($u, $id, $to, $why, $seen) {
            // ومعه ما يرتبط به: قراران معاً في بديلين لا يمرّان معاً
            CapitalOption::query()->whereIn('id', CapitalTies::around($id))->orderBy('id')->lockForUpdate()->pluck('id');
            $o = CapitalOption::query()->findOr($id, fn () => abort(404));
            SectionAccess::demandWrite(SectionAccess::GROUP, $u, $o->company_id);
            GroupDesk::must($o->state === CapitalOption::OPEN, 'reason', 'قُرّر في هذا الخيار من قبل.');
            $no = $to === 'withdrawn' ? ((string) $o->made_by === (string) $u->id ? null : 'يسحبه من كتبه') : self::whyNotDecide($u, $o);
            abort_if($no !== null, 403, (string) $no);
            GroupDesk::must($to === 'withdrawn' || hash_equals(CapitalTies::print($o, CapitalTies::of(SectionAccess::companyIds(SectionAccess::GROUP, $u))), $seen), 'reason', 'تغيّر ما يرتبط بهذا الخيار بعد أن فتحت الصفحة. اقرأه ثم قرّر.');
            $o->update(['state' => $to, 'closed_by' => $u->id, 'closed_at' => now(), 'close_reason' => $why]);
            self::log($o, self::STATES[$to]);

            return $o;
        }, 3);
    }

    /** سجلّاتُ الشركة التي يقرؤها، بـ«الوحدة:المعرّف» @return array<string, string> */
    public static function records(User $u, string $company): array
    {
        $out = [];
        foreach (self::RECORDS as $m => $label) {
            $q = hub_field_mode($u, $m, (string) hub_mod($m)['display']) === 'hide' ? null : hub_read($m, $u);
            if ($q !== null) foreach (ModuleTenancy::within($q, $m, [$company])->orderByDesc('created_at')->orderBy('id')->limit(60)->pluck(hub_display_col($m), 'id') as $id => $name) $out["$m:$id"] = $label . ': ' . hub_fit((string) $name, 80);
        }

        return $out;
    }

    private static function log(CapitalOption $o, string $did): void
    {
        hub_audit(self::AUDIT, 'okrs', null, $did, ['company_id' => $o->company_id, 'reason' => null, 'after' => ['option' => (string) $o->id]]);
    }
}
