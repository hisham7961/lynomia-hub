<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;

/**
 * **أداةُ قراءةٍ لـ«اسأل Hub»** — صنفٌ واحدٌ وسطرٌ في `AskToolRegistry::BUILT_IN`.
 *
 * تقرأ ولا تكتب، ولا تنادي نموذجاً ولا شبكة. والأذونُ تُعاد من `AskToolRegistry` عند كلِّ نداء،
 * والأداةُ فوقها تنطّق استعلامَها بصاحبِ الجلسة.
 */
interface AskTool
{
    /** `hub_…` — ٣٢ محرفاً على الأكثر (عرضُ عمودِ الدفتر) */
    public function key(): string;

    /** وحداتٌ تلزم رؤيتُها **كلُّها** @return list<string> */
    public function modules(): array;

    /**
     * الوصفُ والوسائط، أو `null` إن لم تكن متاحةً لهذا القارئ — فلا يعرف النموذجُ بوجودها.
     * الأنواعُ: `string` (ومعها `enum`) · `integer` · `boolean`.
     *
     * @param  array<string, array{label:string, fields:list<string>, searchable:bool}>  $catalog
     * @return array{description:string, properties:array<string, array<string, mixed>>, required?:list<string>}|null
     */
    public function schema(User $u, array $catalog): ?array;

    /** سببُ رفضِ الوسائطِ أو `null` — بعد أن رفض السجلُّ المجهولَ والناقصَ وفاسدَ النوع */
    public function check(array $args): ?string;

    public function run(User $u, array $args): AskToolResult;

    /** أيبقى لهذا القارئِ حقٌّ في جوابٍ محفوظٍ بُني على هذه القراءة؟ @param array<string, mixed> $seen ما أعادته في `AskToolResult::$seen` */
    public function stillVisible(User $u, array $seen): bool;
}
