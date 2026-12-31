<?php

namespace App\Support\Fabric\Keep;

use App\Support\Connect\Files\FilesReturn;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **حقائقُ المصادر حين تعود نسخةٌ احتياطية.** جداولُها يشير بعضُها إلى بعضٍ بأرقام صفوفها، فلا يُخلي صفٌّ منها مكانَه وحدَه:
 *
 * - شيءٌ في النسخة يعود كما كان يومَها: ما قيل عنه بعدها، وتوابعُه، وما رُبط به وقُورن، يذهب. يعيده مصدرُه في القراءة التالية،
 *   وما قرّره شخصٌ بعدها لا يعود فيُقال عددُه.
 * - وشيءٌ لم تعرفه النسخةُ يبقى.
 * - ومن نُسي بعدها يبقى منسيّاً حيث يُعرف: صفٌّ هنا بلا صاحبه وهو في النسخة به. وحيث لا يُعرف يُطلب أن يُعاد نسيانُه.
 * - وخادمٌ كتب حقائقَ أخرى بالأرقام نفسِها: يحلّ محلَّها ما في النسخة كلُّه.
 * - وسجلُّ الملفّات التي دخلت منها يعود معها ({@see FilesReturn}).
 */
final class FactsReturn
{
    /** صفُّ كلِّ جدولٍ بمَ يُعرف غيرَ رقمه */
    private const WHO = [
        'fabric_records' => ['connect_source_id', 'dataset', 'key', 'revision'],
        'fabric_entities' => ['company_id', 'kind', 'made_at'],
        'fabric_entity_links' => ['company_id', 'kind', 'origin', 'valid_from'],
        'fabric_entity_changes' => ['company_id', 'kind', 'made_at'],
        'fabric_authorities' => ['company_id', 'fact', 'version'],
        'fabric_authority_voices' => ['fabric_authority_id', 'connect_source_id'],
        'reconciliation_cases' => ['company_id', 'kind', 'connect_source_id', 'about', 'about_key', 'currency'],
        'reconciliation_steps' => ['reconciliation_case_id', 'made_at'],
        'fabric_conflicts' => ['connect_source_id', 'dataset', 'key', 'at'],
        'fabric_cleared' => ['company_id', 'dataset'],
        ...FilesReturn::WHO,
    ];

    private const CHUNK = 500;

    /** @var list<string> ما يُقال لمن استعاد */
    public array $notes = [];

    private bool $isBegun = false;

    /** @var array<string, array<string, list<string>>> الشركةُ ⇒ ما صار إليه من نُسي ⇒ بصماتُه في النسخة */
    private array $forgotten = [];

    private readonly FilesReturn $files;

    /**
     * @param  array<string, list<array<string, mixed>>>  $back  جداولُ النسخة
     * @param  bool  $isSame  أهو الخادمُ الذي أُخذت منه؟
     */
    public function __construct(private readonly array $back, private readonly bool $isSame)
    {
        $this->files = new FilesReturn($back);
    }

    /** أجدولٌ من هذه؟ مكانُه يُخلى هنا لا في `BackupRoom` */
    public static function holds(string $table): bool
    {
        return isset(self::WHO[$table]) || in_array($table, self::facts(), true) || array_key_exists($table, self::parts());
    }

    /**
     * ما يُكتب من صفوف الجدول.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function writes(string $table, array $rows): array
    {
        $this->begin();

        return isset(FilesReturn::WHO[$table]) ? $this->files->rows($table, $rows) : $rows;
    }

    /** مرّةً واحدة، قبل أن يُكتب منها شيء */
    private function begin(): void
    {
        if ($this->isBegun) return;
        $this->isBegun = true;
        if (! FactScope::isReady()) return;

        $this->whoWasForgotten();
        if (! $this->isNumberedAlike()) {
            foreach ([...array_keys(self::WHO), ...self::facts(), ...array_keys(self::parts())] as $table) if (Schema::hasTable($table)) DB::table($table)->delete();
            $this->notes[] = 'حقائق المصادر: ما كان منها على هذا الخادم مكتوبٌ بأرقام ما في النسخة وليس هو، فحلّ محلّه ما فيها كلُّه. يعود من مصادره في القراءة التالية، وما دخل بملفٍّ يُرفع ثانية';

            return;
        }
        $returning = [];
        foreach ($this->rows('fabric_records') as $one) $returning[$one['connect_source_id'] . '|' . $one['dataset'] . '|' . $one['key']] = true;
        $this->notes = [...$this->notes, ...$this->files->begin($returning)];
        $this->dropLaterFacts($returning);
        $lost = $this->dropLaterLinks() + $this->dropLaterCases();
        if ($lost > 0) $this->notes[] = "مراجعة المصادر: عاد ما في النسخة كما كان يومَها، فذهب ما قرّره أشخاصٌ فيه بعدها. راجِعه وأعد القرار. العدد: {$lost}";
    }

    /** بعد كتابة الجداول كلِّها */
    public function settle(): void
    {
        if (! $this->isBegun || ! FactScope::isReady()) return;
        // «ماذا يقول كلُّ مصدر» لا يُنسخ: يُعرف ممّا قاله
        foreach (DB::table('fabric_records')->distinct()->orderBy('connect_source_id')->orderBy('dataset')->get(['connect_source_id', 'dataset'])->chunk(self::CHUNK) as $some) {
            DB::table('fabric_turns')->insertOrIgnore($some->map(static fn (object $one): array => ['connect_source_id' => $one->connect_source_id, 'dataset' => $one->dataset, 'n' => 0])->values()->all());
        }
        $forget = app(Forget::class);
        foreach ($this->forgotten as $company => $whom) foreach ($whom as $instead => $digests) $forget->digests((string) $company, $digests, (string) $instead);
    }

    /** يُقرأ قبل الكتابة: بعدها لا يبقى هنا أثرٌ لمن نُسي */
    private function whoWasForgotten(): void
    {
        $persons = array_filter(array_column($this->rows('fabric_records'), 'person', 'id'), static fn (mixed $one): bool => is_string($one) && $one[0] !== 'x');
        $keys = array_column(array_filter($this->rows('fabric_entity_links'), static fn (array $one): bool => $one['kind'] === 'customer' && ($one['connect_source_id'] ?? null) !== null && $one['key'][0] !== 'x'), 'key', 'id');
        foreach ([['fabric_records', 'person', $persons], ['fabric_entity_links', 'key', $keys]] as [$table, $field, $was]) {
            if ($was === []) continue;
            $now = DB::table($table)->where($field, 'like', 'x%')->when($table === 'fabric_entity_links', static fn (Builder $q) => $q->where('kind', 'customer'))->select(['id', 'company_id', "{$field} as who"]);
            foreach ($now->lazyById(self::CHUNK) as $one) if (isset($was[$one->id])) $this->forgotten[$one->company_id][$one->who][$was[$one->id]] = $was[$one->id];
        }
        foreach ($this->forgotten as $company => $whom) $this->forgotten[$company] = array_map(array_values(...), $whom);

        if ($persons === [] && $keys === []) return;
        $here = array_sum(array_map(count(...), $this->forgotten));
        if (! $this->isSame) {
            $this->notes[] = 'حقائق المصادر: في النسخة بصماتُ أشخاص، ولا قائمةَ لمن نُسي بعدها. من طلب ذلك يُنسى ثانيةً من «قواعد المصادر»';

            return;
        }
        $then = array_flip(array_filter(array_column($this->rows('audits'), 'hash')));
        $later = DB::table('audits')->where('action', Forget::AUDIT_ACTION)->orderBy('id')->get(['hash', 'after'])
            ->filter(static fn (object $one): bool => ! isset($then[(string) $one->hash]) && (int) (((array) json_decode((string) $one->after, true))['rows'] ?? 0) > 0)->count();
        if ($later > $here) $this->notes[] = "حقائق المصادر: نُسي بعد هذه النسخة أشخاصٌ عددُهم {$later}، وعُرف هنا منهم {$here} فبقوا منسيّين. من بقي يُنسى ثانيةً من «قواعد المصادر»";
    }

    /** أرقامُ الصفوف هنا وفي النسخة لشيءٍ واحد؟ */
    private function isNumberedAlike(): bool
    {
        $who = self::WHO + array_fill_keys(self::facts(), ['connect_source_id', 'key']);
        foreach ($who as $table => $by) {
            if (! Schema::hasTable($table)) continue;
            foreach (array_chunk($this->rows($table), self::CHUNK) as $some) {
                $was = array_column($some, null, 'id');
                foreach (DB::table($table)->whereIn('id', array_keys($was))->get(['id', ...$by]) as $now) if (self::is($by, (array) $now) !== self::is($by, $was[$now->id])) return false;
            }
        }

        return true;
    }

    /** @param  array<string, true>  $returning */
    private function dropLaterFacts(array $returning): void
    {
        if ($returning === []) return;
        $returns = static fn (object $one, string $dataset): bool => isset($returning["{$one->connect_source_id}|{$dataset}|{$one->key}"]);

        $this->drop('fabric_records', ['connect_source_id', 'dataset', 'key'], static fn (object $one): bool => $returns($one, $one->dataset));
        $this->free('fabric_records');
        if (Schema::hasTable('fabric_conflicts')) $this->drop('fabric_conflicts', ['connect_source_id', 'dataset', 'key'], static fn (object $one): bool => $returns($one, $one->dataset));
        foreach (Datasets::all() as $set) {
            $gone = $this->drop($set->table(), ['connect_source_id', 'key'], static fn (object $one): bool => $returns($one, $set->key));
            $back = array_flip(array_column($this->rows($set->table()), 'id'));
            foreach ($set->children as $part) {
                foreach (array_chunk($gone, self::CHUNK) as $some) DB::table($part->table())->whereIn('parent_id', $some)->delete();
                $this->drop($part->table(), ['parent_id'], static fn (object $one): bool => isset($back[$one->parent_id]));
            }
        }
        if (Schema::hasTable('fabric_cleared')) $this->dropTwins('fabric_cleared');
    }

    /** @return int كم قراراً لشخصٍ ذهب */
    private function dropLaterLinks(): int
    {
        if ($this->rows('fabric_entities') === []) return 0;
        $by = ['company_id', 'kind', 'origin', 'key'];
        $returning = [];
        foreach ($this->rows('fabric_entity_links') as $one) $returning[self::is($by, $one)] = true;
        $this->drop('fabric_entity_links', $by, static fn (object $one): bool => isset($returning[self::is($by, (array) $one)]));
        $this->free('fabric_entity_links');

        // شيءٌ قام بعد النسخة وعاد ما كان عليه إلى ما كان: لا يبقى بلا شيء
        $back = array_flip(array_column($this->rows('fabric_entities'), 'id'));
        $bare = $this->drop('fabric_entities', [], static fn (object $one): bool => ! DB::table('fabric_entity_links')->where('fabric_entity_id', $one->id)->exists());
        $back += array_flip($bare);
        $lost = 0;
        $this->drop('fabric_entity_changes', ['fabric_entity_id', 'made_by'], static function (object $one) use ($back, &$lost): bool {
            if (! isset($back[$one->fabric_entity_id])) return false;
            if ($one->made_by !== null) $lost++;

            return true;
        });

        return $lost;
    }

    /** @return int كم قراراً لشخصٍ ذهب */
    private function dropLaterCases(): int
    {
        $cases = $this->rows('reconciliation_cases');
        if ($cases === []) return 0;
        $gone = $this->dropTwins('reconciliation_cases');
        $back = array_flip(array_column($cases, 'id')) + array_flip($gone);
        $lost = 0;
        $this->drop('reconciliation_steps', ['reconciliation_case_id', 'made_by'], static function (object $one) use ($back, &$lost): bool {
            if (! isset($back[$one->reconciliation_case_id])) return false;
            if ($one->made_by !== null) $lost++;

            return true;
        });

        return $lost;
    }

    /** ما هنا لشيءٍ في النسخة برقمٍ آخر @return list<int> */
    private function dropTwins(string $table): array
    {
        $returning = [];
        foreach ($this->rows($table) as $one) $returning[self::is(self::WHO[$table], $one)] = true;

        return $this->drop($table, self::WHO[$table], static fn (object $one): bool => isset($returning[self::is(self::WHO[$table], (array) $one)]));
    }

    /**
     * ما ليس في النسخة من صفوف الجدول ويقول `$is` إنه يذهب.
     *
     * @param  list<string>  $fields
     * @param  callable(object): bool  $is
     * @return list<int> أرقامُ ما ذهب
     */
    private function drop(string $table, array $fields, callable $is): array
    {
        $back = array_flip(array_column($this->rows($table), 'id'));
        $gone = [];
        foreach (DB::table($table)->select(['id', ...$fields])->lazyById(self::CHUNK) as $one) if (! isset($back[$one->id]) && $is($one)) $gone[] = (int) $one->id;
        foreach (array_chunk($gone, self::CHUNK) as $some) DB::table($table)->whereIn('id', $some)->delete();

        return $gone;
    }

    /** القائمُ هنا يُخلي مكانَه لمن كان قائماً يومَ النسخة، وكلاهما فيها */
    private function free(string $table): void
    {
        foreach (array_chunk(array_column($this->rows($table), 'id'), self::CHUNK) as $some) DB::table($table)->whereIn('id', $some)->whereNotNull('live_key')->update(['live_key' => null]);
    }

    /** @param list<string> $by @param array<string, mixed> $row */
    private static function is(array $by, array $row): string
    {
        // الوقتُ بلا كسوره: تُكتب بمنازلَ تختلف
        return implode('|', array_map(static fn (string $one): string => str_ends_with($one, '_at') || in_array($one, ['valid_from', 'at'], true) ? substr((string) ($row[$one] ?? ''), 0, 19) : (string) ($row[$one] ?? ''), $by));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        return array_values((array) ($this->back[$table] ?? []));
    }

    /** @return list<string> */
    private static function facts(): array
    {
        return array_values(array_map(static fn ($set): string => $set->table(), Datasets::all()));
    }

    /** @return array<string, string> جدولُ التابع ⇒ جدولُ أصله */
    private static function parts(): array
    {
        $parts = [];
        foreach (Datasets::all() as $set) foreach ($set->children as $part) $parts[$part->table()] = $set->table();

        return $parts;
    }
}
