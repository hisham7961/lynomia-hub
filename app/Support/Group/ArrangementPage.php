<?php

namespace App\Support\Group;

use App\Models\Group\Arrangement;
use App\Models\Group\IntercompanyContact;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

/** ما تعرضه شاشةُ اتفاقات الشركات بينها لشركةٍ واحدةٍ يختارها القارئ */
final class ArrangementPage
{
    /** @param list<string> $mine @return array<string, mixed> */
    public static function of(User $u, array $mine, string $company, string $from, string $to, string $words): array
    {
        $names = Groups::names($u, $mine);
        if (! isset($names[$company])) {
            $first = Arrangements::query($mine)->whereNull('withdrawn_at')->orderByDesc('starts_on')->orderBy('id')->value('provider_id');
            $company = (string) ($first ?? $mine[0] ?? '');
        }
        $rows = $company === '' ? collect() : Arrangements::query($mine)->where(fn ($q) => $q->where('provider_id', $company)->orWhere('receiver_id', $company))->orderByDesc('starts_on')->orderBy('id')->limit(300)->get()->toBase();
        $no = Dealings::denied($u);
        $may = Arrangements::mayWrite($u, $mine);

        return ['names' => $names, 'company' => $company, 'from' => $from, 'to' => $to, 'words' => $words, 'mayWrite' => $may && count($mine) > 1, 'amounts' => Arrangements::seesAmount($u),
            'rows' => $rows->filter(fn (object $x) => $x instanceof Arrangement && $x->withdrawn_at === null)->values(), 'gone' => $rows->filter(fn (object $x) => $x instanceof Arrangement && $x->withdrawn_at !== null)->values(),
            'titles' => Papers::named($u, array_values(array_filter($rows->pluck('document_id')->all()))), 'papers' => $may && $mine !== [] ? Papers::options($u, $mine) : [],
            'no' => $no, 'books' => $no !== null || count($mine) < 2 ? null : Dealings::of($u, $company, $mine, $rows, $from, $to), 'contacts' => self::contacts($u, $mine, $company, $to, $words)];
    }

    public static function saysContacts(User $u): bool
    {
        return Dealings::denied($u) === null && hub_can($u, 'entries', 'e') && ! hub_needs_approval($u, 'entries', 'e') && MirrorScope::seesCustomers($u);
    }

    /** @param list<string> $mine @return array<string, mixed>|null */
    private static function contacts(User $u, array $mine, string $company, string $to, string $words): ?array
    {
        if (count($mine) < 2 || ! self::saysContacts($u)) return null;
        $sources = MirrorScope::areaSources(Books::AREA, $u, [$company]);
        if ($sources->isEmpty()) return null;

        return self::said($sources, array_values(array_diff($mine, [$company])), $to, $words);
    }

    /**
     * ما قيل في جهات اتصال دفترٍ واحد، وما يُسأل عنه، وما وُجد بالبحث.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Mirror\OdooCompany>  $sources
     * @param  list<string>  $others
     * @return array<string, mixed>
     */
    public static function said(\Illuminate\Support\Collection $sources, array $others, string $to, string $words): array
    {
        $said = IntercompanyContact::query()->whereNull('ended_at')->whereIn('connection_id', $sources->pluck('connection_id')->all())->whereIn('company_id', $others)->orderBy('partner_odoo_id')->orderBy('id')->get()->toBase();
        $partners = [];
        foreach ($said->groupBy('connection_id') as $connection => $rows) foreach (DB::table('odoo_partners')->where('connection_id', $connection)->whereIn('odoo_id', $rows->pluck('partner_odoo_id')->all())->orderBy('odoo_id')->get(['odoo_id', 'name']) as $p) $partners["$connection:{$p->odoo_id}"] = (string) $p->name;

        return ['said' => $said, 'partners' => $partners, 'questions' => Contacts::unsure($sources, Contacts::names($others), $to), 'found' => Contacts::search($sources, $words),
            'people' => User::withTrashed()->whereIn('id', $said->pluck('said_by')->all())->orderBy('id')->pluck('name', 'id')->all()];
    }
}
