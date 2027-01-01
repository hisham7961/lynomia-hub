<?php

namespace App\Support\Group;

use App\Models\Company;
use App\Models\Group\IntercompanyContact;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\Books\Ledger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/CrossBorder/IntercompanyMatching.php
 *
 * **أيُّ جهةِ اتصالٍ في أودو هي شركةٌ عندنا؟** يقوله إنسان. والاسمُ يُسأل به ولا يُحكم به: ما أشبه اسمَ شركةٍ ولم يُقل فيه شيءٌ
 * يبقى سؤالاً يوقف القوائم، فلا يمرّ بيعٌ بين شركتين كأنه لغريب. ويُستعمل للمجموعات ولاتفاقات الشركات بينها.
 */
final class Contacts
{
    public const AUDIT = 'جهةُ اتصالٍ هي شركةٌ عندنا';

    /**
     * جهاتُ كلِّ شركةٍ في كلِّ حسابِ أودو، ومعها فروعُها (ما كانت الجهةُ أصلَه التجاريّ).
     *
     * @param  list<string>  $companies
     * @return array<string, array<string, list<int>>> الشركةُ ⇒ حسابُ أودو ⇒ أرقامُ الجهات
     */
    public static function of(array $companies): array
    {
        $said = [];
        $rows = IntercompanyContact::query()->whereNull('ended_at')->where('is_it', true)->whereIn('company_id', $companies)->orderBy('company_id')->orderBy('connection_id')->orderBy('partner_odoo_id')->get();
        foreach ($rows as $r) $said[(string) $r->connection_id][(int) $r->partner_odoo_id][] = (string) $r->company_id;
        $out = array_fill_keys($companies, []);
        foreach ($said as $connection => $partners) {
            $under = [];
            foreach (array_chunk(array_keys($partners), 500) as $some) foreach (DB::table('odoo_partners')->where('connection_id', $connection)->whereIn('commercial_odoo_id', $some)->orderBy('odoo_id')->get(['odoo_id', 'commercial_odoo_id']) as $p) $under[(int) $p->commercial_odoo_id][] = (int) $p->odoo_id;
            foreach ($partners as $id => $of) foreach ($of as $c) $out[$c][$connection] = array_values(array_unique([...($out[$c][$connection] ?? []), $id, ...($under[$id] ?? [])]));
        }

        return $out;
    }

    /** جهاتٌ قيل إنها شركتان معاً @param array<string, array<string, list<int>>> $of @return list<list<string>> أزواجُ الشركات */
    public static function twice(array $of): array
    {
        $out = [];
        $ids = array_keys($of);
        foreach ($ids as $n => $a) foreach (array_slice($ids, $n + 1) as $b) foreach ($of[$a] as $connection => $some) if (array_intersect($some, $of[$b][$connection] ?? []) !== []) {
            $out[] = [$a, $b];
            break;
        }

        return $out;
    }

    /**
     * جهاتٌ لها سطورٌ في دفتر شركةٍ ويشبه اسمُها اسمَ شركةٍ أخرى، ولم يُقل فيها شيء.
     *
     * @param  Collection<int, OdooCompany>  $sources  شركاتُ أودو لدفترٍ واحد
     * @param  array<string, list<string>>  $names  الشركةُ ⇒ أسماؤها، بلا صاحبة الدفتر
     * @return list<array{connection: string, partner: int, name: string, company: string}>
     */
    public static function unsure(Collection $sources, array $names, string $to): array
    {
        $out = [];
        $names = array_map(fn (array $some) => array_map(Names::plain(...), $some), $names);
        foreach ($sources as $s) {
            $connection = (string) $s->connection_id;
            $ruled = [];
            foreach (IntercompanyContact::query()->whereNull('ended_at')->where('connection_id', $connection)->whereIn('company_id', array_keys($names))->orderBy('id')->get() as $r) $ruled["{$r->partner_odoo_id}:{$r->company_id}"] = true;
            $used = Ledger::posted($s)->where('l.entry_day', '<', Ledger::after($to))->whereNotNull('l.partner_odoo_id')->distinct()->select('l.partner_odoo_id');
            foreach (DB::table('odoo_partners')->where('connection_id', $connection)->whereIn('odoo_id', $used)->orderBy('odoo_id')->get(['odoo_id', 'name', 'commercial_odoo_id']) as $p) {
                $top = (int) ($p->commercial_odoo_id ?: $p->odoo_id);
                $plain = Names::plain((string) $p->name);
                foreach ($names as $c => $some) {
                    if (isset($ruled["{$p->odoo_id}:{$c}"]) || isset($ruled["{$top}:{$c}"])) continue;
                    foreach ($some as $n) if (Names::resembles($plain, $n)) {
                        $out["{$connection}:{$p->odoo_id}:{$c}"] = ['connection' => $connection, 'partner' => (int) $p->odoo_id, 'name' => (string) $p->name, 'company' => (string) $c];
                        break;
                    }
                }
            }
        }

        return array_values($out);
    }

    /** بحثٌ بالاسم في جهاتِ دفترِ شركةٍ واحدة @param Collection<int, OdooCompany> $sources @return list<array{connection: string, partner: int, name: string}> */
    public static function search(Collection $sources, string $words): array
    {
        $words = trim($words);
        if (mb_strlen($words) < 2) return [];
        $out = [];
        foreach ($sources->unique('connection_id') as $s) foreach (DB::table('odoo_partners')->where('connection_id', $s->connection_id)->where('name', 'like', '%' . addcslashes($words, '%_\\') . '%')->orderBy('name')->orderBy('odoo_id')->limit(20)->get(['odoo_id', 'name']) as $p) $out[] = ['connection' => (string) $s->connection_id, 'partner' => (int) $p->odoo_id, 'name' => (string) $p->name];

        return $out;
    }

    /** أسماءُ الشركات كلُّها: في Hub، وفي كيانها القانونيّ، وفي أودو @param list<string> $companies @return array<string, list<string>> */
    public static function names(array $companies): array
    {
        $out = array_fill_keys($companies, []);
        foreach (Company::query()->whereIn('id', $companies)->orderBy('id')->get(['id', 'name_ar', 'name_en']) as $c) array_push($out[(string) $c->id], (string) $c->name_ar, (string) $c->name_en);
        foreach (OdooCompany::query()->whereIn('company_id', $companies)->whereNull('removed_at')->orderBy('id')->get(['company_id', 'name']) as $o) $out[(string) $o->company_id][] = (string) $o->name;
        $links = LegalEntityCompany::query()->whereIn('company_id', $companies)->where('state', 'verified')->orderBy('id')->pluck('legal_entity_id', 'company_id');
        $entities = LegalEntity::query()->whereIn('id', $links->values()->all())->orderBy('id')->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        foreach ($links as $c => $e) if (isset($entities[$e])) array_push($out[(string) $c], (string) $entities[$e]->name_ar, (string) $entities[$e]->name_en);

        return array_map(fn (array $n) => array_values(array_unique(array_filter($n, fn (string $x) => trim($x) !== ''))), $out);
    }

    /**
     * يقولها من يصل إلى الشركتين ويكتب القيود. الحكمُ على من يستدعيه، وهنا ما يصحّ من القول.
     *
     * @param  Collection<int, OdooCompany>  $sources  شركاتُ أودو لصاحبة الدفتر
     */
    public static function say(User $u, Collection $sources, string $connection, int $partner, string $company, bool $isIt, ?string $note): void
    {
        GroupDesk::must($sources->contains(fn (OdooCompany $s) => (string) $s->connection_id === $connection) && DB::table('odoo_partners')->where('connection_id', $connection)->where('odoo_id', $partner)->exists(), 'partner', 'لم تعد هذه الجهةُ في الدفتر.');
        DB::transaction(function () use ($u, $connection, $partner, $company, $isIt, $note) {
            Company::query()->whereKey($company)->lockForUpdate()->value('id');
            $was = IntercompanyContact::query()->whereNull('ended_at')->where('connection_id', $connection)->where('partner_odoo_id', $partner)->where('company_id', $company)->orderBy('id')->get();
            /** @var IntercompanyContact $w */
            foreach ($was as $w) {
                if ($w->is_it === $isIt) throw ValidationException::withMessages(['partner' => 'قيل هذا من قبل.']);
                $w->update(['ended_by' => $u->id, 'ended_at' => now()]);
            }
            IntercompanyContact::query()->create(['connection_id' => $connection, 'partner_odoo_id' => $partner, 'company_id' => $company, 'is_it' => $isIt, 'note' => hub_fit(trim((string) $note), 300) ?: null, 'said_by' => $u->id]);
            hub_audit(self::AUDIT, 'companies', null, $isIt ? 'هي شركةٌ عندنا' : 'ليست شركةً عندنا', ['company_id' => $company, 'reason' => null, 'after' => ['partner' => $partner, 'company' => $company, 'is_it' => $isIt]]);
        }, 3);
    }
}
