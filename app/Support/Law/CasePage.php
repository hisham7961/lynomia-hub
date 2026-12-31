<?php

namespace App\Support\Law;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Collection;

/** ما يُقرأ عن قضيةٍ فوق حقولها، وما يُعرض منها في ملفِّ الكيان. الشاشةُ والجوالُ يقرآن هنا */
final class CasePage
{
    /** ما يُكتب ليُعترض به على غيره */
    private const AGAINST = ['اعتراض', 'استئناف'];

    /** @return array<string, mixed> */
    public static function of(User $u, LegalCase $c): array
    {
        $sees = fn (string $f) => hub_field_mode($u, 'cases', $f) !== 'hide';
        $titles = $sees('aboutId') && $sees('title') ? hub_read('cases', $u)?->where(fn ($w) => $w->where('id', $c->about_id)->orWhere('about_id', $c->id))->orderBy('created_at')->orderBy('id')->pluck('title', 'id')->map('strval')->all() ?? [] : [];
        $may = CaseCosts::mayWrite($u);

        return ['open' => $sees('status') ? ! $c->hasEnded() : null, 'dates' => array_map(fn (array $d) => ['title' => $d['kind'], 'kind' => null, 'url' => null] + $d, LawDates::ofCase($u, $c)), 'reads' => $sees('status') && $sees('nextHearing') && $sees('stepBy'),
            'about' => array_intersect_key($titles, [(string) $c->about_id => 1]), 'contested' => array_diff_key($titles, [(string) $c->about_id => 1]),
            'loose' => $sees('aboutId') && $sees('kind') && in_array($c->kind, self::AGAINST, true) && blank($c->about_id),
            'costs' => CaseCosts::sees($u) ? CaseCosts::of($u, $c) : null, 'mayWrite' => $may, 'documents' => $may ? CaseCosts::documents($u, $c) : []];
    }

    /**
     * القضايا المفتوحةُ لشركاتِ كيان، كما يقرؤها هذا الحساب.
     *
     * @param  Collection<int, \App\Models\Company>  $companies
     * @return ?array{rows: list<array<string, mixed>>, open: int, closed: int, dates: list<array<string, mixed>>} null لمن لا يقرأ القضايا، أو حُجبت عنه حالُها: لا يُقال له ما المفتوحُ منها
     */
    public static function ofCompanies(User $u, Collection $companies): ?array
    {
        $q = hub_read('cases', $u)?->whereIn('company_id', $companies->pluck('id')->all());
        $hide = fn (string $f) => hub_field_mode($u, 'cases', $f) === 'hide';
        if (! $q || $hide('status')) return null;
        $open = (clone $q)->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', LegalCase::ENDED))->orderByDesc('created_at')->orderBy('id')->get();
        $say = fn (object $r) => ['id' => (string) $r->id, 'title' => $hide('title') ? LawDates::UNNAMED : (string) $r->title, 'status' => $r->status, 'url' => route('m.show', ['cases', $r->id]),
            'about' => implode('، ', array_filter([$hide('kind') ? null : $r->kind, $hide('stance') ? null : $r->stance, $hide('opponent') || blank($r->opponent) ? null : 'مع ' . $r->opponent]))];

        return ['rows' => $open->map($say)->all(), 'open' => $open->count(), 'closed' => $q->count() - $open->count(), 'dates' => $open->flatMap(fn (object $r) => LawDates::ofCase($u, $r))->all()];
    }
}
