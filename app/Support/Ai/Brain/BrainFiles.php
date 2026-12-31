<?php

namespace App\Support\Ai\Brain;

use App\Models\Attachment;
use App\Models\User;
use App\Support\Ai\Sources\ProjectSources;
use App\Support\Documents\DocumentPolicy;
use App\Support\Platform\SchemaCache;

/**
 * **نصوصُ الملفّات المرفقة في العقل الثاني** (C-044) — بدرجة «سرّيّ» دائماً، ومقطعُها باسم `file:<معرّف المرفق>`.
 *
 * مطفأةٌ افتراضاً (`brain.files`): نصُّ الملفّ يغادر إلى مزوّد التضمين. ولا يُفهرَس ملفٌّ مصابٌ ولا نوعٌ حسّاسٌ ولا ملفُّ سجلٍّ «سري»
 * ولا ما فات سريانُه. وعند البحث يُسأل عن الملفّ نفسِه: قاعدةُ وصوله، ثم سجلُّه كبقيّة المقاطع.
 */
final class BrainFiles
{
    public const PREFIX = 'file:';

    /** ما يُستخرج نصُّه في الجولة؛ والمقروءُ من قبلُ بلا ثمن */
    private const PER_RUN = 25;

    private int $read = 0;

    public static function on(): bool
    {
        return (string) setting('brain.files', '0') === '1' && SchemaCache::hasTable('attachment_texts');
    }

    /** @return array<string, list<Attachment>> معرّفُ السجلّ ⇒ ملفّاتُه */
    public static function of(string $module): array
    {
        $out = [];
        if (self::on()) {
            foreach (DocumentPolicy::outward(Attachment::query(), 'attachments')->where('module', $module)->where('record_id', '!=', null)
                ->where(fn ($w) => $w->whereNull('av_status')->orWhere('av_status', '!=', 'infected'))->orderBy('created_at')->orderBy('id')->get() as $a) {
                if ($a instanceof Attachment && self::open($a)) $out[(string) $a->record_id][] = $a;
            }
        }

        return $out;
    }

    private static function open(Attachment $a): bool
    {
        return ! ($a->expires_at && $a->expires_at->lt(today())) && ! hub_doc_sensitive((string) $a->module, $a->kind) && ! DocumentPolicy::parentRecordSecret($a)
            && ! ($a->field && hub_field_sensitive((string) $a->module, (string) $a->field));
    }

    /** نصُّ الملفّ. null = لم يُقرأ في هذه الجولة، فما فُهرس منه يبقى. و'' = لا نصَّ فيه */
    public function text(Attachment $a, bool $dry): ?string
    {
        return ProjectSources::textOf($a, ! $dry && $this->read < self::PER_RUN, $this->read);
    }

    /**
     * مقاطعُ الملفّات التي يفتحها هذا القارئُ الآن. والسجلُّ نفسُه يُفحص بعدها مع غيره.
     *
     * @param  list<array{module: string, record_id: string, field: string, score: float}>  $hits
     * @return list<array{module: string, record_id: string, field: string, score: float}>
     */
    public static function seen(User $u, string $module, array $hits): array
    {
        if ($hits === [] || ! self::on()) return [];
        $id = fn (array $h) => substr($h['field'], strlen(self::PREFIX));
        $files = DocumentPolicy::outward(Attachment::query(), 'attachments')->whereIn('id', array_values(array_unique(array_map($id, $hits))))->where('module', $module)
            ->where(fn ($w) => $w->whereNull('av_status')->orWhere('av_status', '!=', 'infected'))->orderBy('id')->get();
        $ok = [];
        foreach (DocumentPolicy::filterListable($u, $files) as $a) {
            $hidden = $a->field && hub_field_mode($u, $module, (string) $a->field) === 'hide';
            if (self::open($a) && ! $hidden) $ok[(string) $a->id] = (string) $a->record_id;
        }

        return array_values(array_filter($hits, fn (array $h) => ($ok[$id($h)] ?? null) === $h['record_id']));
    }
}
