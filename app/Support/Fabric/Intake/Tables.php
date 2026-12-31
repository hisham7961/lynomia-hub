<?php

namespace App\Support\Fabric\Intake;

use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Field;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * يكتب صفحةً من السجلّات والحقائق **بأوامرَ قليلةٍ ثابتةِ العدد**، صفّاً كانت أو ألفاً. وكلُّ أمرٍ يحمل الشركةَ والمصدر.
 *
 * ما يُعرف رقمُه يُكتب برقمه لا بمفتاحه: الكتابةُ بالمفتاح على InnoDB تقفل ما بين الصفوف، فيقف مصدرٌ عند جاره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Tables.php
 *
 * @internal
 */
final class Tables
{
    /** أسماءٌ في سؤالٍ واحد */
    private const NAMES = 1_000;

    /** صفوفٌ في تحديثٍ واحدٍ لكلٍّ قيمتُه */
    private const CASES = 200;

    /** أماكنُ القيم في أمرٍ واحد: SQLite يقبل 32,766 */
    private const PLACES = 30_000;

    /** حروفُ الأجسام في أمرٍ واحد: حزمةُ MySQL محدودة */
    private const BYTES = 4_000_000;

    /** صفُّ الدور يقوم قبل المعاملة: اثنان يصنعانه داخل معاملتين يقف كلٌّ منهما للآخر */
    public function readyTurns(string $source, string $dataset): void
    {
        if (DB::transactionLevel() === 0 && ! self::turn($source, $dataset)->exists()) DB::table('fabric_turns')->insertOrIgnore(['connect_source_id' => $source, 'dataset' => $dataset, 'n' => 0]);
    }

    /**
     * من يُدخل هذا النوعَ من هذا المصدر ينتظر هنا من يفعله الآن، حتى تنتهي معاملتُه. يُطلب قبل أيِّ قراءة.
     *
     * وإن كانت معاملةٌ أكبرُ قرأت قبله فقد ترى ما قبل آخر صفحة: يُعرف ذلك بأنّ العدد الذي تراه غيرُ المقفل.
     */
    public function takeTurns(string $source, string $dataset): void
    {
        $n = self::turn($source, $dataset)->lockForUpdate()->value('n');
        if ($n === null) {
            DB::table('fabric_turns')->insertOrIgnore(['connect_source_id' => $source, 'dataset' => $dataset, 'n' => 0]);
            $n = self::turn($source, $dataset)->lockForUpdate()->value('n');
        }
        if ((int) self::turn($source, $dataset)->value('n') !== (int) $n) throw new Overtaken;
        self::turn($source, $dataset)->update(['n' => (int) $n + 1]);
    }

    /** أما زال المصدرُ لهذه الشركة؟ ويبقى لها حتى تدخل الصفحة */
    public function isGiven(SourceScope $source): bool
    {
        return DB::table('connect_sources')->where('id', $source->source)->where('company_id', $source->company)->where('state', 'given')->sharedLock()->value('id') !== null;
    }

    /**
     * @param  list<string>  $keys
     * @return array<array-key, Standing> بالمفتاح
     */
    public function standing(Dataset $set, SourceScope $source, array $keys): array
    {
        $standing = $gone = [];
        foreach (array_chunk($keys, self::NAMES) as $some) {
            $tops = $this->records($source, $set->key)->whereIn('key', $some)->groupBy('key')->selectRaw('max(revision) as top, ' . self::name('key'))->pluck('top', 'key');
            $rows = DB::table('fabric_records as r')
                ->leftJoin("{$set->table()} as f", fn ($join) => $join->on('f.connect_source_id', '=', 'r.connect_source_id')->on('f.key', '=', 'r.live_key'))
                ->where('r.connect_source_id', $source->source)->where('r.company_id', $source->company)->where('r.dataset', $set->key)->whereIn('r.live_key', $some)
                ->get(['r.id', 'r.key', 'r.revision', 'r.digest', 'r.body', 'r.is_gone', 'r.is_ours', 'r.person', 'r.seen_at', 'f.id as fact', 'f.seen_at as confirmed_at']);
            foreach ($rows as $row) {
                $standing[$row->key] = new Standing((int) $row->revision, (int) $tops[$row->key], $row->seen_at, max($row->seen_at, (string) $row->confirmed_at), (bool) $row->is_ours, $row->digest,
                    self::body($row->body), (bool) $row->is_gone, $row->person, (int) $row->id, $row->fact === null ? null : (int) $row->fact);
                if ($row->is_gone) $gone[] = (string) $row->key;
            }
        }
        foreach ($this->lastThere($source, $set->key, $gone) as $key => $body) $standing[$key]->body = $body;

        return $standing;
    }

    /**
     * حالاتُ أشياءَ بترتيب مجيئها، كلُّها.
     *
     * @param  list<string>  $keys
     * @return array<array-key, list<array{digest: string, body: array<string, mixed>, is_gone: bool, person: ?string, seen_at: string, revision: int}>>
     */
    public function states(SourceScope $source, string $dataset, array $keys): array
    {
        $states = array_fill_keys($keys, []);
        foreach ($this->records($source, $dataset)->whereIn('key', $keys)->orderBy('key')->orderBy('revision')->get(['key', 'digest', 'body', 'is_gone', 'person', 'revision', 'seen_at']) as $row) {
            $states[$row->key][] = ['digest' => $row->digest, 'body' => self::body($row->body), 'is_gone' => (bool) $row->is_gone, 'person' => $row->person, 'seen_at' => $row->seen_at, 'revision' => (int) $row->revision];
        }

        return $states;
    }

    /**
     * حالاتٌ سابقةٌ وما تحتاجه لتقوم ثانية. نصُّ البنك مختومٌ بجانب الحقيقة وحدها، فيُقال معها ما فيها الآن. وتوابعُ لم
     * تكن في الحالة لا شيء.
     *
     * @param  array<array-key, int>  $revisions  بالمفتاح
     * @return array<array-key, array{body: array<string, mixed>, words: array<string, ?string>, is_gone: bool}> بالمفتاح
     */
    public function before(Dataset $set, SourceScope $source, array $revisions): array
    {
        $words = self::closedFields($set);
        $found = [];
        foreach (array_chunk($revisions, self::NAMES, true) as $some) {
            $keys = array_map(strval(...), array_keys($some));
            $now = DB::table("{$set->table()} as f")->leftJoin('fabric_records as n', 'n.id', '=', 'f.fabric_record_id')
                ->where('f.connect_source_id', $source->source)->where('f.company_id', $source->company)->whereIn('f.key', $keys)
                ->get(['f.key', 'n.body', 'n.is_gone', ...array_map(static fn (string $field): string => "f.{$field}", $words)])->keyBy('key');
            foreach ($this->records($source, $set->key)->whereIn('key', $keys)->whereIn('revision', array_values(array_unique($some)))->get(['key', 'revision', 'body', 'is_gone']) as $row) {
                if ((int) $row->revision !== $some[$row->key]) continue;
                $stands = $now[$row->key] ?? null;
                $parts = $stands?->is_gone ? $set->children : array_intersect_key(self::body($stands->body ?? '[]'), $set->children);
                $found[$row->key] = [
                    'body' => self::body($row->body) + array_map(static fn (): array => [], $parts),
                    'words' => array_combine($words, array_map(static fn (string $field): ?string => $stands->{$field} ?? null, $words)),
                    'is_gone' => (bool) $row->is_gone,
                ];
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $over  سجلّاتٌ لهذا المصدر كانت قائمةً حتى الآن
     * @param  list<array<string, mixed>>  $records
     * @return array<string, int> أرقامُها، بالمفتاح ورقم الحالة
     */
    public function record(SourceScope $source, string $dataset, array $over, array $records): array
    {
        foreach (array_chunk($over, self::NAMES) as $some) DB::table('fabric_records')->whereIn('id', $some)->where('company_id', $source->company)->update(['live_key' => null]);
        if ($records === []) return [];

        self::inParts($records, static fn (array $some) => DB::table('fabric_records')->insert($some), 'body');
        $ids = [];
        foreach (array_chunk($records, self::NAMES) as $some) {
            foreach ($this->records($source, $dataset)->whereIn('key', self::told($some, 'key'))->whereIn('revision', array_values(array_unique(array_column($some, 'revision'))))->get(['id', 'key', 'revision']) as $row) $ids["{$row->key}#{$row->revision}"] = (int) $row->id;
        }

        return $ids;
    }

    /**
     * النصوصُ المختومةُ في هذه الحقائق كما هي، بالمفتاح.
     *
     * @param  list<string>  $keys
     * @return array<array-key, array<string, ?string>>
     */
    public function closed(Dataset $set, SourceScope $source, array $keys): array
    {
        $found = [];
        foreach (array_chunk($keys, self::NAMES) as $some) {
            foreach ($this->facts($set, $source)->whereIn('key', $some)->get(['key', ...self::closedFields($set)]) as $row) $found[$row->key] = array_diff_key((array) $row, ['key' => true]);
        }

        return $found;
    }

    /** @param  list<string>  $keys @return list<string> ما يقوم منها هنا، ذهب من مصدره أو لم يذهب */
    public function among(Dataset $set, SourceScope $source, array $keys): array
    {
        $found = [];
        foreach (array_chunk($keys, self::NAMES) as $some) array_push($found, ...$this->facts($set, $source)->whereIn('key', $some)->pluck('key')->all());

        return $found;
    }

    /** آخرُ حالةٍ كُتبت، لأيٍّ كانت. وما يأتي بعدها رقمُه أعلى */
    public function last(): int
    {
        return (int) DB::table('fabric_records')->max('id');
    }

    /**
     * يكتب هذه الحقائقَ كلَّها، وتوابعَها التي قيلت.
     *
     * @param  list<array<string, mixed>>  $facts  و`id` فيما يقوم منها
     * @param  array<string, array<array-key, list<array<string, mixed>>>>  $parts  بنوع التابع ومفتاح الحقيقة
     * @return array<array-key, int> أرقامُها بالمفتاح
     */
    public function write(Dataset $set, SourceScope $source, array $facts, array $parts): array
    {
        $columns = ['company_id', 'connect_source_id', 'key', 'revision', 'fabric_record_id', 'seen_at', 'taken_at', 'gone_at', 'on_day', ...array_keys($set->fields)];
        $empty = array_fill_keys(array_values(array_unique($columns)), null);
        $ids = $new = $known = [];
        foreach ($facts as $fact) {
            $row = array_replace($empty, self::flat($set, $fact));
            if (isset($fact['id'])) [$known[], $ids[$fact['key']]] = [$row, $fact['id']];
            else $new[] = $row;
        }
        $fresh = array_fill_keys(self::told($new, 'key'), true);
        self::inParts($new, static fn (array $some) => DB::table($set->table())->insert($some));
        self::inParts($known, static fn (array $some) => DB::table($set->table())->upsert($some, ['id'], array_values(array_diff(array_keys($empty), ['company_id', 'connect_source_id', 'key']))));
        foreach (array_chunk(self::told($new, 'key'), self::NAMES) as $some) {
            foreach ($this->facts($set, $source)->whereIn('key', $some)->get(['id', 'key']) as $row) $ids[$row->key] = (int) $row->id;
        }
        foreach ($parts as $name => $ofFacts) $this->parts($set->children[$name], $source, array_intersect_key($ids, $ofFacts), $ofFacts, $fresh);

        return $ids;
    }

    /** @param  list<array<string, mixed>>  $facts  ما قيل عنها غيرَ حقولها: حالتُها ولحظتُها وأذهبت. و`taken_at` و`on_day` فارغين يبقيان كما هما */
    public function touch(Dataset $set, SourceScope $source, array $facts): void
    {
        $name = self::name(...);
        foreach (array_chunk($facts, self::CASES) as $some) {
            [$sets, $values] = [[], []];
            foreach (['revision', 'fabric_record_id', 'seen_at', 'gone_at', 'taken_at', 'on_day'] as $column) {
                $told = in_array($column, ['taken_at', 'on_day'], true) ? array_filter($some, static fn (array $fact): bool => $fact[$column] !== null) : $some;
                if ($told === []) continue;
                $sets[] = $name($column) . ' = case ' . $name('id') . str_repeat(' when ? then ?', count($told)) . ' else ' . $name($column) . ' end';
                foreach ($told as $fact) array_push($values, $fact['id'], $fact[$column]);
            }
            DB::update("update {$name($set->table())} set " . implode(', ', $sets) . " where {$name('id')} in (" . implode(', ', array_fill(0, count($some), '?')) . ") and {$name('company_id')} = ?", [...$values, ...array_column($some, 'id'), $source->company]);
        }
    }

    /**
     * ما يقوم في هذه الأيّام من المصدر وليس بين المفاتيح. والأيّامُ بساعة المصدر لأنه سُئل بها. وما دخل بعد بدء السؤال لم
     * يكن ممكناً أن يُسمّى، فلا يُقال عنه شيء.
     *
     * @param  list<string>  $there
     * @param  ?string  $since  لحظةُ بدء السؤال
     * @param  ?int  $after  آخرُ حالةٍ كانت حينها
     * @return list<string>
     */
    public function missing(Dataset $set, SourceScope $source, CarbonImmutable $from, CarbonImmutable $to, array $there, ?string $since, ?int $after): array
    {
        $field = $set->fields[$set->moment] ?? null;
        $facts = $this->facts($set, $source)->whereNull('gone_at')
            ->when($since !== null, fn (Builder $q) => $q->where('taken_at', '<', $since))
            ->when($after !== null, fn (Builder $q) => $q->where('fabric_record_id', '<=', $after));
        $moment = match (true) {
            $field === null => self::name('seen_at'),
            $field->isRequired => self::name($field->key),
            default => 'coalesce(' . self::name($field->key) . ', ' . self::name('seen_at') . ')',
        };
        // يومٌ قاله المصدرُ يُقارن كما قيل، واللحظةُ بحدود اليوم على ساعته
        if ($field?->type === 'day') {
            $facts->whereRaw("{$moment} >= ?", [$from->toDateString()])->whereRaw("{$moment} <= ?", [$to->toDateString()]);
        } else {
            $edge = static fn (CarbonImmutable $day): string => CarbonImmutable::parse($day->toDateString(), $source->zone)->utc()->format(Reads::MOMENT);
            $facts->whereRaw("{$moment} >= ?", [$edge($from)])->whereRaw("{$moment} < ?", [$edge($to->addDay())]);
        }
        $there = array_fill_keys($there, true);

        return array_values(array_filter($facts->orderBy('id')->pluck('key')->all(), static fn (string $key): bool => ! isset($there[$key])));
    }

    /**
     * @param  array<array-key, int>  $parents  رقمُها بمفتاحها
     * @param  array<array-key, list<array<string, mixed>>>  $told  بمفتاح الأصل
     * @param  array<array-key, true>  $fresh  ما كُتب الآن أوّلَ مرّة: لا توابعَ له بعد
     */
    private function parts(Dataset $part, SourceScope $source, array $parents, array $told, array $fresh): void
    {
        $empty = array_fill_keys(['company_id', 'connect_source_id', 'parent_id', 'key', ...array_keys($part->fields)], null);
        $there = [];
        foreach (array_chunk(array_values(array_diff_key($parents, $fresh)), self::NAMES) as $some) {
            foreach (DB::table($part->table())->whereIn('parent_id', $some)->where('company_id', $source->company)->get(['id', 'parent_id', 'key']) as $row) $there["{$row->parent_id}#{$row->key}"] = (int) $row->id;
        }
        $new = $known = [];
        foreach ($parents as $key => $parent) {
            foreach ($told[$key] as $one) {
                $row = array_replace($empty, self::flat($part, $one), ['company_id' => $source->company, 'connect_source_id' => $source->source, 'parent_id' => $parent]);
                $its = "{$parent}#{$one['key']}";
                if (isset($there[$its])) $known[] = $row + ['id' => $there[$its]];
                else $new[] = $row;
                unset($there[$its]);
            }
        }
        foreach (array_chunk(array_values($there), self::NAMES) as $some) DB::table($part->table())->whereIn('id', $some)->where('company_id', $source->company)->delete();
        self::inParts($new, static fn (array $some) => DB::table($part->table())->insert($some));
        self::inParts($known, static fn (array $some) => DB::table($part->table())->upsert($some, ['id'], array_keys($part->fields)));
    }

    /**
     * ما كانه الشيءُ قبل أن يذهب، حيث كان شيئاً.
     *
     * @param  list<string>  $keys
     * @return array<array-key, array<string, mixed>> بالمفتاح
     */
    private function lastThere(SourceScope $source, string $dataset, array $keys): array
    {
        $ids = $found = [];
        foreach (array_chunk($keys, self::NAMES) as $some) {
            foreach ($this->records($source, $dataset)->whereIn('key', $some)->where('is_gone', false)->orderBy('seen_at')->orderBy('revision')->get(['id', 'key']) as $row) $ids[$row->key] = (int) $row->id;
        }
        foreach (array_chunk(array_values($ids), self::NAMES) as $some) {
            foreach ($this->records($source, $dataset)->whereIn('id', $some)->get(['key', 'body']) as $row) $found[$row->key] = self::body($row->body);
        }

        return $found;
    }

    private function records(SourceScope $source, string $dataset): Builder
    {
        return DB::table('fabric_records')->where('connect_source_id', $source->source)->where('company_id', $source->company)->where('dataset', $dataset);
    }

    private function facts(Dataset $set, SourceScope $source): Builder
    {
        return DB::table($set->table())->where('connect_source_id', $source->source)->where('company_id', $source->company);
    }

    private static function turn(string $source, string $dataset): Builder
    {
        return DB::table('fabric_turns')->where('connect_source_id', $source)->where('dataset', $dataset);
    }

    /** @return list<string> النصوصُ المختومة */
    public static function closedFields(Dataset $set): array
    {
        return array_keys(array_filter($set->fields, static fn (Field $field): bool => $field->type === 'private'));
    }

    /** أسماءُ أعمدةٍ محجوزةٌ على MySQL (`key`، `limit`…) تُكتب بعلامتها */
    private static function name(string $name): string
    {
        return DB::getQueryGrammar()->wrap($name);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> قائمةٌ وخريطةٌ نصَّ JSON */
    private static function flat(Dataset $set, array $row): array
    {
        foreach ($row as $name => $value) if (is_array($value)) $row[$name] = self::json(($set->fields[$name] ?? null)?->type === 'map' ? (object) $value : $value);

        return $row;
    }

    /** @return array<string, mixed> */
    private static function body(string $told): array
    {
        return (array) json_decode($told, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed>|object $value */
    public static function json(array|object $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, mixed>> $rows @return list<string> مفاتيحُها نصوصاً: رقمٌ في سؤالٍ عن نصٍّ يقارنه MySQL عدداً */
    private static function told(array $rows, string $field): array
    {
        return array_values(array_unique(array_map(strval(...), array_column($rows, $field))));
    }

    /**
     * صفوفٌ كثيرةٌ في أوامرَ لا تتجاوز ما يقبله المحرّك: قيماً وحروفاً.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(list<array<string, mixed>>): mixed  $do
     */
    private static function inParts(array $rows, callable $do, ?string $long = null): void
    {
        if ($rows === []) return;
        $most = max(1, intdiv(self::PLACES, count($rows[0])));
        [$some, $bytes] = [[], 0];
        foreach ($rows as $row) {
            $its = $long === null ? 0 : strlen($row[$long]);
            if ($some !== [] && (count($some) === $most || $bytes + $its > self::BYTES)) {
                $do($some);
                [$some, $bytes] = [[], 0];
            }
            $some[] = $row;
            $bytes += $its;
        }
        $do($some);
    }
}
