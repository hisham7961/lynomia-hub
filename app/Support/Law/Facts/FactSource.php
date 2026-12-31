<?php

namespace App\Support\Law\Facts;

use App\Models\Company;
use App\Models\GovernanceAct;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

/** مصدرُ الحقيقة: سجلٌّ في النظام يفتحه من له أن يفتحه، أو كلام. ومن لا يفتح السجلَّ يُقال له إن مصدراً حُجب */
final class FactSource
{
    /** ما يصلح مصدراً. والأولى منها وثائق */
    public const MODULES = ['files', 'compliance', 'contracts', 'acts', 'decisions', 'meetings'];

    public const PAPERS = ['files', 'compliance', 'contracts', 'acts'];

    /**
     * ما يُختار منه: سجلّاتُ شركات هذا الملفِّ التي يقرؤها الكاتب، والأحدثُ أولاً.
     *
     * @return array<string, array<string, string>> اسمُ الوحدة ⇒ `وحدة:معرّف` ⇒ العنوان
     */
    public static function options(User $u, LegalEntity|Company $of): array
    {
        $out = [];
        $ids = self::companies($of);
        foreach (self::MODULES as $m) {
            if (! ($q = self::readable($m, $u)) || ! self::titled($m, $u)) continue;
            $rows = self::within($q, $m, $ids)->orderByDesc('created_at')->orderBy('id')->limit(100)->pluck(hub_display_col($m), 'id');
            foreach ($rows as $id => $title) $out[(string) hub_mod($m)['label']]["$m:$id"] = hub_fit((string) $title, 90) ?? '';
        }

        return $out;
    }

    /** @return array{source_module: ?string, source_id: ?string} */
    public static function read(User $u, LegalEntity|Company $of, ?string $ref): array
    {
        if (blank($ref)) return ['source_module' => null, 'source_id' => null];
        [$m, $id] = explode(':', (string) $ref, 2) + [1 => ''];
        $q = in_array($m, self::MODULES, true) ? self::readable($m, $u) : null;
        if (! $q || ! self::within($q, $m, self::companies($of))->where('id', $id)->exists()) throw ValidationException::withMessages(['source' => 'اختر المصدرَ من القائمة.']);

        return ['source_module' => $m, 'source_id' => $id];
    }

    /**
     * ما يُقال عن مصدر كلِّ حقيقة، بقراءةٍ لكلِّ وحدة.
     *
     * @param  iterable<LegalEntityFact>  $facts
     * @return array<string, array{label: ?string, url: ?string, note: ?string, hidden: bool}>
     */
    public static function said(?User $u, iterable $facts): array
    {
        $by = $seen = $out = [];
        foreach ($facts as $f) if ($f->source_module !== null) $by[$f->source_module][] = (string) $f->source_id;
        foreach ($by as $m => $ids) {
            $q = in_array($m, self::MODULES, true) && self::titled($m, $u) ? hub_read($m, $u) : null;
            foreach (array_chunk(array_unique($ids), 500) as $some) foreach ($q ? (clone $q)->whereIn('id', $some)->pluck(hub_display_col($m), 'id') : [] as $id => $title) $seen["$m:$id"] = (string) $title;
        }
        foreach ($facts as $f) {
            $t = $f->source_module === null ? null : ($seen["{$f->source_module}:{$f->source_id}"] ?? null);
            $out[(string) $f->id] = ['label' => $t, 'url' => $t === null ? null : route('m.show', [$f->source_module, $f->source_id]),
                'note' => $f->source_note, 'hidden' => $f->source_module !== null && $t === null];
        }

        return $out;
    }

    /** شركاتُ هذا الملفّ. والمسودةُ التي لم تُربط لا شركةَ لها @return list<string> */
    private static function companies(LegalEntity|Company $of): array
    {
        return $of instanceof Company ? [(string) $of->id] : $of->links()->whereIn('state', ['proposed', 'verified'])->orderBy('id')->pluck('company_id')->map('strval')->all();
    }

    /** @param list<string> $companies */
    private static function within(Builder $q, string $module, array $companies): Builder
    {
        $col = hub_company_col($module);
        if ($module === GovernanceAct::MODULE) $q->where('status', GovernanceAct::APPROVED);   // مسودةٌ لا تُسند شيئاً

        return $col === null || $companies === [] ? $q : $q->where(fn ($w) => $w->whereIn($col, $companies)->orWhereNull($col));
    }

    /** والمحضرُ لمن يرى حالَه: وجودُه في القائمة يقول إنه معتمد */
    private static function readable(string $m, User $u): ?Builder
    {
        return $m === GovernanceAct::MODULE && hub_field_mode($u, $m, 'status') === 'hide' ? null : hub_read($m, $u);
    }

    private static function titled(string $module, ?User $u): bool
    {
        return hub_field_mode($u, $module, (string) (hub_mod($module)['display'] ?? 'name')) !== 'hide';
    }
}
