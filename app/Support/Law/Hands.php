<?php

namespace App\Support\Law;

use App\Models\Attachment;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Document;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Support\Platform\TwoPeople;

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

    /** من غيّر واحداً من هذه الأعمدة، من سجلّ التدقيق @param list<string> $cols @return list<string> */
    private static function changed(string $module, string $id, array $cols, ?\DateTimeInterface $since = null): array
    {
        return AuditEntry::where('module', $module)->where('record_id', $id)->whereNotNull('user_id')->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))->orderBy('id')->get(['id', 'user_id', 'before', 'after'])
            ->filter(fn (AuditEntry $a) => is_array($a->before) && is_array($a->after) && array_intersect($cols, array_keys($a->after)) !== [])
            ->pluck('user_id')->map('strval')->unique()->values()->all();
    }
}
