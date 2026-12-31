<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectImportRow;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Shapes\MadeKey;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Intake\Reads;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ما دخل من المصدر قبل هذا الملفّ. يُسأل عنه بالأرقام التي يأتي بها الملفّ، ودائماً صفحةً صفحةً لا لكلِّ صفٍّ سؤالُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Stands.php
 *
 * @phpstan-type Alike array{made: list<string>, says: list<int>, vague: list<int>}
 */
final class Stands
{
    /** كم رقماً يُسأل عنه معاً */
    private const AT_ONCE = 500;

    /** وكم بدايةً يُسأل عمّا بدأ بها معاً */
    private const LIKE_AT_ONCE = 50;

    /**
     * أيُّ هذه الأرقام يقوم.
     *
     * @param  list<string>  $keys
     * @param  ?Ceiling  $ceiling  ساعةٌ تُسأل بين سؤالٍ وسؤال
     * @return array<array-key, array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}> وآخرُ ستّةٍ لحركة
     */
    public function among(ConnectSource $source, string $dataset, array $keys, ?Ceiling $ceiling = null): array
    {
        $stands = [];
        $fields = ['key', 'gone_at', 'revision', 'seen_at', ...($dataset === 'movements' ? ['state', 'booked_on', 'amount', 'currency', 'value_on', 'balance_after'] : [])];
        foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $ceiling?->time();
            foreach ($this->named($source, $dataset, $some)->get($fields) as $one) {
                $stands[(string) $one->key] = [
                    'gone' => $one->gone_at !== null, 'revision' => (int) $one->revision, 'seen' => (string) $one->seen_at,
                    'state' => $one->state ?? null, 'day' => isset($one->booked_on) ? substr((string) $one->booked_on, 0, 10) : null, 'amount' => self::figure($one->amount ?? null), 'currency' => $one->currency ?? null,
                    'value' => isset($one->value_on) ? substr((string) $one->value_on, 0, 10) : null, 'balance' => self::figure($one->balance_after ?? null),
                ];
            }
        }

        return $stands;
    }

    /**
     * ما قاله من هذه الأرقام ملفٌّ استُرجع بعدها، مع آخر لحظةٍ قالها عنه ملفٌّ باقٍ. ما قيل لتلك اللحظة أو بعدها يصحّ ثانيةً
     * متى أُحضر من جديد، ولو كان أقدمَ من الاسترجاع.
     *
     * @param  list<string>  $keys
     * @return array<array-key, ?CarbonImmutable> null حيث لم يبقَ ملفٌّ قال عنه
     */
    public function takenBack(ConnectSource $source, string $dataset, array $keys): array
    {
        // أكثرُ المصادر لم يُسترجع منها ملفّ
        if ($keys === [] || ! ConnectImport::query()->where('connect_source_id', $source->id)->where('state', ConnectImport::UNDONE)->exists()) return [];

        $told = [];
        [$marks, $states] = [implode(', ', array_fill(0, count(ConnectImport::HOLDS), '?')), ConnectImport::HOLDS];
        foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $rows = $this->toldOf($source, $dataset, $some)->groupBy('told.key')->select('told.key')
                ->selectRaw("max(case when its.state in ({$marks}) then told.said_at end) as said_at", $states)
                ->havingRaw('max(case when its.state = ? then 1 else 0 end) = 1', [ConnectImport::UNDONE])->get();
            foreach ($rows as $one) $told[(string) $one->key] = $one->said_at === null ? null : CarbonImmutable::parse((string) $one->said_at, 'UTC');
        }

        return $told;
    }

    /**
     * الحركاتُ التي تحمل رقماً أو مرجعاً ومبلغاً. يُسأل عنها كلُّها معاً.
     *
     * @param  list<array{by: string, name: string, amount: string}>  $asked  `by` هو `number` أو `reference`
     * @return array<int, list<string>> بترتيب ما سُئل، واثنتان على الأكثر لكلِّ سؤال
     */
    public function movementsOf(ConnectSource $source, array $asked): array
    {
        $there = ['number' => [], 'reference' => []];
        foreach (['number' => 'key', 'reference' => 'reference'] as $by => $column) {
            $names = array_values(array_unique(array_map(self::asked(...), array_filter($asked, static fn (array $one): bool => $one['by'] === $by))));
            foreach (array_chunk($names, self::AT_ONCE) as $some) {
                foreach ($this->of($source, 'movements')->whereNull('gone_at')->whereIn($column, $some)->orderBy('id')->get(['key', 'reference', 'amount']) as $one) {
                    $there[$by][(string) $one->{$column}][self::plain(self::figure($one->amount))][] = (string) $one->key;
                }
            }
        }

        return array_map(static fn (array $one): array => array_slice($there[$one['by']][self::asked($one)][self::plain($one['amount'])] ?? [], 0, 2), $asked);
    }

    /**
     * ما قامت به حركاتُ يومٍ ممّا قالته هذه الاستيرادات، ومبلغُ كلٍّ منها.
     *
     * @param  list<int>  $imports
     * @param  bool  $withNumbers  وما له رقمٌ من البنك كذلك
     * @return array<array-key, string>
     */
    public function madeOn(ConnectSource $source, array $imports, string $day, bool $withNumbers): array
    {
        return $imports === [] ? [] : DB::table('fabric_movements as fact')->join('connect_import_rows as told', static fn ($on) => $on->on('told.connect_source_id', '=', 'fact.connect_source_id')->on('told.key', '=', 'fact.key')->where('told.dataset', 'movements')->where('told.was', '<>', ConnectImportRow::REFUSED))
            ->where('fact.connect_source_id', $source->id)->where('fact.company_id', $source->company_id)->whereNull('fact.gone_at')->where('fact.booked_on', $day)->when(! $withNumbers, static fn (Builder $its) => $its->where('fact.key', 'like', 'f:%'))->whereIn('told.connect_import_id', $imports)
            ->distinct()->pluck('fact.amount', 'fact.key')->map(static fn (mixed $one): string => self::plain(self::figure($one)))->all();
    }

    /**
     * أين وقفت هذه الحركاتُ في الملفّات الباقية: الاستيرادُ وسطورُه.
     *
     * @param  list<string>  $keys
     * @return array<string, array<int, list<int>>>
     */
    public function linesOf(ConnectSource $source, array $keys, Ceiling $ceiling): array
    {
        $lines = [];
        foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $ceiling->time();
            foreach ($this->toldOf($source, 'movements', $some)->whereIn('its.state', ConnectImport::HOLDS)->orderBy('told.id')->get(['told.key', 'told.connect_import_id', 'told.line']) as $one) $lines[(string) $one->key][(int) $one->connect_import_id][] = (int) $one->line;
        }

        return $lines;
    }

    /**
     * كم حركةً تقوم في كلِّ يومٍ من هذه بالمبلغ نفسِه.
     *
     * @param  string  $by  يومُ قيدها `booked_on`، أو يومُ قيمتها `value_on` حيث هو غيرُه
     * @return Generator<int, array{day: string, amount: string, currency: string, rows: int}>
     */
    public function movementsByDay(ConnectSource $source, string $from, string $to, string $by = 'booked_on'): Generator
    {
        $rows = $this->of($source, 'movements')->whereNull('gone_at')->whereBetween($by, [$from, $to])->groupBy($by, 'amount', 'currency')->select([$by, 'amount', 'currency'])->selectRaw('count(*) as n');
        if ($by === 'value_on') $rows->whereColumn('value_on', '<>', 'booked_on');
        foreach ($rows->cursor() as $one) yield ['day' => substr((string) $one->{$by}, 0, 10), 'amount' => (string) self::figure($one->amount), 'currency' => (string) $one->currency, 'rows' => (int) $one->n];
    }

    /**
     * ما يُقال الآن عن هذه الأرقام، بالحقل.
     *
     * @param  list<string>  $keys
     * @return array<array-key, array<string, mixed>>
     */
    public function said(ConnectSource $source, string $dataset, array $keys): array
    {
        $said = [];
        foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $said += DB::table('fabric_records')->where('connect_source_id', $source->id)->where('company_id', $source->company_id)->where('dataset', $dataset)->whereIn('live_key', $some)->where('is_gone', false)
                ->pluck('body', 'key')->map(static fn (string $body): array => (array) json_decode($body, true))->all();
        }

        return $said;
    }

    /**
     * ما قالته ملفّاتٌ أخرى عن هذه الأيّام وما زال يقوم، بالجدول الذي قُرئ به كلٌّ منها.
     *
     * @param  list<string>  $days
     * @return list<array{body: array<string, mixed>, rows: int}>
     */
    public function byShape(ConnectSource $source, ConnectImport $but, string $dataset, array $days): array
    {
        $rows = [];
        // الحقيقةُ ليومٍ واحد، فجمعُ أجزاء الأيّام لا يعدّ شيئاً مرّتين
        foreach (array_chunk($days, self::AT_ONCE) as $some) {
            $told = DB::table(Datasets::get($dataset)->table() . ' as fact')
                ->join('connect_import_rows as told', static fn ($on) => $on->on('told.connect_source_id', '=', 'fact.connect_source_id')->on('told.key', '=', 'fact.key')->where('told.dataset', $dataset)->where('told.was', '<>', ConnectImportRow::REFUSED))
                ->join('connect_imports as its', 'its.id', '=', 'told.connect_import_id')
                ->where('fact.connect_source_id', $source->id)->where('fact.company_id', $source->company_id)->whereNull('fact.gone_at')->whereIn('fact.on_day', $some)
                ->where('its.id', '<>', $but->id)->whereIn('its.state', ConnectImport::HOLDS)->whereNotNull('its.connect_mapping_id')
                ->groupBy('its.connect_mapping_id')->select('its.connect_mapping_id')->selectRaw('count(distinct fact.id) as n')->get();
            foreach ($told as $one) $rows[(int) $one->connect_mapping_id] = ($rows[(int) $one->connect_mapping_id] ?? 0) + (int) $one->n;
        }

        return $rows === [] ? [] : array_values(ConnectMapping::where('company_id', $source->company_id)->whereKey(array_keys($rows))->orderBy('id')->get()
            ->map(static fn (ConnectMapping $one): array => ['body' => $one->body, 'rows' => $rows[$one->id]])->all());
    }

    /** بها يُعرف أأُدخل من المصدر ملفٌّ آخر أو انقطع أو استُرجع منذ نُظر في هذا */
    public function markOf(ConnectSource $source, ConnectImport $but): string
    {
        return hash('xxh128', DB::table('connect_imports')->where('connect_source_id', $source->id)->where('id', '<>', $but->id)->whereIn('state', [...ConnectImport::HOLDS, ConnectImport::UNDOING, ConnectImport::UNDONE])
            ->orderBy('id')->get(['id', 'state'])->map(static fn (object $one): string => $one->id . $one->state)->implode(' '));
    }

    /**
     * ما كان سيأتي في هذه الأيّام، وقيل قبل تلك اللحظة، وليس في ملفّ هذا الاستيراد.
     *
     * @return list<string>
     */
    public function pendingWithout(ConnectSource $source, ConnectImport $import, string $from, string $to, CarbonImmutable $before): array
    {
        $row = static fn (Builder $its): Builder => $its->from('connect_import_rows as told')->whereColumn('told.connect_source_id', 'fabric_movements.connect_source_id')->whereColumn('told.key', 'fabric_movements.key')->where('told.dataset', 'movements');

        return array_values($this->of($source, 'movements')->whereNull('gone_at')->where('state', 'pending')->whereBetween('on_day', [$from, $to])
            ->whereNotExists(static fn (Builder $its) => $row($its)->join('connect_imports as its', 'its.id', '=', 'told.connect_import_id')->where('told.was', '<>', ConnectImportRow::REFUSED)
                ->whereIn('its.state', ConnectImport::HOLDS)->where('told.said_at', '>=', $before->utc()->format(Reads::MOMENT)))
            ->whereNotExists(static fn (Builder $its) => $row($its)->where('told.connect_import_id', $import->id))
            ->orderBy('id')->pluck('key')->map(strval(...))->all());
    }

    /**
     * ما يبقى ممّا قاله استيرادٌ متى استُرجع: الحالةُ الأخيرةُ التي قالها ملفٌّ آخر، أو لا شيء. وما كان ليبقى كما هو الآن لا
     * يُذكر. صفحةً صفحة، ومع كلٍّ منها السطرُ الذي بلغته.
     *
     * @param  int  $after  من بعد هذا السطر
     * @param  list<int>  $with  ملفّاتٌ تُسترجع معه، فلا يُسأل عمّا تقوله
     * @return Generator<int, list<array{id: int, source: string, key: string, day: string, state: ?int}>>
     *
     * @throws ImportRefused حيث لم تعد تلك الحالةُ محفوظة
     */
    public function without(ConnectSource $source, ConnectImport $import, string $dataset, int $after = 0, array $with = []): Generator
    {
        do {
            $its = DB::table('connect_import_rows')->where('connect_import_id', $import->id)->where('dataset', $dataset)->whereNotNull('met_key')->where('id', '>', $after)->orderBy('id')->limit(self::AT_ONCE)->pluck('met_key', 'id')->all();
            if ($its === []) return;
            $after = (int) array_key_last($its);

            yield $after => $this->otherwise($source, [(int) $import->id, ...$with], $dataset, array_values(array_map(strval(...), $its)));
        } while (count($its) === self::AT_ONCE);
    }

    /**
     * المتشابهاتُ التي في هذا الاستيراد ويقولها غيرُه، ومن يقولها، ومن منهم لا يُعرف أيَّها يقول. كشفٌ بلا أرصدةٍ بجانب أسطره يقول اثنتين
     * من ثلاثٍ ولا يقول أيَّ اثنتين، فلا يُعرف كم يبقى منها متى ذهب هذا وبقي معه غيرُه. وحيث لا يبقى إلا ملفٌّ واحد، أو يقولها
     * الكشفُ كلَّها، فهو معروف. صفحةً صفحة، ومع كلٍّ منها السطرُ الذي بلغته.
     *
     * @param  int  $but  الذي يُسترجع: لا يُذكر فيمن يقولها
     * @param  int  $after  من بعد هذا السطر
     * @return Generator<int, list<Alike>>
     *
     * @see Together
     */
    public function alike(ConnectSource $source, ConnectImport $import, int $but, int $after = 0): Generator
    {
        $others = ConnectImport::where('connect_source_id', $source->id)->whereKeyNot($but)->whereIn('state', ConnectImport::HOLDS)->where('dataset', 'movements')->orderBy('id')->get(['id', 'found']);
        // جدولٌ اتّصلت أرصدتُه: كلُّ سطرٍ منه معروفٌ برصيده
        $vague = array_map(static fn (ConnectImport $one): int => (int) $one->id, $others->filter(static fn (ConnectImport $one): bool => ! isset($one->found['stretch']))->values()->all());
        if ($vague === [] || $others->count() < 2) return;

        do {
            $its = DB::table('connect_import_rows')->where('connect_import_id', $import->id)->where('dataset', 'movements')->whereNotNull('met_key')->where('id', '>', $after)->orderBy('id')->limit(self::AT_ONCE)->pluck('met_key', 'id')->all();
            if ($its === []) return;
            $after = (int) array_key_last($its);
            $made = array_values(array_unique(array_map(MadeKey::withoutItsPlace(...), array_filter(array_map(strval(...), $its), MadeKey::isMade(...)))));

            yield $after => $this->alikeIn($source, $but, $made, $vague);
        } while (count($its) === self::AT_ONCE);
    }

    /**
     * ما يزول متى ذهبت هذه الاستيراداتُ كلُّها معاً ممّا تقوله `$of` منها: ما لا يقوله غيرُها. وكم منه لا خلافَ فيه، وكم وقع في فترةٍ
     * أُقفلت.
     *
     * @param  list<int>  $gone
     * @param  list<int>  $of
     * @param  list<string>  $disputed  متشابهاتٌ لا يُعرف من يقول أيَّها
     * @return array{rows: int, sure: int, closed: int}
     */
    public function leaving(ConnectSource $source, array $gone, array $of, array $disputed, ?string $closed): array
    {
        $all = ['rows' => 0, 'sure' => 0, 'closed' => 0];
        foreach (DB::table('connect_import_rows')->whereIn('connect_import_id', $of)->where('was', '<>', ConnectImportRow::REFUSED)->distinct()->orderBy('dataset')->pluck('dataset') as $dataset) {
            $its = fn (): Builder => DB::table(Datasets::get((string) $dataset)->table() . ' as fact')
                ->join('connect_import_rows as told', static fn ($on) => $on->on('told.connect_source_id', '=', 'fact.connect_source_id')->on('told.key', '=', 'fact.key')->where('told.dataset', $dataset)->where('told.was', '<>', ConnectImportRow::REFUSED))
                ->where('fact.connect_source_id', $source->id)->where('fact.company_id', $source->company_id)->whereNull('fact.gone_at')->whereIn('told.connect_import_id', $of)
                ->whereNotExists(static fn (Builder $other) => $other->from('connect_import_rows as kept')->join('connect_imports as its', 'its.id', '=', 'kept.connect_import_id')
                    ->whereColumn('kept.connect_source_id', 'fact.connect_source_id')->whereColumn('kept.key', 'fact.key')->where('kept.dataset', $dataset)->where('kept.was', '<>', ConnectImportRow::REFUSED)->whereNotIn('its.id', $gone)->whereIn('its.state', ConnectImport::HOLDS));
            $all['rows'] += $rows = $its()->distinct()->count('fact.id');
            $all['sure'] += $dataset !== 'movements' || $disputed === [] ? $rows : $its()->whereNotIn(DB::raw('substr(fact.key, 1, ' . strlen($disputed[0]) . ')'), $disputed)->distinct()->count('fact.id');
            if ($closed !== null) $all['closed'] += $its()->where('fact.on_day', '<=', $closed)->distinct()->count('fact.id');
        }

        return $all;
    }

    /** المبلغُ نصّاً. وSQLite تعيده كسراً: أقصرُ ما يعود إليه، لا ما تطبعه PHP بأربع عشرة خانة */
    public static function figure(mixed $value): ?string
    {
        return $value === null ? null : (is_float($value) ? (string) BigDecimal::of((string) json_encode($value)) : (string) $value);
    }

    /**
     * @param  int  $but  ما يُسترجع
     * @param  list<string>  $made
     * @param  list<int>  $vague  ما لا تقول أسطرُه أرصدتَها
     * @return list<Alike>
     */
    private function alikeIn(ConnectSource $source, int $but, array $made, array $vague): array
    {
        $found = [];
        // ما لم تُقل ثانيتُه يوماً واحدةٌ لا مثيلَ لها
        $twice = $made === [] ? [] : $this->toldOf($source, 'movements', array_map(static fn (string $one): string => MadeKey::placed($one, 2), $made))->distinct()->pluck('told.key')->map(strval(...))->all();
        foreach (array_chunk($twice, self::LIKE_AT_ONCE) as $some) {
            $like = static fn (string $column): Closure => static function (Builder $its) use ($some, $column): void {
                foreach ($some as $one) $its->orWhere($column, 'like', MadeKey::withoutItsPlace($one) . '%');
            };
            $stands = $says = [];
            foreach ($this->of($source, 'movements')->whereNull('gone_at')->where($like('key'))->pluck('key') as $key) $stands[MadeKey::withoutItsPlace((string) $key)][(string) $key] = true;
            foreach ($this->toldOf($source, 'movements', null)->where($like('told.key'))->where('its.id', '<>', $but)->whereIn('its.state', ConnectImport::HOLDS)->orderBy('told.connect_import_id')->get(['told.key', 'told.connect_import_id']) as $one) {
                if (isset($stands[$made = MadeKey::withoutItsPlace((string) $one->key)][(string) $one->key])) $says[$made][(int) $one->connect_import_id][(string) $one->key] = true;
            }
            foreach ($says as $made => $all) {
                $unsure = array_values(array_filter(array_keys($all), static fn (int $id): bool => in_array($id, $vague, true) && count($all[$id]) < count($stands[$made])));
                if (count($all) > 1 && $unsure !== []) $found[] = ['made' => [(string) $made], 'says' => array_keys($all), 'vague' => $unsure];
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $gone  ما يُسترجع
     * @param  list<string>  $keys
     * @return list<array{id: int, source: string, key: string, day: string, state: ?int}>
     */
    private function otherwise(ConnectSource $source, array $gone, string $dataset, array $keys): array
    {
        $facts = $this->named($source, $dataset, $keys)->orderBy('id')->get(['id', 'key', 'on_day', 'gone_at', 'fabric_record_id']);
        if ($facts->isEmpty()) return [];

        // آخرُ ما قاله ملفٌّ آخرُ باقٍ عن كلٍّ منها
        $others = [];
        $rows = $this->toldOf($source, $dataset, $keys)->whereNotIn('told.connect_import_id', $gone)->whereIn('its.state', ConnectImport::HOLDS)->get(['told.id', 'told.key', 'told.revision', 'told.said_at']);
        foreach ($rows as $one) {
            $rank = [$one->said_at === null ? '' : CarbonImmutable::parse((string) $one->said_at, 'UTC')->format(Reads::MOMENT), (int) $one->id];
            if (! isset($others[(string) $one->key]) || $others[(string) $one->key]['rank'] < $rank) $others[(string) $one->key] = ['rank' => $rank, 'state' => $one->revision === null ? null : (int) $one->revision];
        }

        $records = static fn (): Builder => DB::table('fabric_records')->where('connect_source_id', $source->id)->where('company_id', $source->company_id)->where('dataset', $dataset);
        $now = $records()->whereIn('id', $facts->pluck('fabric_record_id')->all())->pluck('digest', 'id')->all();
        $wanted = array_values(array_unique(array_filter(array_column($others, 'state'), is_int(...))));
        $then = [];
        if ($wanted !== []) foreach ($records()->whereIn('key', array_map(strval(...), array_keys($others)))->whereIn('revision', $wanted)->get(['key', 'revision', 'digest']) as $one) $then[$one->key . '#' . $one->revision] = $one->digest;

        $page = [];
        foreach ($facts as $fact) {
            $state = $others[(string) $fact->key]['state'] ?? null;
            if ($state !== null && ! isset($then[$fact->key . '#' . $state])) throw new ImportRefused('earlier_state_not_kept');
            if ($state === null ? $fact->gone_at !== null : $then[$fact->key . '#' . $state] === ($now[$fact->fabric_record_id] ?? null)) continue;
            $page[] = ['id' => (int) $fact->id, 'source' => (string) $source->id, 'key' => (string) $fact->key, 'day' => substr((string) $fact->on_day, 0, 10), 'state' => $state];
        }

        return $page;
    }

    /**
     * أسطرُ ملفّات المصدر التي قالت شيئاً عن هذه الأرقام، ومعها ملفُّ كلٍّ منها.
     *
     * @param  list<string>|null  $keys  وnull حيث يقولها من سأل
     */
    private function toldOf(ConnectSource $source, string $dataset, ?array $keys): Builder
    {
        return DB::table('connect_import_rows as told')->join('connect_imports as its', 'its.id', '=', 'told.connect_import_id')
            ->where('told.connect_source_id', $source->id)->where('told.company_id', $source->company_id)->where('told.dataset', $dataset)->when($keys !== null, static fn (Builder $its) => $its->whereIn('told.key', $keys ?? []))->where('told.was', '<>', ConnectImportRow::REFUSED);
    }

    private function of(ConnectSource $source, string $dataset): Builder
    {
        return DB::table(Datasets::get($dataset)->table())->where('company_id', $source->company_id)->where('connect_source_id', $source->id);
    }

    /**
     * حقائقُ المصدر بأرقامها. و`coalesce` لئلّا يترك SQLite فهرسَ المصدر والرقم إلى فهرس الشركة، فيمرّ على حقائقها كلِّها لكلِّ صفحة.
     *
     * @param  list<string>  $keys
     */
    private function named(ConnectSource $source, string $dataset, array $keys): Builder
    {
        return DB::table(Datasets::get($dataset)->table())->where('connect_source_id', $source->id)->whereIn('key', $keys)->whereRaw("coalesce(company_id, '') = ?", [$source->company_id]);
    }

    /** @param  array{by: string, name: string, amount: string}  $one */
    private static function asked(array $one): string
    {
        return $one['by'] === 'number' ? mb_substr($one['name'], 0, 150) : $one['name'];
    }

    public static function plain(?string $amount): string
    {
        // بلا مبلغٍ ليس صفراً: لا يلقى أحداً
        return $amount === null ? '' : (string) BigDecimal::of($amount)->strippedOfTrailingZeros();
    }
}
