<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **مكانُ ما يعود من النسخة الاحتياطية.** في القاعدة ما كُتب بعدها بمفتاح سجلٍّ فيها: حضورُ يومٍ حُذف وأُدخل من جديد، أو فاتورةٌ
 * أخذت رقماً على خادمٍ جديد. كان يُسقط الاستعادةَ كلَّها، أو تكتب MySQL قيمَ النسخة على الجديد بمعرّفه هو: يضيع الجديد، وتنقطع
 * عن القديم مرفقاتُه وتعليقاتُه. فيُخلي مفتاحَه قبل أن تُكتب:
 *
 * - مفتاحٌ يقول «هذا هو الشيءُ نفسُه» (موظّفٌ ويومُه، مصدرُ قيد): يعود ما في النسخة، ويذهب الآخرُ إلى المحذوفات.
 * - ورقمُ مستندٍ أو رمزُ صنف: قد يكونان شيئين، فيبقى حيّاً ويُلحق برقمه «-مكرر» ليُراجَع.
 * - وصفٌّ في جدولٍ بلا محذوفات: يحلّ محلَّه ما في النسخة.
 */
final class BackupRoom
{
    /** أرقامٌ يكتبها الناسُ أو يولّدها النظام: اثنان برقمٍ واحد قد يكونان شيئين مختلفين */
    private const NUMBERS = ['doc_no', 'code', 'permit_no'];

    /** بلا خانةٍ واحدة عمداً: الترقيمُ يقرأ كلَّ خانةٍ بعد البادئة، فعلامةٌ فيها رقمٌ تقفز بالفاتورة التالية ألوفاً */
    public const MARK = '-مكرر';

    /** معرّفٌ رقميٌّ يتغيّر هنا، ومن يشير إليه من جدولٍ لا تحمله النسخةُ أو يُكتب بعده */
    private const POINTS = ['audits' => ['setting_changes', 'audit_id'], 'alert_instances' => ['notifications_hub', 'alert_id']];

    private const CHUNK = 200;

    /** @var array<int, int> رقمُ الصفّ هنا ⇒ رقمُه بعد الاستعادة */
    private array $renumbered = [];

    /** @var array<string, array<string, list<array{id: string, was: string, now: ?string}>>> الجدولُ ⇒ `trash`|`mark`|`gone` ⇒ ما أخلى مفتاحَه */
    public array $moved = [];

    /** @param list<array<string, mixed>> $rows ما سيُكتب في الجدول */
    public function make(string $table, array $rows): void
    {
        $columns = array_column(Schema::getColumns($table), null, 'name');
        if ($rows === [] || ! isset($columns['id'])) return;

        $back = [];
        foreach ($rows as $r) $back[(string) $r['id']] = $r;
        $this->renumbered = [];
        $keys = array_column(array_filter(Schema::getIndexes($table), fn ($i) => $i['unique'] && ! $i['primary']), 'columns');
        foreach ($keys as $key) {
            $ids = isset(self::POINTS[$table]) ? array_column(array_map(fn ($r) => [self::print($key, $r), $r['id']], $rows), 1, 0) : [];
            foreach (array_chunk($rows, self::CHUNK) as $part) {
                foreach (self::holders($table, $key, $part, isset($columns['deleted_at'])) as $now) {
                    $mine = $back[(string) $now->id] ?? null;
                    $print = self::print($key, (array) $now);
                    if ($mine !== null && self::print($key, $mine) === $print) continue;
                    $this->give($table, $key, $now, $columns, $mine !== null);
                    if (isset($ids[$print])) $this->renumbered[(int) $now->id] = (int) $ids[$print];
                }
            }
        }
        if (str_contains(strtolower((string) $columns['id']['type_name']), 'int')) $this->ownNumbers($table, $back, $keys[0] ?? array_intersect(['created_at', 'started_at'], array_keys($columns)));
        $this->follow($table);
    }

    /**
     * ما ليس على هذا الخادم من صفوف النسخة، لا بمعرّفه ولا بمفتاحه.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function notHere(string $table, array $rows): array
    {
        foreach (array_column(array_filter(Schema::getIndexes($table), fn ($i) => $i['unique']), 'columns') as $key) {
            $here = [];
            foreach (array_chunk($rows, self::CHUNK) as $part) {
                foreach (self::holders($table, $key, $part, false) as $now) $here[self::print($key, (array) $now)] = true;
            }
            $rows = array_values(array_filter($rows, fn ($r) => ! isset($here[self::print($key, $r)])));
        }

        return $rows;
    }

    /**
     * صفوفُ القاعدة التي تحمل مفتاحَ صفٍّ عائد. والقاعدةُ هي التي تقارن: عندها «inv-1» و«INV-1» رقمٌ واحد.
     *
     * @param  list<string>  $key
     * @param  list<array<string, mixed>>  $part
     * @return list<\stdClass>
     */
    private static function holders(string $table, array $key, array $part, bool $trash): array
    {
        // مفتاحٌ نقص منه جزءٌ لا يحجز شيئاً
        $whole = array_values(array_filter($part, fn ($r) => count(array_filter($key, fn ($c) => ($r[$c] ?? null) !== null)) === count($key)));
        if ($whole === []) return [];

        $q = DB::table($table)->select(array_values(array_unique(['id', ...$key, ...($trash ? ['deleted_at'] : [])])));
        if (count($key) === 1) $q->whereIn($key[0], array_values(array_unique(array_column($whole, $key[0]))));
        else $q->where(function ($any) use ($whole, $key) {
            foreach ($whole as $r) $any->orWhere(fn ($all) => $all->where(array_map(fn ($c) => [$c, '=', $r[$c]], $key)));
        });

        return $q->orderBy('id')->get()->all();
    }

    /**
     * @param list<string> $key
     * @param array<string, array<string, mixed>> $columns
     * @param bool $returning يعود هو أيضاً من النسخة بمفتاحه يومَها (رقمان تبادلهما سجلّان): يكفي أن يُخلي ما يحمله الآن
     */
    private function give(string $table, array $key, \stdClass $now, array $columns, bool $returning): void
    {
        $at = DB::table($table)->where('id', $now->id);
        $free = self::free($table, $key, $now, $columns);
        if ($returning) {
            // برقمٍ يولّده الخادم لا يقول الرقمُ من هو: هذا هو العائدُ نفسُه برقمٍ آخر، فلا يبقى منه اثنان
            $free === null || str_contains(strtolower((string) $columns['id']['type_name']), 'int') ? $at->delete() : $at->update($free);

            return;
        }

        $dead = ($now->deleted_at ?? null) !== null;
        $how = match (true) {
            ! isset($columns['deleted_at']) || $free === null => 'gone',
            array_intersect(array_keys($free), self::NUMBERS) !== [] => 'mark',
            default => 'trash',
        };
        match ($how) {
            'gone' => $at->delete(),
            'mark' => $at->update((array) $free),
            'trash' => $at->update((array) $free + ($dead ? [] : ['deleted_at' => now()])),
        };
        if ($dead) return;   // كان في المحذوفات، فلا جديدَ يُقال
        $this->moved[$table][$how][] = ['id' => (string) $now->id, 'was' => self::plain($key, $now), 'now' => $how === 'mark' ? current((array) $free) : null];
    }

    /**
     * كيف يُخلي الصفُّ مفتاحَه: المشتقُّ (`day_key`) يُفرَّغ، والمكتوبُ يبقى مقروءاً وبعده علامة. و`null`: لا يُخليه إلا حذفُه.
     *
     * @param  list<string>  $key
     * @param  array<string, array<string, mixed>>  $columns
     * @return non-empty-array<string, ?string>|null
     */
    private static function free(string $table, array $key, \stdClass $now, array $columns): ?array
    {
        foreach ($key as $c) if ($columns[$c]['nullable'] && preg_match('/_(key|flag)$/', $c)) return [$c => null];
        foreach ($key as $c) {
            $type = strtolower((string) $columns[$c]['type']);
            $width = preg_match('/char\((\d+)\)/', $type, $m) ? (int) $m[1] : (str_contains($type, 'char') ? 255 : 0);
            if ($width < 40 || str_ends_with($c, '_id')) continue;
            for ($mark = self::MARK; mb_strlen($mark) < $width; $mark .= self::MARK) {
                $new = mb_substr((string) $now->{$c}, 0, $width - mb_strlen($mark)) . $mark;
                if (! DB::table($table)->where($c, $new)->exists()) return [$c => $new];
            }
        }
        foreach ($key as $c) if ($columns[$c]['nullable']) return [$c => null];

        return null;
    }

    /**
     * معرّفٌ رقميٌّ يولّده كلُّ خادمٍ لنفسه: صفٌّ كُتب هنا برقم صفٍّ في النسخة وليس هو (قيدُ تدقيقٍ على خادمٍ جديد) يأخذ رقماً فوقها،
     * ولا يُكتب فوقه. ويُدرَج من جديد ولا يُعدَّل رقمُه: عدّادُ الجدول لا يتقدّم في MariaDB بالتعديل.
     *
     * @param array<int|string, array<string, mixed>> $back
     * @param array<int, string> $key ما يقول إنهما صفٌّ واحد
     */
    private function ownNumbers(string $table, array $back, array $key): void
    {
        if ($key === []) return;
        $next = max((int) DB::table($table)->max('id'), max(array_map('intval', array_keys($back)))) + 1;
        foreach (array_chunk($back, self::CHUNK, true) as $part) {
            foreach (DB::table($table)->whereIn('id', array_keys($part))->orderBy('id')->get() as $now) {
                if (self::print($key, (array) $now) === self::print($key, $part[$now->id])) continue;
                DB::table($table)->where('id', $now->id)->delete();
                DB::table($table)->insert(['id' => $next] + (array) $now);
                $this->renumbered[(int) $now->id] = $next++;
            }
        }
    }

    /** من يشير إلى صفٍّ تغيّر رقمُه يتبعه. ويُقرأ كلُّه قبل أن يُكتب شيء: الرقمُ الذي صار إليه أحدُهم قد يكون رقماً تركه آخر */
    private function follow(string $table): void
    {
        [$from, $column] = self::POINTS[$table] ?? [null, null];
        if ($from === null || $this->renumbered === [] || ! Schema::hasColumn($from, $column)) return;
        $to = [];
        foreach (array_chunk(array_keys($this->renumbered), self::CHUNK) as $some) {
            foreach (DB::table($from)->whereIn($column, $some)->orderBy('id')->pluck($column, 'id') as $id => $was) $to[$this->renumbered[(int) $was]][] = $id;
        }
        foreach ($to as $now => $ids) foreach (array_chunk($ids, self::CHUNK) as $some) DB::table($from)->whereIn('id', $some)->update([$column => $now]);
    }

    /** المفتاحُ نصّاً واحداً @param array<int, string> $key @param array<string, mixed> $row */
    private static function print(array $key, array $row): string
    {
        return implode("\x1f", array_map(fn ($c) => mb_strtolower(rtrim((string) ($row[$c] ?? ''))), $key));
    }

    /** المفتاحُ كما يُقرأ: اليومُ بلا ساعته، والمعرّفُ لا يُكتب @param list<string> $key */
    private static function plain(array $key, \stdClass $now): string
    {
        $shown = array_filter($key, fn ($c) => ! str_ends_with($c, '_id') && ! preg_match('/token|hash|_fp$|_module$/', $c));

        return implode(' ', array_filter(array_map(fn ($c) => (string) preg_replace('/ 00:00:00$/', '', (string) $now->{$c}), $shown), fn ($v) => $v !== ''));
    }
}
