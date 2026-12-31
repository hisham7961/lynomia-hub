<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Written\Digits;
use App\Support\Connect\Life\Keepers;
use App\Support\Fabric\Intake\Persons;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ما يفعله شخصٌ بملفّ: يحضره، ويقول ما تعنيه أعمدتُه، ويُدخله، ويسترجعه، أو يتركه. والعملُ نفسُه ينفّذه {@see Takes}: هنا
 * للصغير، وفي الأمر المجدول لما هو أكبر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Imports.php
 */
final readonly class Imports
{
    public const AUDIT_BROUGHT = 'إحضار ملف لمصدر';

    public const AUDIT_ANEW = 'إعادة فحص ملف مصدر';

    public const AUDIT_LET_GO = 'ترك ملف مصدر';

    /** كذا ملفّاً لشركةٍ تنتظر معاً، كلٌّ منها مختومٌ على القرص */
    public const MOST_WAITING = 20;

    /** ما هو أصغرُ يُنجز ومن أحضره ينتظر، وكم ينتظر. وما هو أكبرُ أو أبطأُ يحمله الأمرُ المجدول */
    private const SMALL_BYTES = 512 * 1024;

    private const SECONDS_TO_WAIT = 20;

    /** بهذا القدر يُعرف في الطلب نفسِه أيقوم على ما جاء به شيء. وما هو أكبرُ يُنظر فيه حيث يُسترجع */
    private const FEW_ROWS = 5_000;

    /** ما دام يُدخَل يبقى يوماً، ليُستأنف ما انقطع */
    private const HOURS_WHILE_TAKING = 24;

    /** ما على القرص بلا استيرادٍ يذكره، بعد كذا */
    private const HOURS_LOST = 48;

    private const LEAST_WORDS = 3;

    /** يومٌ أو يومان بلا فواصل، ومعهما ساعة: `20260131` و`31012026` و`20260131093000` */
    private const DAYS = '/^(?:(?:19|20)\d\d(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])|(?:0[1-9]|[12]\d|3[01]){2}(?:19|20)\d\d){1,2}(?:(?:[01]\d|2[0-3])(?:[0-5]\d){0,2})?$/D';

    public function __construct(private ForAWhile $files, private Takes $takes, private ShapeDesk $shapes, private SaysWhetherToRead $gate) {}

    /**
     * @param  array{name: string, extension: string, bytes: int, sha256: string, path: string}  $file  كما فحصه البابُ
     * @param  array<string, mixed>  $told  `kind` و`letters` و`headings_at` و`sheet` و`given` و`account`
     *
     * @throws ImportRefused|FileRefused
     */
    public function bring(ConnectSource $source, User $by, array $file, array $told = []): ConnectImport
    {
        $company = (string) $source->company_id;
        $this->mayWork($company);
        if (ConnectImport::query()->where('company_id', $company)->whereNotNull('file_path')->count() >= self::MOST_WAITING) throw new ImportRefused('too_many_waiting');

        $letters = $file['extension'] === Format::XLSX ? null : LettersOfAFile::of($file['path'], is_string($told['letters'] ?? null) ? $told['letters'] : null);
        $format = Format::of($file['path'], $file['extension'], $letters);
        if ($format !== Format::XLSX && $letters === null) throw new ImportRefused('letters_unknown');

        $path = $this->files->put($company, $file['path']);
        try {
            return DB::transaction(function () use ($source, $by, $file, $told, $company, $format, $letters, $path): ConnectImport {
                $import = ConnectImport::query()->create([
                    'company_id' => $company, 'connect_source_id' => $source->id, 'file_name' => self::nameOf($file['name']), 'file_sha256' => $file['sha256'], 'file_bytes' => $file['bytes'], 'format' => $format,
                    'letters' => $format === Format::XLSX ? null : $letters, 'file_path' => $path, 'kept_until' => now()->addMinutes(ForAWhile::MINUTES), 'told' => self::said($told), 'state' => ConnectImport::LOOKING,
                    'brought_by' => $by->id, 'looked_by' => $by->id, 'looked_at' => now(),
                ]);
                self::told(self::AUDIT_BROUGHT, $import, $by, ['format' => $format]);

                return $import;
            });
        } catch (\Throwable $why) {
            $this->files->clear($path);

            throw $why;
        }
    }

    /** يفعل ما ينتظره الاستيرادُ الآن حيث هو صغير. ويعود به كما صار */
    public function now(ConnectImport $import): ConnectImport
    {
        if ($import->file_bytes <= self::SMALL_BYTES) $this->takes->carryOn((int) $import->id, self::SECONDS_TO_WAIT, isLast: false);

        return $import->refresh();
    }

    /**
     * يُنظر فيه ثانيةً بما قيل منذ ذلك: نوعٌ آخر، أو سطرٌ آخرُ للعناوين، أو الحسابُ المقصود.
     *
     * @param  array<string, mixed>  $told  يحلّ محلَّ ما قيل من قبل، وما ذُكر فارغاً (null) يُنسى
     */
    public function lookAgain(ConnectImport $import, User $by, array $told, ?ConnectMapping $mapping = null): ConnectImport
    {
        $this->mayWork((string) $import->company_id);

        return $this->changing($import, [ConnectImport::LOOKED], static function (ConnectImport $now) use ($by, $told, $mapping): void {
            if ($now->file_path === null || $now->kept_until?->isPast() === true) throw new ImportRefused('no_longer_there');

            $isReadOtherwise = array_intersect_key($told, ['kind' => true, 'headings_at' => true, 'sheet' => true]) !== [];
            $now->update([
                'told' => [...array_diff_key($now->told, $told), ...self::said($told)], 'connect_mapping_id' => $mapping->id ?? ($isReadOtherwise ? null : $now->connect_mapping_id), 'looked_digest' => null, 'state' => ConnectImport::LOOKING, 'state_why' => null,
                'looked_by' => $by->id, 'looked_at' => now(), 'kept_until' => now()->addMinutes(ForAWhile::MINUTES),
            ]);
            // شكلٌ أُكّد له سطرُه في السجلّ
            if ($mapping === null) self::told(self::AUDIT_ANEW, $now, $by, ['told' => array_values(array_diff(array_keys($told), ['given']))]);
        });
    }

    /**
     * اسمُ الملفّ بلا رقم بطاقةٍ ولا ما يُوصَل به إلى أحد. وكثيراً ما يحمل رقمَ الحساب، والجدولُ لا يقول أيُّ رقمٍ هو: فما طال
     * من أرقامه وليس يوماً ولا ساعةً يبقى آخرُه. وما فُصلت خاناتُه يذهب متى قُرئ الكشفُ وعُرف حسابُه ({@see Looks})
     */
    private static function nameOf(string $name): string
    {
        // قبل القصّ لا بعده: PHP 8.2 يترك البايتَ المعطوبَ كما هو، فيسقط ما يقرأ بعده الاسمَ كلَّه
        $name = mb_scrub($name, 'UTF-8');
        $end = preg_match('/\.[A-Za-z0-9]{1,5}$/D', $name, $found) === 1 ? $found[0] : '';
        $said = Persons::withoutThem(Unwelcome::without(mb_substr($name, 0, mb_strlen($name) - strlen($end))), isNumber: true);
        $said = preg_replace_callback('/[0-9٠-٩۰-۹]{7,}/u', static fn (array $one): string => preg_match(self::DAYS, $digits = Digits::of($one[0])) === 1 ? $one[0] : '****' . substr($digits, -4), $said) ?? $said;

        return mb_substr($said, 0, 255 - strlen($end)) . $end;
    }

    /** @param  array<string, mixed>  $told */
    public function readBy(ConnectImport $import, User $by, string $name, string $kind, Shape $shape, array $told, ?ConnectMapping $instead): ConnectImport
    {
        $this->mayWork((string) $import->company_id);
        if ($import->state !== ConnectImport::LOOKED || Format::isAStatement($import->format)) throw new ImportRefused('not_now');
        if (Kinds::find($kind)?->dataset !== $shape->dataset) throw new ImportRefused('kind_unknown');
        if (Shape::digestOf($shape->headings) !== Shape::digestOf($import->found['headings'] ?? [])) throw new ImportRefused('shape_of_another_table');

        return $this->lookAgain($import, $by, $told, $this->shapes->confirm((string) $import->company_id, $by, $name, $kind, $shape, $instead));
    }

    /**
     * @param  string  $digest  بصمةُ ما عُرض على الشخص
     * @param  list<string>  $acknowledged  ما يُدخَل رغمه
     */
    public function take(ConnectImport $import, User $by, string $digest, array $acknowledged, ?string $because): ConnectImport
    {
        $this->mayWork((string) $import->company_id);

        try {
            return $this->changing($import, [ConnectImport::LOOKED, ConnectImport::STOPPED], static function (ConnectImport $now) use ($by, $digest, $acknowledged, $because): void {
                if ($now->looked_digest === null || ! hash_equals($now->looked_digest, $digest)) throw new ImportRefused($now->looked_digest === null ? 'something_stops_it' : 'looked_at_meanwhile');
                if ($now->file_path === null || $now->kept_until?->isPast() === true) throw new ImportRefused('no_longer_there');
                self::isAlone($now);

                $asked = Looks::asked($now->found['findings'] ?? []);
                $because = Str::squish((string) $because);
                if (array_diff($asked, $acknowledged) !== []) throw new ImportRefused('not_acknowledged');
                if ($asked !== [] && mb_strlen($because) < self::LEAST_WORDS) throw new ImportRefused('without_a_reason');

                $now->update([
                    'state' => ConnectImport::TAKING, 'state_why' => null, 'taken_key' => ConnectImport::onceKey((string) $now->connect_source_id, (string) $now->dataset, $now->file_sha256),
                    'taken_by' => $by->id, 'taken_at' => now(), 'kept_until' => now()->addHours(self::HOURS_WHILE_TAKING),
                    'told' => [...$now->told, ...($asked === [] ? [] : ['acknowledged' => $asked, 'because' => mb_substr($because, 0, 500)])],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ImportRefused('brought_before');
        }
    }

    /**
     * @param  list<int>  $with  ملفّاتٌ عُرضت عليه أنّ هذا لا يُسترجع إلا معها فقبل ({@see Together})
     */
    public function undo(ConnectImport $import, User $by, ?string $because, array $with = []): ConnectImport
    {
        $this->mayWork((string) $import->company_id);
        $because = Str::squish((string) $because);
        if (mb_strlen($because) < self::LEAST_WORDS) throw new ImportRefused('without_a_reason');

        $ways = null;
        try {
            return $this->changing($import, [ConnectImport::TAKEN, ConnectImport::STOPPED], function (ConnectImport $now) use ($by, $because, $with, &$ways): void {
                self::isAlone($now);
                // ما بدأ مع غيره يتمّ معه
                $begun = Takes::hasBegunToGo($now) ? array_values(array_map(intval(...), $now->done[Takes::WITH] ?? [])) : [];
                $all = array_values(array_unique([...$begun, ...$with]));
                sort($all);
                $those = $this->takes->those($now, $all);
                $isStill = count($those) === count($all) && Arr::every($those, static fn (ConnectImport $one): bool => in_array($one->state, [ConnectImport::TAKEN, ConnectImport::STOPPED], true) || in_array((int) $one->id, $begun, true));
                // لا يُسترجع معه إلا ما عُرض، وما زال يلزم
                $together = $this->takes->together($now, self::FEW_ROWS);
                $isShown = $with === [] || (array_diff($with, ...array_values($now->found['ways'] ?? [[]])) === [] && ($now->rows_read > self::FEW_ROWS || ! $together->isEnough($begun)));
                if (! $isStill || ! $isShown) throw new ImportRefused('looked_at_meanwhile');
                foreach ($those as $one) WhoSees::whatItIsAbout($by, $one) || throw new ImportRefused('no_permission_for_it');

                foreach ([$now, ...$those] as $one) {
                    $but = array_values(array_diff([(int) $now->id, ...$all], [(int) $one->id]));
                    if ($one->rows_read <= self::FEW_ROWS && $this->takes->restsOn($one, $but) !== []) throw new ImportRefused('something_rests_on_it');
                }
                if (! $together->isEnough($all)) {
                    $ways = $together->ways($begun);

                    throw new ImportRefused('others_say_one_like_it');
                }

                $now->update([
                    'done' => [...array_filter($now->done, static fn (string $one): bool => ! str_contains($one, ':') || str_starts_with($one, 'undone:'), ARRAY_FILTER_USE_KEY), ...($all === [] ? [] : [Takes::WITH => $all])],
                    'undone_from' => $now->state, 'state' => ConnectImport::UNDOING, 'state_why' => null, 'undone_by' => $by->id, 'undone_at' => now(), 'undone_because' => mb_substr($because, 0, 500), 'kept_until' => $now->file_path === null ? null : now()->addHours(self::HOURS_WHILE_TAKING),
                ]);
            });
        } catch (ImportRefused $why) {
            // عُرف مع أيِّ ملفّاتٍ يُسترجع: يُحفظ ليُعرض
            if ($why->problems === ['others_say_one_like_it'] && $ways !== null) $this->changing($import, [ConnectImport::TAKEN, ConnectImport::STOPPED], static function (ConnectImport $now) use ($ways): void {
                $now->update(['found' => [...$now->found, ...$ways]]);
            });

            throw $why;
        }
    }

    public function letGo(ConnectImport $import, User $by): ConnectImport
    {
        $import = $this->changing($import, [ConnectImport::LOOKING, ConnectImport::LOOKED], static function (ConnectImport $now) use ($by): void {
            $now->update(Takes::letGo('not_wanted'));
            self::told(self::AUDIT_LET_GO, $now, $by, []);
        });
        $this->files->drop($import);

        return $import;
    }

    /** ملفّاتٌ لم يُدخلها أحدٌ في وقتها تُمحى أيّاً كان ما تنتظره، ومعها ما على القرص ولا يذكره استيراد */
    public function sweep(): int
    {
        $gone = 0;
        $late = ConnectImport::whereNotNull('file_path')->where(static fn ($its) => $its->where('kept_until', '<', now())->orWhere(static fn ($over) => $over->whereNull('kept_until')->whereNotIn('state', ConnectImport::AT_WORK)))->orderBy('id')->limit(200)->get();
        foreach ($late as $import) {
            try {
                if ($import->kept_until !== null) $import = $this->changing($import, [$import->state], static function (ConnectImport $now): void {
                    // أُجّل في هذه الأثناء، أو في يد من يحمله
                    if ($now->kept_until?->isPast() !== true || $now->busy_until?->isFuture() === true) throw new ImportRefused('not_now');
                    $now->update(match (true) {
                        in_array($now->state, [ConnectImport::LOOKING, ConnectImport::LOOKED], true) => Takes::letGo('not_taken_in_time'),
                        // الاسترجاعُ لا يحتاج الملفّ
                        $now->state === ConnectImport::UNDOING => ['kept_until' => null],
                        default => ['state' => ConnectImport::STOPPED, 'state_why' => 'no_longer_there', 'taken_key' => null, 'kept_until' => null, ...Takes::counted($now)],
                    });
                });
            } catch (ImportRefused) {
                continue;
            }
            if ($this->files->drop($import)) $gone++;
        }

        foreach ($this->files->olderThan(self::HOURS_LOST) as $path) {
            if (ConnectImport::query()->where('file_path', $path)->doesntExist() && $this->files->clear($path)) $gone++;
        }

        return $gone;
    }

    /**
     * ملفٌّ واحدٌ للمصدر في وقته: ما يجده التالي يقوم على ما جاء به الذي قبله. ويُقفل المصدرُ قبل أن يُقرأ ما عداه.
     *
     * @throws ImportRefused
     */
    private static function isAlone(ConnectImport $import): void
    {
        $source = ConnectSource::query()->where('company_id', $import->company_id)->lockForUpdate()->find($import->connect_source_id);
        if ($source?->state !== ConnectSource::GIVEN) throw new ImportRefused('source_ended');
        if (ConnectImport::query()->where('connect_source_id', $source->id)->whereKeyNot($import->id)->whereIn('state', [ConnectImport::TAKING, ConnectImport::UNDOING])->exists()) throw new ImportRefused('another_is_being_taken');
    }

    /**
     * يُقفل الاستيرادُ أوّلاً ثم يُنظر في حاله، فلا يفعل اثنان به شيئين. وما كان يُعمل به لغير هذا لا يكتب بعده (`turn`).
     *
     * @param  list<string>  $states
     * @param  Closure(ConnectImport): void  $change
     */
    private function changing(ConnectImport $import, array $states, Closure $change): ConnectImport
    {
        return DB::transaction(static function () use ($import, $states, $change): ConnectImport {
            $now = ConnectImport::where('company_id', $import->company_id)->lockForUpdate()->find($import->id);
            if ($now === null || ! in_array($now->state, $states, true)) throw new ImportRefused('not_now');

            $change($now);
            $now->update(['turn' => $now->turn + 1, 'tries' => 0, 'busy_until' => null]);

            return $now->refresh();
        }, 3);
    }

    private function mayWork(string $company): void
    {
        $why = $this->gate->whyNot($company);
        if ($why !== null) throw new ImportRefused('center_' . $why);
    }

    /**
     * ما قاله شخصٌ عن ملفّ، ولا شيءَ غيرُه.
     *
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private static function said(array $told): array
    {
        return array_filter([
            'kind' => Kinds::find(is_string($told['kind'] ?? null) ? $told['kind'] : null)?->key, 'headings_at' => is_int($told['headings_at'] ?? null) ? $told['headings_at'] : null, 'sheet' => is_int($told['sheet'] ?? null) ? $told['sheet'] : null,
            'account' => is_string($told['account'] ?? null) ? $told['account'] : null,
            'given' => is_array($told['given'] ?? null) ? array_map(static fn (string $one): string => mb_substr(trim($one), 0, 200), array_filter($told['given'], is_string(...))) : null,
        ], static fn (mixed $one): bool => $one !== null);
    }

    /** @param  array<string, mixed>  $after */
    private static function told(string $action, ConnectImport $import, User $by, array $after): void
    {
        hub_audit($action, Keepers::MODULE, null, $import->source?->name, ['user_id' => (string) $by->id, 'company_id' => (string) $import->company_id, 'after' => ['import' => (int) $import->id, 'source' => (string) $import->connect_source_id, ...$after]]);
    }
}
