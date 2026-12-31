<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport as Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **سجلُّ الملفّات حين تعود نسخةٌ احتياطية**، مع الحقائق التي جاء بها ({@see \App\Support\Fabric\Keep\FactsReturn}) ولا يخالفها:
 *
 * - أُدخل بعد النسخة وعاد بعضُ ما غيّره إلى ما كان: لا يُقال إنه أُدخل كلُّه، ولا يُمنع رفعُه ثانيةً.
 * - واستُرجع بعدها وعادت حقائقُه: يعود «أُدخل»، ويُسمّى ليُسترجع ثانيةً من أراده.
 * - وما فُعل بعدها بملفٍّ لم يكن فيها منه حقيقةٌ يبقى كما هو هنا. ومعنى الأعمدة كذلك: ما أُلغي لا يعود يُقرأ به.
 *
 * وخادمٌ كتب ملفّاتٍ أخرى بالأرقام نفسِها يُفرغ جداولَه `FactsReturn`، فلا يبقى هنا ما يُقابَل.
 */
final class FilesReturn
{
    /** صفُّ كلِّ جدولٍ بمَ يُعرف غيرَ رقمه */
    public const WHO = [
        'connect_mappings' => ['company_id', 'shape', 'version'],
        'connect_imports' => ['company_id', 'connect_source_id', 'file_sha256', 'created_at'],
        'connect_import_rows' => ['connect_import_id', 'dataset', 'met_key', 'line'],
    ];

    private const CHUNK = 500;

    /** @var array<int, true> ملفّاتٌ يبقى ما هنا عنها */
    private array $asHere = [];

    /** @param  array<string, list<array<string, mixed>>>  $back  جداولُ النسخة */
    public function __construct(private readonly array $back) {}

    /**
     * قبل أن يُكتب شيء، وأرقامُ الصفوف هنا وفي النسخة لشيءٍ واحد.
     *
     * @param  array<string, true>  $returning  الحقائقُ التي تعود: المصدرُ|النوعُ|الرقم
     * @return list<string> ما يُقال لمن استعاد
     */
    public function begin(array $returning): array
    {
        if (! Schema::hasTable('connect_imports')) return [];

        $then = array_column($this->back['connect_imports'] ?? [], null, 'id');
        [$comesBack, $keys] = [[], []];
        foreach (DB::table('connect_imports')->select(['id', 'state', 'state_why', 'file_name', 'taken_key'])->lazyById(self::CHUNK) as $now) {
            $was = $then[$now->id] ?? null;
            if ($was === null || ! self::isTakenBackSince((string) $was['state'], $now)) {
                $this->asHere[(int) $now->id] = true;

                continue;
            }
            $comesBack[(int) $now->id] = (string) $now->file_name;
            if (($was['taken_key'] ?? null) !== null) $keys[] = $was['taken_key'];
        }

        $cut = $this->whatNoLongerStands($returning);
        // ملفٌّ استُرجع ثم أُدخل من جديد: مكانُه للذي في النسخة
        foreach (array_chunk($keys, self::CHUNK) as $some) $cut += DB::table('connect_imports')->whereIn('taken_key', $some)->whereNotIn('id', array_keys($comesBack))->pluck('file_name', 'id')->all();
        $cut = array_diff_key($cut, $comesBack);
        foreach (array_chunk(array_keys($cut), self::CHUNK) as $some) {
            DB::table('connect_imports')->whereIn('id', $some)->update(['state' => Import::STOPPED, 'state_why' => 'a_backup_came_back', 'taken_key' => null, 'turn' => DB::raw('turn + 1'), 'tries' => 0, 'busy_until' => null]);
        }

        return array_values(array_filter([
            $comesBack === [] ? null : 'ملفات المصادر: استُرجع بعد هذه النسخة وعاد معها: ' . self::named($comesBack) . '. استرجعه ثانيةً إن لم تُرده',
            $cut === [] ? null : 'ملفات المصادر: أُدخلت بعد هذه النسخة، وعاد بعضُ ما قالته إلى ما كان يومَها: ' . self::named($cut) . '. ارفعها ثانيةً ليكتمل ما فيها',
        ]));
    }

    /**
     * ما يُكتب من النسخة: ما ليس هنا، وما يعود إلى ما كان عليه فيها.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, array $rows): array
    {
        if ($table === 'connect_import_rows') return array_values(array_filter($rows, fn (array $one): bool => ! isset($this->asHere[$one['connect_import_id']])));
        if ($table === 'connect_imports') return array_values(array_filter($rows, fn (array $one): bool => ! isset($this->asHere[$one['id']])));

        $here = DB::table($table)->pluck('id')->flip();

        return array_values(array_filter($rows, static fn (array $one): bool => ! isset($here[$one['id']])));
    }

    /** أكان ما جاء به قائماً يومَ النسخة، ولم يعد؟ */
    private static function isTakenBackSince(string $was, object $now): bool
    {
        if ($was === Import::UNDOING) return true;

        return in_array($was, Import::HOLDS, true) && (in_array($now->state, [Import::UNDOING, Import::UNDONE], true) || $now->state_why === 'undoing_broke_off');
    }

    /**
     * أسطرٌ قيلت بعد النسخة عن حقيقةٍ تعود إلى ما كانت: لم يبقَ ما قالته، ورقمُ حالتها يصير لغيرها في القراءة التالية. فتذهب.
     *
     * @param  array<string, true>  $returning
     * @return array<int, string> الملفّاتُ القائمةُ التي نقصت بها
     */
    private function whatNoLongerStands(array $returning): array
    {
        if ($returning === []) return [];

        $then = array_flip(array_column($this->back['connect_import_rows'] ?? [], 'id'));
        $known = [];
        foreach ($this->back['fabric_records'] ?? [] as $one) $known["{$one['connect_source_id']}|{$one['dataset']}|{$one['key']}|{$one['revision']}"] = true;
        $gone = $of = [];
        foreach (DB::table('connect_import_rows')->whereNotNull('met_key')->select(['id', 'connect_import_id', 'connect_source_id', 'dataset', 'key', 'revision'])->lazyById(self::CHUNK) as $one) {
            $what = "{$one->connect_source_id}|{$one->dataset}|{$one->key}";
            if (isset($then[$one->id]) || ! isset($returning[$what]) || $one->revision === null || isset($known["{$what}|{$one->revision}"])) continue;
            $gone[] = (int) $one->id;
            $of[(int) $one->connect_import_id] = true;
        }
        foreach (array_chunk($gone, self::CHUNK) as $some) DB::table('connect_import_rows')->whereIn('id', $some)->delete();

        $named = [];
        foreach (array_chunk(array_keys($of), self::CHUNK) as $some) $named += DB::table('connect_imports')->whereIn('id', $some)->whereIn('state', Import::HOLDS)->pluck('file_name', 'id')->all();

        return $named;
    }

    /** @param  array<int, string>  $files */
    private static function named(array $files): string
    {
        ksort($files);

        return implode('، ', array_map(static fn (string $one): string => "«{$one}»", array_slice(array_values($files), 0, 10))) . (count($files) > 10 ? '، وغيرُها. العدد: ' . count($files) : '');
    }
}
