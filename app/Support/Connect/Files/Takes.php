<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectImportRow;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Files\Bank\OneAfterAnother;
use App\Support\Connect\Files\Bank\Section;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Life\Keepers;
use App\Support\Fabric\Contracts\HoldsFacts;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Intake\Reads;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * **ينفّذ ما قرّره شخصٌ عن ملفّ**: ينظر فيه، أو يُدخله صفحةً بعد صفحة، أو يسترجع ما جاء به.
 *
 * كلُّ صفحةٍ تقوم وحدَها أو تسقط، ومعها يُكتب أين بلغ العمل، فما انقطع يُستأنف ولا يدخل شيءٌ مرّتين. ولا عاملَ طوابيرَ هنا:
 * الصغيرُ يتمّ في طلب صاحبه، والباقي يحمله `hub:connect-files` دقيقةً بعد دقيقة. ولا يكتب إلا من بيده العملُ الآن (`turn`).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Takes.php وbackend/app/Jobs/Enterprise/CarryAFile.php
 */
final readonly class Takes
{
    public const AUDIT_TAKEN = 'إدخال ملف مصدر';

    public const AUDIT_UNDONE = 'استرجاع ملف مصدر';

    private const PAGE = 1_000;

    /** كذا سطراً مردوداً يُحفظ واحداً واحداً، والباقي يُعدّ */
    private const REFUSED_KEPT = 5_000;

    /** كم يُترك العملُ لمن أخذه إن لم يعد */
    private const MINUTES_HELD = 3;

    /** في `done`: ما يُسترجع مع هذا الاستيراد، بأرقامه */
    public const WITH = 'with:';

    /** أطولُ ما يُعطاه من لم يتقدّم: دون MINUTES_HELD */
    private const MOST_SECONDS = 150.0;

    /** كم مرّةً يؤخذ ولا يتقدّم قبل أن يُقال إنه انقطع */
    private const MOST_TRIES = 4;

    /** ما ليس صفّاً مردوداً بل بابٌ أُغلق والصفحةُ عنده */
    private const SHUT = ['source_not_given' => 'source_ended', 'not_open' => 'center_off'];

    /** @param  iterable<HoldsFacts>  $holders  ما يقوم على الحقائق ويفقد ما تحته */
    public function __construct(
        private ForAWhile $files,
        private Looks $looks,
        private Readings $readings,
        private Stands $stands,
        private TakesFactsIn $facts,
        private SaysWhetherToRead $gate,
        private iterable $holders,
    ) {}

    /**
     * ما ينتظره الاستيراد، في هذا الوقت. ومن سأل ثانيةً لم يجد ما يفعله، وما لم يتمّ يبقى لمن يلي.
     *
     * @param  bool  $isLast  لا وقتَ أطولَ من هذا: ما لم يُنظر فيه كلِّه فيه لا يُنظر فيه بعده. وما أُعطي أقلَّ منه يعود دورُه
     */
    public function carryOn(int $import, float $seconds, bool $isLast = true): void
    {
        $its = $this->claimed($import);
        if ($its !== null) Ceiling::within(self::timeFor($seconds, $its->tries, $isLast), fn () => $this->carry($its, $isLast));
    }

    /**
     * يُقرأ الملفُّ من أوّله حتى يُبلغ ما لم يدخل، وقد يأخذ ذلك الوقتَ كلَّه على خادمٍ مشغول. فمن لم يتقدّم يُعطى في كلِّ مرّةٍ
     * أكثر، ودون ما يُترك له العمل. وإلا وقف ملفٌّ كبيرٌ عند آخره كلَّ مرّة.
     */
    public static function timeFor(float $seconds, int $tries, bool $isLast): float
    {
        return $isLast ? max($seconds, min($seconds * $tries, self::MOST_SECONDS)) : $seconds;
    }

    /**
     * من ينتظر من يحمله الآن: أطولُهم انتظاراً. ومن تُرك ولم يتمّ يقف خلف من لم يُنظر فيه.
     *
     * @param  list<int>  $but  ما حُمل في هذا التشغيل
     */
    public function next(array $but = []): ?int
    {
        $id = ConnectImport::query()->whereIn('state', ConnectImport::AT_WORK)->where(self::isFree(...))->whereKeyNot($but)->orderBy('updated_at')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  list<int>  $with  ما يُسترجع معه
     * @return list<string> لماذا لا يُسترجع ما جاء به استيراد: ما يقوم عليه
     *
     * @throws ImportRefused
     */
    public function restsOn(ConnectImport $import, array $with = []): array
    {
        $why = [];
        foreach ($this->datasetsOf($import) as $dataset) {
            foreach ($this->stands->without($this->sourceOf($import), $import, $dataset, 0, $with) as $page) $why = [...$why, ...$this->heldBy($import, $dataset, $page)];
        }

        return array_values(array_unique($why));
    }

    /**
     * ما لا يُسترجع هذا الاستيرادُ إلا معه: يبقى بعده ملفّان يقولان مثلَ ما فيه ولا يُعرف أيَّ متشابهاتها يقولان. ومتى ذهبت كلُّها معاً
     * لم يبقَ ما يُخمَّن، ويُحضَر منها بعدُ ما يُراد. وما فيها يُسأل عنه كذلك، فقد يجرّ غيرَها.
     *
     * @param  list<int>  $with  ما قيل إنه يُسترجع معه
     * @param  ?int  $most  ملفٌّ أكبرُ من هذا لا يُنظر فيه الآن، بل حين يُحمل العمل
     * @return list<int>
     *
     * @see Stands::cannotTellWithout()
     */
    public function goesOnlyWith(ConnectImport $import, array $with = [], ?int $most = null): array
    {
        $source = $this->sourceOf($import);
        do {
            $many = count($with);
            foreach ([$import, ...$this->those($import, $with)] as $one) {
                if ($most !== null && $one->rows_read > $most) continue;
                foreach ($this->stands->cannotTellWithout($source, $one, 0, array_values(array_diff([(int) $import->id, ...$with], [(int) $one->id]))) as $vague) {
                    $with = array_values(array_unique([...$with, ...$vague]));
                    if (Ceiling::isOver()) return self::inOrder($with);
                }
            }
        } while (count($with) > $many);

        return self::inOrder($with);
    }

    /**
     * ملفّاتُ المصدر نفسِه التي تُسترجع مع هذا، وما استُرجع منها قبل أن ينقطع العمل.
     *
     * @param  list<int>  $ids
     * @return list<ConnectImport>
     */
    public function those(ConnectImport $import, array $ids): array
    {
        return $ids === [] ? [] : array_values(ConnectImport::where('connect_source_id', $import->connect_source_id)->where('company_id', $import->company_id)->whereKeyNot($import->id)->whereKey($ids)->orderBy('id')->get()->all());
    }

    /** @param  list<int>  $ids  @return list<int> */
    private static function inOrder(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private function carry(ConnectImport $import, bool $isLast): void
    {
        try {
            if ($import->tries > self::MOST_TRIES) throw new FileRefused('the_worker_stopped');
            $this->mayGoOn($import);
            $this->isStillAllowed($import);
            match ($import->state) {
                ConnectImport::LOOKING => $this->look($import),
                ConnectImport::TAKING => $this->take($import),
                default => $this->undo($import),
            };
        } catch (TakenOver) {
            return;
        } catch (FileRefused $why) {
            // انتهى الوقتُ لا العمل: يمضي من حيث بلغ
            if ($why->why === FileRefused::TOO_LONG && ! ($isLast && $import->state === ConnectImport::LOOKING)) $this->leave($import, $isLast);
            else $this->brokeOff($import, $why->why, $why->place);
        } catch (ImportRefused $why) {
            $this->brokeOff($import, $why->problems[0]);
        } catch (Throwable $why) {
            report($why);
            $this->brokeOff($import, 'broke_off');
        }
    }

    private function look(ConnectImport $import): void
    {
        $found = $this->files->open($import, fn (string $path): array => $this->looks->at($import, $this->sourceOf($import), $path));
        $this->write($import, static fn (ConnectImport $now) => $now->update([...$found, 'tries' => 0, 'busy_until' => null]));
    }

    private function take(ConnectImport $import): void
    {
        $source = $this->sourceOf($import);
        if ($this->isAnotherSince($import, $source)) return;

        $scope = SourceScope::of($source);
        $shape = $import->mapping === null ? null : Shape::of($import->mapping->body);
        $done = $import->done;
        $this->files->open($import, function (string $path) use ($import, $source, $scope, $shape, $done): void {
            $reading = $this->readings->of($import, $source, $path, $shape);
            $pages = $met = [];
            foreach ($reading->rows() as $found) {
                // دخل قبل أن ينقطع
                if (($met[$found->dataset] = ($met[$found->dataset] ?? 0) + 1) <= ($done[$found->dataset] ?? 0)) continue;

                $pages[$found->dataset][] = $found;
                if (count($pages[$found->dataset]) < self::PAGE) continue;
                $this->page($import, $scope, $found->dataset, $pages[$found->dataset]);
                $pages[$found->dataset] = [];
                self::hasTime();
            }
            foreach ($pages as $dataset => $page) {
                if ($page === []) continue;
                $this->page($import, $scope, $dataset, $page);
                self::hasTime();
            }

            $this->noLongerToCome($import, $source, $scope, $reading);
        });

        $this->write($import, static function (ConnectImport $now) use ($source): void {
            $now->update([...self::counted($now), 'state' => ConnectImport::TAKEN, 'state_why' => null, 'tries' => 0, 'busy_until' => null, 'kept_until' => null]);
            self::told(self::AUDIT_TAKEN, $now, $source, (string) $now->taken_by, [
                'dataset' => $now->dataset, 'rows' => $now->rows_read, 'fresh' => $now->rows_fresh, 'changed' => $now->rows_changed, 'refused' => $now->rows_refused, 'acknowledged' => $now->told['acknowledged'] ?? [],
            ]);
        });
        $this->files->drop($import);
    }

    /**
     * صفحةٌ واحدة: الحقائقُ، وأيُّ سطرٍ قال كلّاً منها، وأين بلغ العمل. كلُّها معاً أو لا شيءَ منها.
     *
     * @param  list<Found>  $page
     * @param  bool  $isOfTheFile  أم ممّا قيل من قبلُ ولم يأتِ
     */
    private function page(ConnectImport $import, SourceScope $scope, string $dataset, array $page, bool $isOfTheFile = true): void
    {
        $this->mayGoOn($import);
        $source = $this->sourceOf($import);
        $this->write($import, function (ConnectImport $now) use ($source, $scope, $dataset, $page, $isOfTheFile): void {
            $refused = $rows = $lines = $said = $kept = [];
            foreach ($page as $found) {
                if ($found->row === null) $refused[] = [null, $found->line, (string) $found->why, $found->field];
                else $lines[$found->row->key] = $found->line;
            }

            $stands = $this->standing($source, $dataset, $page);
            $takenBack = $this->stands->takenBack($source, $dataset, array_map(strval(...), array_keys($lines)));
            $isATable = ! Format::isAStatement($now->format);
            $moment = CarbonImmutable::now('UTC');
            foreach ($page as $found) {
                if ($found->row === null) continue;
                $key = $found->row->key;
                [$rows[], $said[$key]] = self::toldFor($found->row, $dataset, $stands[$key] ?? null, array_key_exists($key, $takenBack), $takenBack[$key] ?? null, $isATable, $moment);
            }

            $taken = $rows === [] ? null : $this->facts->take($scope, $dataset, $rows, self::how($now));
            $down = [];
            foreach ($taken->refused ?? [] as $one) {
                if (isset(self::SHUT[$one['why']])) throw new FileRefused(self::SHUT[$one['why']]);
                // ما لا يصلح رقماً يُردّ بلا رقمه فلا يُعرف أيُّها هو. يردّه القارئُ قبل هذا، ولو فاته شيءٌ لم يُحفظ منه شيء
                if ($one['key'] === null) throw new FileRefused('broke_off');
                $down[$one['key']] = true;
                $refused[] = [$one['key'], $lines[$one['key']] ?? 0, $one['why'], $one['field']];
            }

            foreach ($rows as $row) {
                if (isset($down[$row->key])) continue;
                $kept[$row->key] = [
                    'key' => $row->key, 'met_key' => $row->key, 'line' => $lines[$row->key], 'was' => ! $row->isGone && ($stands[$row->key]['gone'] ?? true) ? ConnectImportRow::FRESH : ConnectImportRow::KNOWN,
                    'revision' => $taken->states[$row->key] ?? null, 'said_at' => $said[$row->key]->utc()->format(Reads::MOMENT),
                ];
            }

            $its = ['company_id' => $now->company_id, 'connect_import_id' => $now->id, 'connect_source_id' => $source->id, 'dataset' => $dataset];
            self::keep(array_values($kept), $its);
            self::keepRefused($now->rows_refused >= self::REFUSED_KEPT ? [] : $refused, $its);
            $now->update([
                'rows_read' => $now->rows_read + ($isOfTheFile ? count($page) : 0), 'rows_refused' => $now->rows_refused + count($refused), 'rows_changed' => $now->rows_changed + ($taken->changed ?? 0),
                'rows_older' => $now->rows_older + ($taken->older ?? 0), 'rows_gone' => $now->rows_gone + ($taken->gone ?? 0),
                'done' => $isOfTheFile ? [...$now->done, $dataset => ($now->done[$dataset] ?? 0) + count($page)] : $now->done, 'tries' => 0, 'busy_until' => now()->addMinutes(self::MINUTES_HELD),
            ]);
        });
    }

    /**
     * ما يقوم من صفوف الصفحة: كما سُلّم مع ما قيست أرقامُه عليه، ويُسأل عن الباقي.
     *
     * @param  list<Found>  $page
     * @return array<array-key, array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}>
     */
    private function standing(ConnectSource $source, string $dataset, array $page): array
    {
        $stands = $open = [];
        foreach ($page as $found) {
            if ($found->row !== null && ! $found->wasAsked) $open[$found->row->key] = $found->row->key;
            elseif ($found->row !== null && $found->stands !== null) $stands[$found->row->key] = $found->stands;
        }

        return $stands + $this->stands->among($source, $dataset, array_values(array_map(strval(...), $open)));
    }

    /**
     * الصفُّ كما يدخل، واللحظةُ التي قيل عنها.
     *
     * ما قُيّد لا يعود متوقَّعاً، وما كان متوقَّعاً يقيّده ما يقول ذلك. وجدولٌ يقول غيرَ ما قيل لليوم الذي انتهى به آخرُ
     * أُحضر بعده، فهو الأحدث. وما استُرجع منذ ذلك يصحّ ثانيةً متى أُحضر من جديد.
     *
     * @param  ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}  $stands
     * @param  ?CarbonImmutable  $left  آخرُ لحظةٍ قالها عنه ملفٌّ باقٍ
     * @return array{Row, CarbonImmutable}
     */
    private static function toldFor(Row $row, string $dataset, ?array $stands, bool $wasTakenBack, ?CarbonImmutable $left, bool $isATable, CarbonImmutable $now): array
    {
        $at = $row->seenAt;
        if ($stands !== null && ! $stands['gone'] && ! $row->isGone) {
            [$was, $is] = $dataset === 'movements' ? [$stands['state'], $row->values['state'] ?? null] : [null, null];
            $holds = $wasTakenBack && $left !== null ? $left : CarbonImmutable::parse($stands['seen'], 'UTC');
            $at = match (true) {
                $was === 'booked' && $is === 'pending' => $holds->subSecond()->min($at ?? $now),
                $at !== null && $was === 'pending' && $is === 'booked' => $holds->addMicrosecond()->max($at),
                $isATable && $at !== null && $at->equalTo($holds) => $at->addMicrosecond(),
                default => $at,
            };
        }

        $isNewest = $wasTakenBack && ($left === null || ($at ?? $now)->greaterThanOrEqualTo($left));
        $told = $isNewest ? null : $at;

        return [$told === $row->seenAt ? $row : new Row($row->key, $told, $row->values, $row->children, $row->isGone), $at ?? $now];
    }

    /**
     * دخل من المصدر ملفٌّ آخر أو استُرجع منذ نُظر في هذا. فيُسأل عنه من جديد، ولا يمضي إلا إن كان كلُّ ما يُسأل عنه الآن قد
     * أكّده شخصٌ بأعداده نفسِها. وإلا انتظر شخصاً ثانيةً.
     */
    private function isAnotherSince(ConnectImport $import, ConnectSource $source): bool
    {
        if (($import->found['since'] ?? null) === $this->stands->markOf($source, $import)) return false;

        $looked = $this->files->open($import, fn (string $path): array => $this->looks->at($import, $source, $path));
        if ($looked['looked_digest'] !== null && Looks::wasAsked($looked['found']['findings'], $import->found['findings'] ?? [])) {
            $this->write($import, static function (ConnectImport $now) use ($looked): void {
                // يُقرأ من أوّله: ما جاء به من قبلُ يُلقى كما هو، وما رُدّ يُقال من جديد
                ConnectImportRow::query()->where('connect_import_id', $now->id)->where('was', ConnectImportRow::REFUSED)->delete();
                $now->update(['found' => $looked['found'], 'looked_digest' => $looked['looked_digest'], 'done' => [], 'rows_read' => 0, 'rows_refused' => 0]);
            });

            return false;
        }

        $this->write($import, static function (ConnectImport $now) use ($looked, $source): void {
            $by = (string) $now->taken_by;
            $hasBegun = $now->rows()->where('was', '<>', ConnectImportRow::REFUSED)->exists();
            $now->update([
                ...$looked, 'told' => array_diff_key($now->told, ['acknowledged' => true, 'because' => true]), 'state' => $hasBegun ? ConnectImport::STOPPED : ConnectImport::LOOKED, 'state_why' => 'looked_anew', 'taken_key' => null, 'tries' => 0, 'busy_until' => null,
                ...($hasBegun ? self::counted($now) : ['taken_by' => null, 'taken_at' => null, 'kept_until' => now()->addMinutes(ForAWhile::MINUTES)]),
            ]);
            self::told(Imports::AUDIT_ANEW, $now, $source, $by, ['told' => []]);
        });

        return true;
    }

    /** كشفٌ يغطّي يوماً يقول ما بقي ليأتي فيه. فما توقّعه أقدمُ منه ولم يذكره هذا لن يأتي */
    private function noLongerToCome(ConnectImport $import, ConnectSource $source, SourceScope $scope, Reading $reading): void
    {
        // وسطرٌ لم يُقرأ قد يكون هو
        foreach (OneAfterAnother::statements(array_map(static fn (Section $one): array => [...$one->told(), 'is_read' => $one->refused === 0], $reading->chosen())) as $one) {
            if (! $one['is_read'] || $one['made_at'] === null) continue;

            $madeAt = CarbonImmutable::parse($one['made_at'], $source->zone)->utc();
            foreach (array_chunk($this->stands->pendingWithout($source, $import, $one['from'], $one['to'], $madeAt), self::PAGE) as $keys) {
                $this->page($import, $scope, 'movements', array_map(static fn (string $key): Found => Found::row('movements', 0, new Row($key, $madeAt, [], isGone: true)), $keys), isOfTheFile: false);
                self::hasTime();
            }
        }
    }

    private function undo(ConnectImport $import): void
    {
        $source = $this->sourceOf($import);
        $with = array_values(array_map(intval(...), $import->done[self::WITH] ?? []));
        // وهو آخرُها: ما بقي هو بقي ما يحمل العمل
        $all = [...$this->those($import, $with), $import];
        if (count($all) !== count($with) + 1) throw new ImportRefused('looked_at_meanwhile');
        foreach ($all as $one) $this->isStillAllowed($import, $one);
        $but = static fn (ConnectImport $one): array => array_values(array_diff([(int) $import->id, ...$with], [(int) $one->id]));

        // لا يُسترجع بعضُه قبل أن يُعرف أيقوم على شيءٍ منه شيء
        foreach ($all as $one) foreach ($this->datasetsOf($one) as $dataset) {
            $mark = "rests:{$one->id}:{$dataset}";
            foreach ($this->stands->without($source, $one, $dataset, $import->done[$mark] ?? 0, $but($one)) as $at => $page) {
                if ($this->heldBy($import, $dataset, $page) !== []) throw new ImportRefused('something_rests_on_it');
                if (! Ceiling::isOver()) continue;
                $this->reached($import, $mark, $at);
                self::hasTime();
            }
        }
        // ومن بدأ ذهابُه نُظر فيه قبل أن يبدأ
        foreach (self::hasBegunToGo($import) ? [] : $all as $one) {
            $mark = "vague:{$one->id}";
            foreach ($this->stands->cannotTellWithout($source, $one, $import->done[$mark] ?? 0, $but($one)) as $at => $vague) {
                if ($vague !== []) {
                    $only = $this->goesOnlyWith($import, array_values(array_unique([...$with, ...$vague])));
                    $this->write($import, static fn (ConnectImport $now) => $now->update(['found' => [...$now->found, 'only_with' => $only]]));

                    throw new ImportRefused('others_say_one_like_it');
                }
                if (! Ceiling::isOver()) continue;
                $this->reached($import, $mark, $at);
                self::hasTime();
            }
        }

        foreach ($all as $one) if ($one->state !== ConnectImport::UNDONE) $this->takeBack($import, $one, $source, $but($one));
    }

    /**
     * يُخرج ما جاء به ملفٌّ واحد: الذي طُلب استرجاعُه، أو واحدٌ يُسترجع معه ({@see self::goesOnlyWith()}).
     *
     * @param  list<int>  $with
     */
    private function takeBack(ConnectImport $import, ConnectImport $one, ConnectSource $source, array $with): void
    {
        $this->files->drop($one);
        [$scope, $isAnother] = [SourceScope::of($source), $one->id !== $import->id];
        foreach ($this->datasetsOf($one) as $dataset) {
            $mark = "undone:{$one->id}:{$dataset}";
            foreach ($this->stands->without($source, $one, $dataset, $import->done[$mark] ?? 0, $with) as $at => $page) {
                $this->mayGoOn($import);
                $this->write($import, function (ConnectImport $now) use ($scope, $dataset, $page, $mark, $at, $one, $isAnother): void {
                    $back = $page === [] ? null : $this->facts->bringBack($scope, $dataset, array_column($page, 'state', 'key'), self::how($one));
                    if ($back !== null && $back->seen === 0) {
                        // لم ينظر البابُ في شيء: أُغلق المصدرُ أو القدرةُ في هذه اللحظة
                        $this->mayGoOn($now);

                        throw new FileRefused('broke_off');
                    }
                    $gone = $back->gone ?? 0;
                    // ذهب بعضُه: إن انقطع العملُ لم يُقل عنه إنه أُدخل
                    if ($isAnother) ConnectImport::query()->whereKey($one->id)->update(['rows_gone' => DB::raw('rows_gone + ' . $gone), 'state' => ConnectImport::STOPPED, 'state_why' => 'undoing_broke_off', 'taken_key' => null]);
                    $now->update([...($isAnother ? [] : ['rows_gone' => $now->rows_gone + $gone]), 'done' => [...$now->done, $mark => $at], 'tries' => 0, 'busy_until' => now()->addMinutes(self::MINUTES_HELD)]);
                });
                self::hasTime();
            }
        }

        $this->write($import, static function (ConnectImport $now) use ($source, $one, $isAnother): void {
            $its = $isAnother ? $one->refresh() : $now;
            $its->update(['state' => ConnectImport::UNDONE, 'state_why' => null, 'taken_key' => null, 'tries' => 0, 'busy_until' => null, 'undone_by' => $now->undone_by, 'undone_at' => $now->undone_at, 'undone_because' => $now->undone_because]);
            self::told(self::AUDIT_UNDONE, $its, $source, (string) $now->undone_by, ['dataset' => $its->dataset, 'rows' => $its->rows_gone, ...($isAnother ? ['with' => (int) $now->id] : [])]);
        });
    }

    /** ذهب بعضُ ما جاء به ولم يتمّ */
    public static function hasBegunToGo(ConnectImport $import): bool
    {
        return Arr::some(array_keys($import->done), static fn (string $one): bool => str_starts_with($one, 'undone:'));
    }

    /**
     * انقطع ما كان يُفعل، أو لم يعد يجوز لمن أراده. وما دخل يبقى ويُقال.
     *
     * @param  ?int  $place  السطرُ الذي توقّف عنده القارئ
     */
    private function brokeOff(ConnectImport $import, string $why, ?int $place = null): void
    {
        // كُتبت نهايتُه، وما بقي محوُ الملفّ: يمحوه الأمرُ المجدول
        if (! in_array($import->state, ConnectImport::AT_WORK, true)) return;

        try {
            $this->write($import, static function (ConnectImport $now) use ($why, $place): void {
                $now->update([
                    'tries' => 0, 'busy_until' => null, ...($place === null ? [] : ['found' => [...$now->found, 'stopped_at' => $place]]),
                    ...match (true) {
                        $now->state === ConnectImport::LOOKING => self::letGo($why),
                        $now->state === ConnectImport::TAKING => ['state' => ConnectImport::STOPPED, 'state_why' => $why, 'taken_key' => null, ...self::counted($now)],
                        // ذهب بعضُه وبقي بعضُه: لا يُقال عنه إنه أُدخل
                        self::hasBegunToGo($now) => ['state' => ConnectImport::STOPPED, 'state_why' => 'undoing_broke_off', 'taken_key' => null],
                        default => [
                            'state' => $now->undone_from ?? ConnectImport::TAKEN, 'state_why' => $why, 'undone_at' => null, 'undone_by' => null, 'undone_because' => null, 'undone_from' => null,
                            'done' => array_filter($now->done, static fn (string $one): bool => ! str_contains($one, ':'), ARRAY_FILTER_USE_KEY),
                        ],
                    },
                ]);
            });
        } catch (TakenOver) {
            return;
        }
        if ($import->state === ConnectImport::LET_GO) $this->files->drop($import);
    }

    /** @return array<string, mixed> ما يُكتب عن ملفٍّ لا يُراد. ويُمحى بعدها @see ForAWhile::drop() */
    public static function letGo(string $why): array
    {
        return ['state' => ConnectImport::LET_GO, 'state_why' => $why, 'kept_until' => null, 'looked_digest' => null];
    }

    /** يأخذه واحدٌ وحدَه. ومن أخذه ولم يعد يأخذه غيرُه بعد حين */
    private function claimed(int $import): ?ConnectImport
    {
        $isOurs = ConnectImport::query()->whereKey($import)->whereIn('state', ConnectImport::AT_WORK)->where(self::isFree(...))
            ->update(['turn' => DB::raw('turn + 1'), 'tries' => DB::raw('tries + 1'), 'busy_until' => now()->addMinutes(self::MINUTES_HELD)]);

        return $isOurs === 1 ? ConnectImport::whereIn('state', ConnectImport::AT_WORK)->with(['source', 'mapping'])->find($import) : null;
    }

    /** @param  Builder<ConnectImport>  $its */
    private static function isFree(Builder $its): void
    {
        $its->whereNull('busy_until')->orWhere('busy_until', '<', now());
    }

    /** يُترك لمن يلي. ومن لم يُعطَ وقتَه كلَّه لا يُعدّ عليه أنه لم يتقدّم */
    private function leave(ConnectImport $import, bool $hadItsTime): void
    {
        ConnectImport::query()->whereKey($import->id)->where('turn', $import->turn)->update(['busy_until' => null, ...($hadItsTime ? [] : ['tries' => DB::raw('case when tries > 0 then tries - 1 else 0 end')])]);
    }

    private function reached(ConnectImport $import, string $mark, int $at): void
    {
        $this->write($import, static fn (ConnectImport $now) => $now->update(['done' => [...$now->done, $mark => $at], 'tries' => 0]));
    }

    /**
     * كلُّ ما يُكتب عن عملٍ جارٍ: يُقفل صفُّ الاستيراد أوّلاً، ومن أُخذ مكانُه أو غُيّر ما يحمله لا يكتب.
     *
     * @param  Closure(ConnectImport): mixed  $do
     */
    private function write(ConnectImport $import, Closure $do): void
    {
        $turn = $import->turn;
        DB::transaction(static function () use ($import, $do): void {
            $now = ConnectImport::lockForUpdate()->find($import->id);
            if ($now === null || $now->turn !== $import->turn || $now->state !== $import->state) throw new TakenOver;
            $do($now);
        }, 3);
        // ما كُتب قام. ومن أخذ العملَ بعده مباشرةً يمضي به وحدَه
        if ($import->refresh()->turn !== $turn) throw new TakenOver;
    }

    /** أما زال يجوز؟ يُسأل قبل كلِّ صفحة: قد تُطفأ القدرةُ أو يُنهى المصدرُ والملفُّ في وسطه */
    private function mayGoOn(ConnectImport $import): void
    {
        $isGiven = ConnectSource::query()->whereKey($import->connect_source_id)->where('company_id', $import->company_id)->where('state', ConnectSource::GIVEN)->exists();
        $why = $isGiven ? $this->gate->whyNot((string) $import->company_id) : null;
        if (! $isGiven || $why !== null) throw new FileRefused($isGiven ? 'center_' . $why : 'source_ended');
    }

    /** من طلبه ما زال يعمل هنا، ويحمل حقَّ المصادر، ويقرأ ما الملفُّ عنه */
    private function isStillAllowed(ConnectImport $import, ?ConnectImport $about = null): void
    {
        $isALook = $import->state === ConnectImport::LOOKING;
        $by = User::query()->find($isALook ? $import->looked_by : ($import->state === ConnectImport::TAKING ? $import->taken_by : $import->undone_by));
        if ($by === null || ! $by->isActive() || ! Keepers::holds($by, (string) $import->company_id) || (! $isALook && ! WhoSees::whatItIsAbout($by, $about ?? $import))) throw new FileRefused('not_allowed_any_more');
    }

    /** بين صفحةٍ وصفحة: ما بقي وقتٌ لأخرى */
    private static function hasTime(): void
    {
        if (Ceiling::isOver()) throw new FileRefused(FileRefused::TOO_LONG);
    }

    /**
     * @param  list<array{id: int, source: string, key: string, day: string, state: ?int}>  $page
     * @return list<string>
     */
    private function heldBy(ConnectImport $import, string $dataset, array $page): array
    {
        $why = [];
        if ($page !== []) foreach ($this->holders as $holder) if ($holder->among((string) $import->company_id, $dataset, $page) !== []) $why[] = $holder->why();

        return $why;
    }

    private function sourceOf(ConnectImport $import): ConnectSource
    {
        return $import->source ?? throw new FileRefused('source_ended');
    }

    private static function how(ConnectImport $import): Taking
    {
        return new Taking(Taking::FILE, FileSources::PROVIDER . ':' . $import->format, Format::VERSION, (string) $import->id);
    }

    /** @return array{rows_fresh: int, rows_same: int} ما يُعرف متى توقّف العمل */
    public static function counted(ConnectImport $import): array
    {
        $fresh = $import->rows()->where('was', ConnectImportRow::FRESH)->count();

        return ['rows_fresh' => $fresh, 'rows_same' => max(0, $import->rows_read - $import->rows_refused - $fresh - $import->rows_changed - $import->rows_older)];
    }

    /** @return list<string> */
    private function datasetsOf(ConnectImport $import): array
    {
        return array_values($import->rows()->where('was', '<>', ConnectImportRow::REFUSED)->distinct()->orderBy('dataset')->pluck('dataset')->all());
    }

    /**
     * ما كُتب قبل أن ينقطع يبقى كما كان حينها، ويُحدَّث منه ما قيل عن لحظةٍ لا تسبق لحظتَه.
     *
     * @param  list<array{key: string, met_key: string, line: int, was: string, revision: ?int, said_at: string}>  $rows
     * @param  array<string, mixed>  $its  ما هو واحدٌ فيها كلِّها
     */
    private static function keep(array $rows, array $its): void
    {
        foreach (array_chunk($rows, 500) as $some) {
            $there = ConnectImportRow::query()->where('connect_import_id', $its['connect_import_id'])->where('dataset', $its['dataset'])->whereIn('met_key', array_column($some, 'met_key'))->pluck('said_at', 'met_key');
            $some = array_filter($some, static fn (array $one): bool => ! isset($there[$one['met_key']]) || CarbonImmutable::parse((string) $there[$one['met_key']], 'UTC')->format(Reads::MOMENT) <= $one['said_at']);
            if ($some !== []) DB::table('connect_import_rows')->upsert(array_map(static fn (array $one): array => $its + $one, array_values($some)), ['connect_import_id', 'dataset', 'met_key'], ['revision', 'said_at']);
        }
    }

    /**
     * @param  list<array{0: ?string, 1: int, 2: string, 3: ?string}>  $refused
     * @param  array<string, mixed>  $its
     */
    private static function keepRefused(array $refused, array $its): void
    {
        foreach (array_chunk($refused, 500) as $some) {
            DB::table('connect_import_rows')->insert(array_map(static fn (array $one): array => $its + ['key' => $one[0], 'line' => $one[1], 'was' => ConnectImportRow::REFUSED, 'why' => mb_substr($one[2], 0, 40), 'field' => $one[3] === null ? null : mb_substr($one[3], 0, 80)], $some));
        }
    }

    /** @param  array<string, mixed>  $after */
    private static function told(string $action, ConnectImport $import, ConnectSource $source, string $by, array $after): void
    {
        hub_audit($action, Keepers::MODULE, null, $source->name, ['user_id' => $by, 'company_id' => (string) $import->company_id, 'after' => ['import' => (int) $import->id, 'source' => (string) $source->id, ...$after]]);
    }
}
