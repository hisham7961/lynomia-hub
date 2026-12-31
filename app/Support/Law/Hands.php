<?php

namespace App\Support\Law;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Document;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;

/**
 * من أعدّ ما يُعتمد أو يُتحقَّق منه، فلا يحسمه وحدَه. لا مَن طلبه فقط: من كتب هويّةَ الكيان أو غيّر هويّةَ الشركة بعد الاقتراح،
 * ومن رفع الورقةَ الموقعة أو بدّلها.
 */
final class Hands
{
    /** على الربط: من اقترحه، ومن كتب هويّةَ الكيان، ومن غيّر هويّةَ الشركة وهو ينتظر @return list<string> */
    public static function onLink(LegalEntityCompany $l): array
    {
        $e = LegalEntity::query()->find($l->legal_entity_id);

        return array_values(array_unique([...TwoPeople::authors($l), ...($e === null ? [] : TwoPeople::authors($e)),
            ...self::changed(Company::MODULE, (string) $l->company_id, LinkDesk::OF_COMPANY, $l->created_at)]));
    }

    /** على الورقة الموقعة: من أدخلها، ومن رفع ملفّاتِها، ومن بدّل ملفَّها أو رابطَها @return list<string> */
    public static function onPaper(Document $d): array
    {
        return array_values(array_unique([...TwoPeople::authors($d),
            ...Attachment::where('module', Document::MODULE)->where('record_id', $d->id)->whereNotNull('uploaded_by')->orderBy('id')->pluck('uploaded_by')->map('strval')->all(),
            ...self::changed(Document::MODULE, (string) $d->id, ['att_id', 'link'])]));
    }

    /**
     * ما يُقابَل في هذا الربط ولا يُعرف من كتبه: كُتب قبل أن يُحفظ كاتبُه، أو أعادته نسخةٌ احتياطيّة، أو غيّره عملٌ بلا شخص. يُقال لمن يتحقّق ولا يمنعه.
     *
     * @return list<'entity'|'company'>
     */
    public static function unknown(LegalEntityCompany $l): array
    {
        $e = LegalEntity::query()->find($l->legal_entity_id);
        $c = Company::withTrashed()->find($l->company_id);
        $out = $e !== null && ! EntityDesk::isKnown($e) ? ['entity'] : [];
        if ($c === null || $l->company_said === null) return $c === null ? $out : [...$out, 'company'];
        $said = $l->company_said;
        foreach (self::audits(Company::MODULE, (string) $c->id, LinkDesk::OF_COMPANY, $l->created_at) as $a) {
            if ($a->user_id !== null) $said = array_intersect_key($a->after, $said) + $said;
        }
        foreach (LinkDesk::identity($c) as $f => $now) if ((string) $now !== (string) ($said[$f] ?? '')) return [...$out, 'company'];

        return $out;
    }

    /** من غيّر واحداً من هذه الأعمدة: من سجلّ التدقيق، ومن طلب ما نُفّذ باعتماد غيره @param list<string> $cols @return list<string> */
    private static function changed(string $module, string $id, array $cols, ?\DateTimeInterface $since = null): array
    {
        $asked = Approval::where('mod', $module)->where('record_id', $id)->where('op', 'e')->where('status', 'معتمد')->when($since !== null, fn ($q) => $q->where('decided_at', '>=', $since))->orderBy('id')->get()
            // وما لم تُحفظ أعمدتُه، أو طابق المكتوبَ فلم يغيّر شيئاً: كلُّ ما في حمولته، فهو ما شهد به طالبُه
            ->filter(fn (Approval $p) => array_intersect($cols, (array) (($p->meta['wrote'] ?? null) ?: array_map(fn (array $f) => $f['col'], array_filter(hub_mod($module)['fields'], fn (array $f) => array_key_exists($f['key'], (array) $p->payload))))) !== [])
            ->flatMap(fn (Approval $p) => TwoPeople::authors($p));

        return self::audits($module, $id, $cols, $since)->pluck('user_id')->filter()->map('strval')->concat($asked)->unique()->values()->all();
    }

    /** @param list<string> $cols @return Collection<int, AuditEntry> */
    private static function audits(string $module, string $id, array $cols, ?\DateTimeInterface $since): Collection
    {
        return AuditEntry::where('module', $module)->where('record_id', $id)->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))->orderBy('id')->get(['id', 'user_id', 'before', 'after'])
            ->filter(fn (AuditEntry $a) => is_array($a->before) && is_array($a->after) && array_intersect($cols, array_keys($a->after)) !== [])->values()->toBase();
    }
}
