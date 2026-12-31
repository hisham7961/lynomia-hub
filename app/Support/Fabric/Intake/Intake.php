<?php

namespace App\Support\Fabric\Intake;

use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Contracts\Contradiction;
use App\Support\Fabric\Contracts\FactChange;
use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Contracts\TellsWhatHappened;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Keep\Retention;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **يُدخل الصفوف**: كلُّ حالةٍ لشيءٍ مرّةً في السجلّ، والحالةُ القائمةُ الآن حقيقةٌ بتوابعها.
 *
 * أيُّ الحالتين أحدث؟ تقوله لحظةُ المصدر، وحيث لا يعطيها فالأخيرُ مجيئاً. وحالتان للحظةٍ واحدةٍ تتناقضان: تقوم الأخيرةُ
 * ويُكتب التناقض. وأقدمُ جاء متأخّراً يبقى سجلّاً ولا يغيّر ما يقوم. وما أُعيدت قراءتُه من سجلٍّ يحلّ محلَّ تلك الحالة وحدها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Intake.php
 */
final class Intake implements TakesFactsIn
{
    /** الصفحةُ معاملةٌ واحدة. وأطولُ منها يدخل صفحاتٍ، كلٌّ منها كلُّها */
    public const PAGE = 1_000;

    /** وصفوفٌ بتوابعَ كثيرةٍ تكفي منها أقلّ */
    private const WITH_PARTS = 10_000;

    /** سؤالُ المصدر الآن: ما في جوابه موجودٌ عنده، أيّاً كانت لحظتُه */
    private const READ_NOW = [Taking::FULL, Taking::INCREMENTAL, Taking::BACKFILL, Taking::RECONCILE];

    /** كم شيئاً تُقرأ حالاتُه السابقةُ معاً */
    private const AT_ONCE = 100;

    public function __construct(
        private readonly Reads $reads,
        private readonly Tables $tables,
        private readonly Retention $retention,
        private readonly TellsWhatHappened $hub,
        private readonly NotesAConflict $conflicts,
    ) {}

    public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken
    {
        $set = Datasets::get($dataset);
        $taken = new Taken(0);
        $there = $page = [];
        $weight = 0;
        // ما تُدخله رسالةٌ أثناء هذه القراءة ليس في جوابها، ولا هو غائبٌ عنه
        $before = $how->whole === null ? 0 : $this->tables->last();
        foreach ($rows as $row) {
            $page[] = $row;
            if ($how->whole !== null) $there[] = $row->key;
            $weight += 1 + array_sum(array_map(static fn (mixed $some): int => is_array($some) ? count($some) : 0, $row->children));
            if (count($page) === self::PAGE || $weight >= self::WITH_PARTS) {
                $taken = $taken->and($this->page($source, $set, $page, $how));
                [$page, $weight] = [[], 0];
            }
        }
        if ($page !== []) $taken = $taken->and($this->page($source, $set, $page, $how));

        // يُبلغ هذا حين تنتهي الصفوف: من انقطع رمى، وحينها لم يغب شيءٌ بعد
        return $how->whole === null || in_array('', array_map(trim(...), $there), true) ? $taken : $taken->and($this->absent($source, $set, $how->whole, $there, $how, null, $before));
    }

    public function missing(SourceScope $source, string $dataset, Span $whole, array $there, Taking $how, ?CarbonImmutable $began = null): Taken
    {
        return $this->absent($source, Datasets::get($dataset), $whole, $there, $how, $began?->utc()->format(Reads::MOMENT), null);
    }

    public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken
    {
        $set = Datasets::get($dataset);

        return $this->inTurn($source, $set, function () use ($source, $set, $states, $how): Taken {
            if ($states === [] || $this->shut($source) !== null) return new Taken(0);

            $before = $this->tables->before($set, $source, array_filter($states, static fn (?int $one): bool => $one !== null));
            $taken = new Taken(count($states));
            foreach (array_chunk($states, self::PAGE, true) as $some) {
                $rows = [];
                foreach ($some as $key => $revision) {
                    $was = $before[$key] ?? null;
                    // حالةٌ لم تعد محفوظةً لا تقوم ثانية، ولا يُزال لأجلها ما يقوم الآن
                    if ($revision === null || $was !== null) $rows[] = $was === null || $was['is_gone'] ? new Told((string) $key, null, [], isGone: true) : $this->reads->again($set, $source, (string) $key, $was['body'], $was['words']);
                }
                $taken = $taken->and($this->told($source, $set, $rows, $how, 0, []));
            }

            return $taken;
        });
    }

    /** رقمُ الشيء كما يُحفظ ويجوز أن يُعاد، أو null لما لا يصلح رقماً */
    public static function keyOf(string $key): ?string
    {
        try {
            return Reads::key($key);
        } catch (Broken) {
            return null;
        }
    }

    /** @param list<string> $there */
    private function absent(SourceScope $source, Dataset $set, Span $whole, array $there, Taking $how, ?string $since, ?int $after): Taken
    {
        // لا شيءَ يقوم تحت رقمٍ لا يصلح رقماً، فلا يقول شيئاً عمّا غاب
        $there = array_values(array_unique(array_filter(array_map(self::keyOf(...), $there), is_string(...))));

        return $this->inTurn($source, $set, function () use ($source, $set, $whole, $there, $how, $since, $after): Taken {
            $taken = new Taken(0);
            if ($this->shut($source) !== null) return $taken;
            foreach (array_chunk($this->tables->missing($set, $source, $whole->from, $whole->to, $there, $since, $after), self::PAGE) as $keys) {
                $taken = $taken->and($this->told($source, $set, array_map(static fn (string $key): Told => new Told($key, null, [], isGone: true), $keys), $how, 0, []));
            }

            return $taken;
        });
    }

    /**
     * معاملةٌ واحدة، والدورُ أوّلُ ما فيها.
     *
     * @param  callable(): Taken  $do
     */
    private function inTurn(SourceScope $source, Dataset $set, callable $do): Taken
    {
        $this->tables->readyTurns($source->source, $set->key);

        return DB::transaction(function () use ($source, $set, $do): Taken {
            $this->tables->takeTurns($source->source, $set->key);

            return $do();
        }, 3);
    }

    /** لماذا لا يدخل من هذا المصدر شيءٌ الآن؟ null = يدخل */
    private function shut(SourceScope $source): ?string
    {
        return match (true) {
            ! $this->tables->isGiven($source) => 'source_not_given',
            ! CompanyFeatures::on(FactScope::FEATURE, $source->company) => 'not_open',
            default => null,
        };
    }

    /** @param list<Row> $rows */
    private function page(SourceScope $source, Dataset $set, array $rows, Taking $how): Taken
    {
        return $this->inTurn($source, $set, function () use ($source, $set, $rows, $how): Taken {
            if (($why = $this->shut($source)) !== null) return new Taken(count($rows), refused: array_map(static fn (Row $row): array => ['key' => self::keyOf($row->key), 'why' => $why, 'field' => null], $rows));

            $now = CarbonImmutable::now('UTC');
            $from = $this->retention->keptFrom($source->company, $set->key);
            $told = $refused = $past = [];
            foreach ($rows as $row) {
                try {
                    $one = $this->reads->row($set, $row, $source, $now);
                    if ($from !== null && ! $one->isGone && self::isPast($set, $one, $from, $now->format(Reads::MOMENT))) $past[$one->key] = true;
                    $told[] = $one;
                } catch (Broken $broken) {
                    $refused[] = ['key' => self::keyOf($row->key), 'why' => $broken->why, 'field' => $broken->field];
                }
            }

            // ما يقوم هنا يُسمع خبرُه إلى آخره، مهما قدُم أوّلُه
            $past = $past === [] ? [] : array_diff_key($past, array_fill_keys($this->tables->among($set, $source, array_map(strval(...), array_keys($past))), true));
            foreach ($told as $nth => $one) {
                if (! isset($past[$one->key])) continue;
                $refused[] = ['key' => $one->key, 'why' => 'past_keeping', 'field' => $set->moment];
                unset($told[$nth]);
            }

            return $this->told($source, $set, array_values($told), $how, count($rows), $refused);
        });
    }

    /**
     * @param  list<Told>  $rows
     * @param  list<array{key: ?string, why: string, field: ?string}>  $refused
     */
    private function told(SourceScope $source, Dataset $set, array $rows, Taking $how, int $seen, array $refused): Taken
    {
        $now = CarbonImmutable::now('UTC')->format(Reads::MOMENT);
        /** @var array<array-key, Standing> $standing */
        $standing = $rows === [] ? [] : $this->tables->standing($set, $source, array_values(array_unique(array_map(static fn (Told $row): string => $row->key, $rows))));
        $count = ['fresh' => 0, 'changed' => 0, 'same' => 0, 'older' => 0, 'gone' => 0];
        $records = $over = $changes = $clashes = $states = [];
        $about = $set->person() ?? '';
        $before = $this->statesOf($source, $set, $rows, $records);

        // الحالةُ تُدوَّن حتى آخر الصفحة، وهناك تُكتب كلُّها معاً
        $record = function (Told $row, string $digest, string $at, int $revision, bool $isLast, ?string $person, bool $isOurs) use (&$records, $source, $set, $how, $now): void {
            $records["{$row->key}#{$revision}"] = [
                'company_id' => $source->company, 'connect_source_id' => $source->source, 'dataset' => $set->key, 'key' => $row->key, 'revision' => $revision,
                'seen_at' => $at, 'taken_at' => $now, 'digest' => $digest, 'body' => $row->body, 'is_gone' => $row->isGone, 'is_ours' => $isOurs, 'live_key' => $isLast ? $row->key : null, 'person' => $person,
                'read_by' => $how->readBy, 'version' => $how->version, 'run' => $how->run, 'mode' => $how->mode,
            ];
        };

        foreach ($rows as $row) {
            $stands = $standing[$row->key] ?? null;
            $states[$row->key] = 1;

            if ($row->workedOutFrom !== null) {
                // قيل عنه شيءٌ آخرُ بعدها، ولم يُقرأ ذلك ثانيةً هنا
                if ($stands?->record !== $row->workedOutFrom) {
                    $count['older']++;

                    continue;
                }
                // يُقال ما قيلت الحالةُ التي أُخذ منها
                $row = new Told($row->key, $row->at === null ? null : $stands->confirmedAt, $row->body, $row->sealed, emptied: $row->emptied, assumed: $row->assumed, workedOutFrom: $row->workedOutFrom);
            }

            if ($stands === null) {
                $digest = self::digest($row);
                $at = $row->at ?? $now;
                $record($row, $digest, $at, 1, true, $row->body[$about] ?? null, $row->at === null);
                $new = $standing[$row->key] = new Standing(1, 1, $at, $at, $row->at === null, $digest, $row->body, $row->isGone, $row->body[$about] ?? null, null, null);
                $count[$row->isGone ? 'gone' : 'fresh']++;
                // ما ذهب ولم يُرَ قطُّ لا يقوم بشيء. يُذكر، كي لا يعود متأخّراً
                if (! $row->isGone) {
                    [$new->writes, $new->values] = [Standing::WHOLE, $row];
                    $changes[] = [$row->key, 1, $at, null, $row->body, false, false, $row->at !== null, false];
                }

                continue;
            }

            $said = $row;
            try {
                $row = self::asItStands($set, $said, $stands->body, $stands->person, $how, $stands->values->sealed ?? []);
            } catch (Broken $broken) {
                $refused[] = ['key' => $said->key, 'why' => $broken->why, 'field' => $broken->field];

                continue;
            }
            $digest = self::digest($row);
            $states[$row->key] = $stands->revision;

            if ($digest === $stands->digest && $row->isGone === $stands->isGone) {
                $count['same']++;
                // ذهب، وقيل ذلك ثانيةً للحظةٍ بعدها: لا يعيده شيءٌ ممّا بينهما
                if ($row->at !== null && $row->at > $stands->confirmedAt) {
                    // حيث لا حقيقةَ تحمل اللحظة، أو قال المصدرُ الآن ما استنتجناه، فهي حالةٌ بنفسها
                    if ($row->isGone && ($stands->isOurs || ($stands->fact === null && $stands->values === null))) {
                        self::unset($stands, $row->key, $records, $over);
                        $record($row, $digest, $row->at, ++$stands->top, true, $stands->person, false);
                        [$stands->revision, $stands->at, $stands->isOurs, $stands->record] = [$stands->top, $row->at, false, null];
                        $stands->goneAt = $row->at;
                    }
                    $stands->confirmedAt = $row->at;
                    $stands->writes = max($stands->writes, Standing::LATER);
                }

                continue;
            }

            // غاب عن قائمةٍ ثم قُرئ ثانية: ذهابُه لم يقله المصدرُ قطّ. وحيث قاله، لا يقول غيرَه إلا قراءةٌ صُنعت للمقارنة
            $isNow = in_array($how->mode, self::READ_NOW, true) || ($how->mode === Taking::FILE && $how->whole !== null);
            $isBack = $stands->isGone && ! $row->isGone && ($how->mode === Taking::RECONCILE || ($stands->isOurs && $isNow));
            $isOld = ! $isBack && $row->at !== null && $row->at < $stands->confirmedAt;
            $isClash = ! $isBack && $row->at === $stands->confirmedAt;

            if (($isOld || ($isClash && $how->mode !== Taking::RECONCILE) || ($row->at === null && $how->mode === Taking::REPLAY)) && ($known = self::known($set, $said, $before($row->key), $how)) !== null) {
                $states[$row->key] = $known;
                $count['same']++;

                continue;
            }

            if ($isOld) {
                // ما سكت عنه كان حينها ما قيل قبله، لا ما عُرف بعده
                try {
                    $row = self::asItWasThen($set, $said, $before($row->key), $how);
                } catch (Broken $broken) {
                    $refused[] = ['key' => $said->key, 'why' => $broken->why, 'field' => $broken->field];

                    continue;
                }
                $count['older']++;
                $record($row, self::digest($row), (string) $said->at, $states[$row->key] = ++$stands->top, false, $row->body[$about] ?? null, false);
                // ذهب قبل أن يُرى قطّ. والآن عُرف ما كانه
                if ($stands->isGone && $stands->fact === null && $stands->values === null && ! $row->isGone) {
                    [$stands->writes, $stands->values, $stands->goneAt, $stands->body] = [Standing::WHOLE, $row, $stands->at, $row->body];
                }
                // الحالةُ نفسُها قيلت قبل هذه وبعدها. وبلا سطرٍ لها كان الأقدمُ يبدو كأنه دام
                if ($row->at > $stands->at) {
                    self::unset($stands, $row->key, $records, $over);
                    $record(new Told($row->key, $stands->confirmedAt, $stands->isGone ? [] : $stands->body, isGone: $stands->isGone), $stands->digest, $stands->confirmedAt, ++$stands->top, true, $stands->person, $stands->isOurs);
                    [$stands->revision, $stands->at, $stands->record] = [$stands->top, $stands->confirmedAt, null];
                    $stands->writes = max($stands->writes, Standing::LATER);
                }

                continue;
            }

            $at = $isBack || $row->at === null ? max($now, $stands->confirmedAt) : $row->at;
            $person = $row->isGone ? $stands->person : ($row->body[$about] ?? null);
            $wasNothing = $stands->isGone && $stands->fact === null && $stands->values === null;
            [$heldBy, $heldAs] = [$stands->record, $stands->revision];
            self::unset($stands, $row->key, $records, $over);
            $isOurs = $isBack || $row->at === null;
            $record($row, $digest, $at, $states[$row->key] = ++$stands->top, true, $person, $isOurs);

            // قرأه قارئٌ مُصحَّحٌ فقال غيرَه، ولم يناقض المصدرُ نفسَه
            if ($isClash && $how->mode !== Taking::REPLAY && ! $row->isGone && ! $stands->isGone) $clashes[] = [$row->key, $at, $heldAs, $heldBy, $stands->top, self::differing($set, $stands->body, $row->body)];

            $changes[] = [$row->key, $stands->top, $at, $wasNothing ? null : ($stands->isGone ? [] : $stands->body), $row->body, $stands->isGone, $row->isGone, ! $isOurs, $row->workedOutFrom !== null];
            $count[$row->isGone ? 'gone' : ($wasNothing ? 'fresh' : 'changed')]++;
            [$stands->revision, $stands->at, $stands->confirmedAt, $stands->isOurs, $stands->digest, $stands->body, $stands->isGone, $stands->person, $stands->record] = [$stands->top, $at, $at, $isOurs, $digest, $row->isGone ? $stands->body : $row->body, $row->isGone, $person, null];
            $stands->goneAt = $row->isGone ? $at : null;
            if ($row->isGone) $stands->writes = max($stands->writes, Standing::LATER);
            else [$stands->writes, $stands->values] = [Standing::WHOLE, $row];
        }

        $ids = $this->tables->record($source, $set->key, $over, array_map(static fn (array $one): array => ['body' => Tables::json((object) $one['body'])] + $one, array_values($records)));
        $this->write($source, $set, $standing, $ids, $now);
        $this->say($source, $set, $how, $standing, $ids, $changes, $clashes);

        return new Taken($seen, $count['fresh'], $count['changed'], $count['same'], $count['older'], $count['gone'], $refused, $how->mode === Taking::FILE ? $states : []);
    }

    /**
     * @param  array<array-key, Standing>  $standing
     * @param  array<string, int>  $ids
     */
    private function write(SourceScope $source, Dataset $set, array $standing, array $ids, string $now): void
    {
        $whole = $later = $parts = [];
        $closed = $this->closed($source, $set, $standing);
        foreach ($standing as $key => $stands) {
            if ($stands->writes === Standing::UNTOUCHED) continue;
            $key = (string) $key;
            $state = ($stands->fact === null ? [] : ['id' => $stands->fact]) + ['key' => $key, 'revision' => $stands->revision, 'fabric_record_id' => $stands->record ?? $ids["{$key}#{$stands->revision}"], 'seen_at' => $stands->confirmedAt];

            if ($stands->writes === Standing::WHOLE && $stands->values !== null) {
                $whole[] = ['company_id' => $source->company, 'connect_source_id' => $source->source] + $state
                    + ['taken_at' => $now, 'gone_at' => $stands->goneAt] + $stands->values->sealed + ($closed[$key] ?? []) + array_diff_key($stands->values->body, $set->children) + ['on_day' => self::day($set, $stands->values->body, $stands->confirmedAt)];
                foreach (array_intersect_key($stands->values->body, $set->children) as $name => $told) $parts[$name][$key] = $told;
            } elseif ($stands->fact !== null) {
                // قيل ثانيةً، أو ذهب: ما كانه يبقى كما كان
                $later[] = $state + ['taken_at' => $stands->record === null ? $now : null, 'gone_at' => $stands->isGone ? $stands->at : null,
                    // وما لا يومَ له يُعدّ لليوم الذي قيل فيه آخرَ مرّة
                    'on_day' => $stands->isGone || isset($stands->body['on_day']) || isset($stands->body[$set->moment]) ? null : self::day($set, $stands->body, $stands->confirmedAt)];
            }
        }
        foreach ($whole === [] ? [] : $this->tables->write($set, $source, $whole, $parts) as $key => $id) $standing[$key]->fact = $id;
        $this->tables->touch($set, $source, $later);
    }

    /**
     * @param  array<array-key, Standing>  $standing
     * @param  array<string, int>  $ids
     * @param  list<array{0: string, 1: int, 2: string, 3: ?array<string, mixed>, 4: array<string, mixed>, 5: bool, 6: bool, 7: bool, 8: bool}>  $changes
     * @param  list<array{0: string, 1: string, 2: int, 3: ?int, 4: int, 5: list<string>}>  $clashes
     */
    private function say(SourceScope $source, Dataset $set, Taking $how, array $standing, array $ids, array $changes, array $clashes): void
    {
        $told = $moments = [];
        foreach ($changes as [$key, $revision, $at, $before, $now, $wasGone, $isGone, $isSaid, $isReadAgain]) {
            if ($standing[$key]->fact !== null) $told[] = new FactChange($source->company, $source->source, $set->key, $key, $standing[$key]->fact, $ids["{$key}#{$revision}"], $revision, $moments[$at] ??= CarbonImmutable::parse($at, 'UTC'), $how->mode, $before, $now, $wasGone, $isGone, $isSaid, $isReadAgain);
        }
        if ($told !== []) $this->hub->tell($told);
        foreach ($clashes as [$key, $at, $was, $record, $revision, $fields]) {
            $this->conflicts->note(new Contradiction($source->company, $source->source, $set->key, $key, CarbonImmutable::parse($at, 'UTC'), $record ?? $ids["{$key}#{$was}"], $ids["{$key}#{$revision}"], $fields));
        }
    }

    /**
     * الصفُّ بجانب ما يقوم. ما سكت عنه، حقلاً أو تابعاً أو حقلَ تابع، هو ما قيل من قبل؛ وما قاله فارغاً لم يعد معروفاً.
     * والمبلغُ يبقى بالعملة التي قيل بها وحدها. ومن نُسي لا يعود مع القراءة التالية.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $sealed
     */
    private static function asItStands(Dataset $set, Told $row, array $body, ?string $person, Taking $how, array $sealed = []): Told
    {
        if ($row->isGone) return $row;

        $its = self::beside($set, $row->body, $body, $row->emptied, $row->assumed, $how, null, null);
        foreach ($set->children as $name => $part) {
            if (! isset($row->body[$name]) && ! isset($body[$name])) continue;
            $was = array_column($body[$name] ?? [], null, 'key');
            $its[$name] = array_map(
                static fn (array $one): array => ['key' => $one['key']] + self::beside($part, $one, $was[$one['key']] ?? [], $row->emptied[$name][$one['key']] ?? [], $row->assumed[$name][$one['key']] ?? [], $how, $its['currency'] ?? null, $body['currency'] ?? null),
                $row->body[$name] ?? array_map(static fn (array $one): array => ['key' => $one['key']], $body[$name]),
            );
        }
        $about = $set->person();
        if ($about === null || $person === null || $person[0] !== 'x') return new Told($row->key, $row->at, $its, $row->sealed + array_intersect_key($sealed, $its), workedOutFrom: $row->workedOutFrom);

        if (isset($its[$about])) $its[$about] = $person;

        // وما كتبه البنكُ بجانبه قد يقول اسمَه
        return new Told($row->key, $row->at, array_diff_key($its, array_flip(Tables::closedFields($set))), workedOutFrom: $row->workedOutFrom);
    }

    /**
     * @param  array<string, mixed>  $told
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $emptied
     * @param  array<string, mixed>  $assumed
     * @param  ?string  $above  عملةُ أصله، وعملتُه من قبل
     * @return array<string, mixed>
     */
    private static function beside(Dataset $set, array $told, array $was, array $emptied, array $assumed, Taking $how, ?string $above, ?string $aboveBefore): array
    {
        $its = $told;
        foreach ($set->fields as $name => $field) {
            if (isset($assumed[$name])) {
                // ما يقوله المصدرُ عن كلِّ ما عنده دون ما قاله عن هذا. وهل الضريبةُ داخل السعر يُسأل من جديدٍ حيث يُسأل كلُّ شيء
                $its[$name] = match (true) {
                    $name === 'is_tax_inside' && in_array($how->mode, [Taking::RECONCILE, Taking::REPLAY], true) => $told[$name],
                    isset($was[$name]) && ($name !== 'currency' || $above === null || $was[$name] !== $aboveBefore) => $was[$name],
                    $name === 'currency' && $above !== null => $above,
                    default => $told[$name],
                };
            } elseif (! isset($told[$name]) && ! isset($emptied[$name]) && isset($was[$name])) {
                $its[$name] = $was[$name];
            }
        }
        foreach ($set->fields as $name => $field) {
            $in = isset($its[$name]) ? Reads::currencyOf($field) : null;
            if ($in === null) continue;
            [$now, $before] = isset($set->fields[$in]) ? [$its[$in] ?? null, $was[$in] ?? null] : [$above, $aboveBefore];
            if (! isset($told[$name]) && $now !== $before) unset($its[$name]);
            elseif (isset($assumed[$in]) && ! isset($was[$in]) && $in !== 'currency' && isset($its['currency']) && $its['currency'] !== $now) throw new Broken('currency_unknown', $in);
        }

        return $its;
    }

    /**
     * الصفُّ الأقدمُ بجانب ما كان يُعرف حين قيل. ومن نُسي في أيِّ حالةٍ لهذا الشيء لا يعود به، وإن قام مكانَه غيرُه بعدها.
     *
     * @param  list<array{digest: string, body: array<string, mixed>, is_gone: bool, person: ?string, seen_at: string, revision: int}>  $states
     */
    private static function asItWasThen(Dataset $set, Told $row, array $states, Taking $how): Told
    {
        if ($row->isGone) return $row;

        $states = array_filter($states, static fn (array $state): bool => ! $state['is_gone']);
        $before = array_filter($states, static fn (array $state): bool => $state['seen_at'] <= $row->at);
        usort($before, static fn (array $one, array $other): int => $one['seen_at'] <=> $other['seen_at']);
        $last = $before === [] ? [] : $before[count($before) - 1]['body'];
        $about = $set->person() ?? '';
        $its = $row->body[$about] ?? null;
        $persons = array_filter(array_column($states, 'person'), is_string(...));
        $forgotten = null;
        if ($its !== null && ! in_array($its, $persons, true)) foreach ($persons as $one) if ($one[0] === 'x') {
            $forgotten = $one;
            break;
        }

        return self::asItStands($set, $row, $last, $forgotten ?? $last[$about] ?? null, $how);
    }

    /**
     * رقمُ حالةٍ تقول ما يقوله الصفُّ وقيلت من قبل، وnull حيث لا حالة.
     *
     * @param  list<array{digest: string, body: array<string, mixed>, is_gone: bool, person: ?string, seen_at: string, revision: int}>  $states
     */
    private static function known(Dataset $set, Told $row, array $states, Taking $how): ?int
    {
        $digest = self::digest($row);
        // يُقرأ بجانب كلٍّ منها، لأنّ ما سكت عنه الصفُّ قالته تلك
        foreach ($states as $state) {
            if (($row->at !== null && $state['seen_at'] !== $row->at) || $state['is_gone'] !== $row->isGone) continue;
            try {
                if ($state['digest'] === $digest || $state['digest'] === self::digest(self::asItStands($set, $row, $state['body'], $state['body'][$set->person() ?? ''] ?? null, $how))) return $state['revision'];
            } catch (Broken) {
                continue;
            }
        }

        return null;
    }

    /**
     * كلُّ حالات الشيء، ومنها ما في هذه الصفحة ولم يُكتب بعد. وتُقرأ لأشياءَ معاً، لا لكلِّ صفٍّ سؤالُه.
     *
     * @param  list<Told>  $rows
     * @param  array<string, array<string, mixed>>  $records  ما دُوّن من الصفحة حتى الآن
     * @return callable(string): list<array{digest: string, body: array<string, mixed>, is_gone: bool, person: ?string, seen_at: string, revision: int}>
     */
    private function statesOf(SourceScope $source, Dataset $set, array $rows, array &$records): callable
    {
        $kept = [];
        $keys = null;

        return function (string $key) use ($source, $set, $rows, &$records, &$kept, &$keys): array {
            if (! isset($kept[$key])) {
                $keys ??= array_values(array_unique(array_map(static fn (Told $row): string => $row->key, $rows)));
                $kept = $this->tables->states($source, $set->key, array_slice($keys, (int) array_search($key, $keys, true), self::AT_ONCE));
            }
            $states = $kept[$key];
            foreach ($records as $one) if ($one['key'] === $key) $states[] = ['digest' => $one['digest'], 'body' => $one['body'], 'is_gone' => $one['is_gone'], 'person' => $one['person'], 'seen_at' => $one['seen_at'], 'revision' => $one['revision']];

            return $states;
        };
    }

    /**
     * النصوصُ المختومةُ لحقائقَ سكت صفُّها عنها: تبقى كما هي. وحيث لا نصَّ فلا شيء، ولا يُكتب مكانَه ما يقوم عنه في السجلّ.
     *
     * @param  array<array-key, Standing>  $standing
     * @return array<array-key, array<string, ?string>>
     */
    private function closed(SourceScope $source, Dataset $set, array $standing): array
    {
        $fields = array_keys(array_filter($set->fields, static fn (Field $field): bool => $field->type === 'private'));
        $silent = $fields === [] ? [] : array_filter($standing, static fn (Standing $one): bool => $one->writes === Standing::WHOLE && $one->values !== null
            && array_diff_key(array_intersect_key($one->values->body, array_flip($fields)), $one->values->sealed) !== []);
        $keys = array_map(strval(...), array_keys($silent));

        return $keys === [] ? [] : $this->tables->closed($set, $source, $keys) + array_fill_keys($keys, array_fill_keys($fields, null));
    }

    /**
     * الحالةُ التي قامت حتى الآن لم تعد قائمة.
     *
     * @param  array<string, array<string, mixed>>  $records
     * @param  list<int>  $over
     */
    private static function unset(Standing $stands, string $key, array &$records, array &$over): void
    {
        if ($stands->record !== null) $over[] = $stands->record;
        else $records["{$key}#{$stands->revision}"]['live_key'] = null;
    }

    private static function digest(Told $row): string
    {
        return CanonicalJson::digest($row->isGone ? ['is_gone' => true] : $row->body);
    }

    /**
     * ما لا تتّفق عليه حالتان، بترتيب حقول النوع: ترتيبُ مفاتيح JSON لا يُعتمد عليه.
     *
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $other
     * @return list<string>
     */
    private static function differing(Dataset $set, array $one, array $other): array
    {
        $plain = static fn (mixed $value): mixed => is_array($value) ? CanonicalJson::encode($value) : $value;

        return array_values(array_filter([...array_keys($set->fields), ...array_keys($set->children)], static fn (string $field): bool => $plain($one[$field] ?? null) !== $plain($other[$field] ?? null)));
    }

    /**
     * اليومُ الذي يُعدّ له: كما قيل حيث قيل يوم، وإلا يومُه حينها بساعة العمل.
     *
     * @param  array<string, mixed>  $body
     */
    private static function day(Dataset $set, array $body, string $at): string
    {
        return self::dayOf($body['on_day'] ?? $body[$set->moment] ?? $at);
    }

    private static function dayOf(string $moment): string
    {
        return strlen($moment) === 10 ? $moment : CarbonImmutable::parse($moment, 'UTC')->setTimezone(BusinessDate::tz())->toDateString();
    }

    /** أشيءٌ ليس عند أحدٍ هنا بعد أقدمُ ممّا يُحفظ؟ ما لم ينتهِ ليس كذلك، وما انتهى يُعدّ من نهايته */
    private static function isPast(Dataset $set, Told $row, string $from, string $now): bool
    {
        if ($set->goesOn?->isOn($row->body)) return false;
        $ended = $set->goesOn === null ? null : $set->goesOn->endOf($row->body) ?? $row->at;

        return self::day($set, $row->body, $row->at ?? $now) < $from && ($ended === null || self::dayOf($ended) < $from);
    }
}
