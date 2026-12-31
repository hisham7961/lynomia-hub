<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Bank\OneAfterAnother;
use App\Support\Connect\Files\Bank\Section;
use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Shapes\Proposal;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Shapes\Sides;
use App\Support\Connect\Files\Written\Heard;
use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Keep\Retention;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;

/**
 * **ينظر في ملفٍّ ويقول ما فيه وما الغريبُ فيه، ولا يُدخل شيئاً.**
 *
 * ما يجده يوقف الملفّ، أو يُسأل عنه من أحضره، أو يُقال وحسب. ورصيدٌ لا يوافق حركاته يُسأل عنه: قد يخطئ البنك، ولا يقول ذلك إلا
 * من يعرف الحساب. وبصمةُ ما وُجد هي ما يُقبل عليه الملفّ، فلا يعتمد أحدٌ غيرَ ما رآه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Looks.php
 */
final readonly class Looks
{
    public const STOPS = 'stops';

    public const ASKS = 'asks';

    public const SAYS = 'says';

    /** كلُّ ما قد يوجد وما يفعله. وجملُه مجموعةُ `findings` في `file_words.php` */
    public const FINDINGS = [
        'shape_needed' => self::STOPS, 'headings_changed' => self::STOPS, 'told_missing' => self::STOPS, 'several_accounts' => self::STOPS, 'another_account' => self::STOPS, 'brought_before' => self::STOPS,
        'nothing_can_be_taken' => self::STOPS, 'days_by_other_columns' => self::STOPS,
        'does_not_fit' => self::ASKS, 'balances_break' => self::ASKS, 'does_not_go_on' => self::ASKS, 'lines_refused' => self::ASKS, 'account_of_another_source' => self::ASKS, 'account_written_otherwise' => self::ASKS, 'more_follows' => self::ASKS, 'something_comes_before' => self::ASKS,
        // قولان في الملفّ نفسِه أو بينه وبين ما دخل قبله: لا يُختار بينهما بلا سؤال
        'alike_but_apart' => self::ASKS, 'may_be_another' => self::ASKS, 'number_on_another_day' => self::ASKS, 'sign_against_its_name' => self::ASKS, 'direction_not_read' => self::ASKS, 'minus_is_a_return' => self::ASKS, 'minus_is_what_went' => self::ASKS,
        'costs_without_their_sign' => self::ASKS,
        'another_currency' => self::ASKS, 'number_used_again' => self::ASKS, 'number_with_another_balance' => self::ASKS, 'fee_with_a_minus' => self::ASKS, 'statements_overlap' => self::ASKS, 'stand_under_another_number' => self::ASKS, 'changes_what_stands' => self::ASKS, 'other_sheets' => self::ASKS,
        'days_another_way' => self::ASKS, 'days_either_way' => self::ASKS, 'amounts_another_way' => self::ASKS, 'amounts_either_way' => self::ASKS,
        'not_checked' => self::SAYS, 'no_account_named' => self::SAYS, 'days_between' => self::SAYS, 'already_there' => self::SAYS, 'several_currencies' => self::SAYS, 'cards_left_out' => self::SAYS, 'columns_not_read' => self::SAYS,
        'parts_do_not_fit' => self::SAYS, 'lines_do_not_add_up' => self::SAYS, 'older_than_what_stands' => self::SAYS,
    ];

    /** كذا من أوّل الأسطر تحسم معنى الأعمدة */
    private const SAMPLE = 500;

    /** في كذا ممّا أُدخل آخراً يُنظر أين وقف الجدول */
    private const PLACES = 3;

    public function __construct(private Readings $readings, private Stands $stands, private ShapeDesk $shapes, private Reads $reads, private Retention $retention) {}

    /**
     * @return array<string, mixed> ما يُكتب عن الاستيراد
     *
     * @throws FileRefused
     */
    public function at(ConnectImport $import, ConnectSource $source, string $path): array
    {
        return Format::isAStatement($import->format) ? $this->atStatements($import, $source, $path) : $this->atATable($import, $source, $path);
    }

    /** @return array<string, mixed> */
    private function atStatements(ConnectImport $import, ConnectSource $source, string $path): array
    {
        $reading = $this->readings->of($import, $source, $path, null);
        $all = $reading->sections();
        $accounts = [];
        foreach ($all as $section) $accounts[$section->digest ?? ''] ??= ['account' => $section->digest, 'hint' => $section->hint, 'currency' => $section->currency];

        // كثيراً ما يحمل اسمُ الملفّ رقمَ الحساب، ويراه من لا يقرأ البنوك
        $name = ['file_name' => mb_substr($reading->without($import->file_name), 0, 255)];

        $wanted = $import->told['account'] ?? null;
        if (count($accounts) > 1 && ! isset($accounts[$wanted])) {
            return [...$name, ...$this->told($import, 'movements', 'bank', null, ['accounts' => array_values($accounts)], [self::finding('several_accounts', ['accounts' => count($accounts)])])];
        }

        $seen = $this->seen($reading, $source);
        $sections = array_values(count($accounts) > 1 ? array_filter($all, static fn (Section $one): bool => $one->digest === $wanted) : $all);
        $its = $sections[0] ?? null;
        $from = min(array_filter(array_map(static fn (Section $one): ?string => $one->from, $sections)) ?: [null]);
        $to = max(array_filter(array_map(static fn (Section $one): ?string => $one->to, $sections)) ?: [null]);
        $rows = $seen->told();
        $findings = [
            ...$this->ofTheAccount($its, $source), ...$this->ofTheBalances($sections, $reading->repeated() > 0), ...$this->ofItsNeighbours($sections, $source), ...$this->ofTheRows($rows, $source),
            ...($reading->repeated() === 0 ? [] : [self::finding('statements_overlap', ['rows' => $reading->repeated()])]),
            ...$this->ofWhatStands($seen, $reading, Arr::every($sections, static fn (Section $one): bool => $one->fits() === true)),
            ...$this->ofWhatLooksTheSame($import, 'movements', $seen, $reading, new Touching($source, $import, $this->stands), $sections),
        ];

        return [
            ...$name, ...$this->told($import, 'movements', 'bank', null, ['accounts' => array_values($accounts), 'sections' => array_map(static fn (Section $one): array => $one->told(), $sections), 'seen' => $rows], $findings),
            'account_digest' => $its?->digest, 'account_hint' => $its?->hint, 'covers_from' => $from, 'covers_to' => $to,
        ];
    }

    /** @return array<string, mixed> */
    private function atATable(ConnectImport $import, ConnectSource $source, string $path): array
    {
        $company = (string) $source->company_id;
        $told = ['headings_at' => $import->told['headings_at'] ?? null, 'sheet' => $import->told['sheet'] ?? null];
        $kind = Kinds::find($import->told['kind'] ?? null);
        $mapping = $import->connect_mapping_id === null ? null : $this->shapes->find($company, $import->connect_mapping_id);
        // شكلٌ قيل لهذا الملفّ يُقرأ به من حيث رآه من قاله
        $head = $mapping === null ? $this->head($import, $source, $path, $told, $kind?->key) : Format::head($import->format, $path, $import->found);
        ['headings' => $headings, 'line' => $line, 'sheet' => $sheet] = $head;
        $at = ['headings_at' => $line, 'sheet' => $sheet];
        $sample = [];
        foreach (Format::reader($import->format, $at)->rows($path) as $cells) {
            $sample[] = $cells;
            if (count($sample) === self::SAMPLE) break;
        }

        $proposal = new Proposal($headings, $sample);
        $mapping ??= $this->shapes->knownBy($import, $headings, $kind?->key);
        $changed = null;
        if ($mapping === null && $kind === null) {
            $last = ConnectImport::query()->where('connect_source_id', $source->id)->where('state', ConnectImport::TAKEN)->whereNotNull('connect_mapping_id')->orderByDesc('taken_at')->orderByDesc('id')->first();
            $changed = $last === null ? null : $this->standing($company, (int) $last->connect_mapping_id);
        } elseif ($mapping !== null && array_diff(Shape::of($mapping->body)->used(), $headings) !== []) {
            [$changed, $mapping] = [$mapping, null];
        }

        $about = ['headings' => $headings, ...$at, 'left_out' => $proposal->leftOut()];
        if ($mapping === null) {
            $like = $changed === null ? $this->shapes->like($company, $headings, $kind?->key) : null;
            $kind ??= Kinds::find($changed->kind ?? $like->kind ?? null) ?? $proposal->likeliest();

            return $this->told($import, $kind?->dataset, $kind?->key, null, [...$about, ...$this->proposed($proposal, $kind, $changed ?? $like, $told['sheet'], $source, $changed === null)], [$changed === null ? self::finding('shape_needed') : self::finding('headings_changed', self::changes($changed, $headings))]);
        }

        $shape = Shape::of($mapping->body);
        $missing = array_values(array_diff($shape->asked(), array_keys(array_filter($import->told['given'] ?? [], static fn (mixed $one): bool => is_string($one) && trim($one) !== ''))));
        if ($missing !== []) return $this->told($import, $shape->dataset, $mapping->kind, $mapping, [...$about, 'asked' => $shape->asked()], [self::finding('told_missing', ['fields' => $missing])]);

        $sides = new Sides($shape);
        // معنى السالب في عمودٍ يقوله العمودُ كلُّه، فيُعرف قبل أن تُقرأ الأسطر
        if ($sides->isToldByColumns()) foreach (Format::reader($import->format, $at)->rows($path) as $on => $cells) $sides->hear($cells, $on);
        $at['sides'] = $about['sides'] = $sides->told();
        $reading = $this->readings->of($import, $source, $path, $shape, $at);
        $heard = new Heard(Proposal::columnsOf($shape, true), Proposal::columnsOf($shape, false));
        $seen = $this->seen($reading, $source, static function (array $cells, int $on) use ($heard, $sides): void {
            $heard->hear($cells);
            if (! $sides->isToldByColumns()) $sides->hear($cells, $on);
        });
        $rows = $seen->told();
        // تقول أرصدتُه أين يبدأ وأين ينتهي. وحيث يجاوره ملفٌّ في يومٍ يُقرأ ثانيةً وقد عُرف ما ليس منه
        [$its, $touching] = [$seen->stretch(), new Touching($source, $import, $this->stands)];
        if ($its !== null && ($touching->takenBy($its, [$its]) !== [] || $touching->doubtedOf($its) !== [])) {
            $at['stretch'] = $its;
            $reading = $this->readings->of($import, $source, $path, $shape, $at);
            $seen = $this->seen($reading, $source);
            $rows = $seen->told();
        }
        if ($its !== null) $about['stretch'] = $its;
        $break = $seen->balancesBreak();
        // ورقةٌ اختارها شخصٌ مع معنى الأعمدة لا يُسأل عنها كلَّ شهر
        $others = $shape->sheet !== null && $shape->sheet === $sheet ? [] : Format::otherSheets($import->format, $path, $told, $sheet);
        $unread = array_values(array_diff($headings, $shape->used(), $proposal->leftOut()));
        $findings = [
            ...$this->ofTheRows($rows, $source),
            ...($break === null ? [] : [self::finding('balances_break', $break)]),
            ...($seen->linesOff() === 0 ? [] : [self::finding('lines_do_not_add_up', ['lines' => $seen->linesOff()])]),
            ...$this->ofTheWays($import, $source, $mapping, $shape, $proposal, $heard),
            ...$this->ofTheSides($import, $source, $mapping, $sides, $seen), ...$this->ofWhatStands($seen, $reading, false), ...$this->ofWhatLooksTheSame($import, $shape->dataset, $seen, $reading, $touching, $its === null ? [] : [$its]), ...$this->ofTheirColumns($import, $source, $shape, $seen),
            ...($others === [] ? [] : [self::finding('other_sheets', ['sheets' => $others])]),
            ...($proposal->leftOut() === [] ? [] : [self::finding('cards_left_out', ['columns' => $proposal->leftOut()])]),
            ...($unread === [] ? [] : [self::finding('columns_not_read', ['columns' => $unread])]),
        ];

        return [...$this->told($import, $shape->dataset, $mapping->kind, $mapping, [...$about, 'asked' => $shape->asked(), 'seen' => $rows], $findings), 'covers_from' => $rows['from'], 'covers_to' => $rows['to']];
    }

    /**
     * أين يقف الجدول: حيث قال شخصٌ عن هذا الملفّ. وإن لم يقل فحيث وقف فيما أُدخل قبله من هذا المصدر، ما دامت عناوينُه تقف هناك.
     * وإلا فأوّلُ ما يبدو عناوين. فلا يُقال المكانُ كلَّ شهر، ولا يُقرأ ملفٌّ طالت مقدّمتُه من سطرٍ غيرِ سطره.
     *
     * @param  array{headings_at: ?int, sheet: ?int}  $told
     * @return array{line: ?int, sheet: ?int, headings: list<string>}
     */
    private function head(ConnectImport $import, ConnectSource $source, string $path, array $told, ?string $kind): array
    {
        $places = [];
        if (array_filter($told) === []) {
            foreach (ConnectImport::query()->where('connect_source_id', $source->id)->where('format', $import->format)->where('state', ConnectImport::TAKEN)->orderByDesc('taken_at')->orderByDesc('id')->limit(self::PLACES)->get() as $before) {
                ['headings_at' => $line, 'sheet' => $sheet] = $before->found + ['headings_at' => null, 'sheet' => null];
                if ($line !== null) $places += ["{$sheet}:{$line}" => ['headings_at' => $line, 'sheet' => $sheet], "{$sheet}:" => ['headings_at' => null, 'sheet' => $sheet]];
            }
        }
        foreach ($places as $place) {
            try {
                $head = Format::head($import->format, $path, $place);
            } catch (FileRefused) {
                continue;
            }
            if ($this->shapes->knownBy($import, $head['headings'], $kind) !== null) return $head;
        }

        return Format::head($import->format, $path, $told);
    }

    private function seen(Reading $reading, ConnectSource $source, ?Closure $hears = null): Seen
    {
        $seen = new Seen($source, $this->stands, $this->reads, $this->retention);
        foreach ($reading->rows($hears) as $found) $seen->hear($found);

        return $seen;
    }

    /**
     * كيف يوافق الملفُّ ما دخل قبله، بعد أن مرّت صفوفُه كلُّها.
     *
     * @param  bool  $fits  أيبلغ كلُّ كشفٍ منه رصيدَه الأخير، فيكون رقمٌ استُعمل ثانيةً حركةً مستقلّة
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofWhatStands(Seen $seen, Reading $reading, bool $fits): array
    {
        [$again, $others, $near] = [$reading->numberedAgain(), $seen->underOtherNumbers(), $reading->numberedNear()];

        return [
            ...($fits || $again['rows'] === 0 ? [] : [self::finding('number_used_again', ['rows' => $again['rows'], 'at' => $again['line']])]),
            ...($near['rows'] === 0 ? [] : [self::finding('number_on_another_day', ['rows' => $near['rows'], 'at' => $near['line']])]),
            ...($seen->apart() === 0 ? [] : [self::finding('alike_but_apart', ['rows' => $seen->apart()])]),
            ...($seen->lessFees() === 0 ? [] : [self::finding('fee_with_a_minus', ['rows' => $seen->lessFees()])]),
            ...($seen->costsWithoutTheirSign() === 0 ? [] : [self::finding('costs_without_their_sign', ['rows' => $seen->costsWithoutTheirSign()])]),
            ...($others === 0 ? [] : [self::finding('stand_under_another_number', ['rows' => $others])]),
            ...($seen->changes() === 0 ? [] : [self::finding('changes_what_stands', ['rows' => $seen->changes()])]),
        ];
    }

    /**
     * حركاتٌ بلا رقمٍ من البنك تشبه ما دخل من قبل فلا تُعدّ ثانية. لا يُترك شيءٌ منها بلا سؤالٍ إلا حيث توافق الأرصدةُ ما قيل عن
     * يومها، أو حيث هو الملفُّ نفسُه حرفاً بحرف (ويُقال ذلك: `brought_before`). ورصيدٌ عاد إلى ما كان لا يقول أيُّها هي
     * ({@see Seen::behind()} و{@see LookAlikes::unsure()}).
     *
     * @param  list<Section|array<string, mixed>>  $sections
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofWhatLooksTheSame(ConnectImport $import, string $dataset, Seen $seen, Reading $reading, Touching $touching, array $sections): array
    {
        if ($this->broughtBefore($import, $dataset) !== null) return [];

        $all = $seen->behind();
        foreach ($reading->unsure() as $day => $many) $all[$day] = max($all[$day] ?? 0, $many);
        foreach ($seen->madeThere() as $day => $many) if ($touching->agreesOn((string) $day, $sections) !== true) $all[$day] = ($all[$day] ?? 0) + $many;
        ksort($all);
        [$rows, $first] = [array_sum($all), array_key_first($all)];

        // وبعضُ البنوك تعيد أرقامَها: رقمٌ يقوم مثلُه في يومٍ لا يلتقي فيه رصيدُ الملفّ برصيد ما قبله
        ['rows' => $numbered, 'line' => $line] = $reading->numberedApart();
        foreach ($numbered > 0 ? [] : $seen->numberedThere() as $day => $one) if ($touching->agreesOn((string) $day, $sections) === false) [$numbered, $line] = [$numbered + $one['rows'], min($line ?? $one['at'], $one['at'])];

        return [
            ...($rows === 0 ? [] : [self::finding('may_be_another', ['rows' => $rows, 'day' => $first])]),
            ...($numbered === 0 ? [] : [self::finding('number_with_another_balance', ['rows' => $numbered, 'at' => $line])]),
        ];
    }

    /**
     * أيُّ جهةٍ يعنيها السالبُ في عمود الداخل أو الخارج، وهل فات عمودٌ يقول الجهة. ولا يُسأل عمّا تقوله الأرصدةُ بجانب الأسطر، ولا
     * عن بنكٍ أكّد شخصٌ من قبلُ أنه يكتب كلَّ خارجٍ بسالبه.
     *
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofTheSides(ConnectImport $import, ConnectSource $source, ConnectMapping $mapping, Sides $sides, Seen $seen): array
    {
        [$from, $to] = $sides->lines();
        if ($sides->returned() > 0) return $seen->balancesProve($from, $to) ? [] : [self::finding('minus_is_a_return', ['rows' => $sides->returned(), 'at' => $from])];
        if ($sides->allLess() > 0) {
            $isKnown = $seen->balancesProve($from, $to) || ConnectImport::query()->where('connect_source_id', $source->id)->where('connect_mapping_id', $mapping->id)->whereKeyNot($import->id)->where('state', ConnectImport::TAKEN)->orderByDesc('id')->limit(self::PLACES)->pluck('found')
                ->contains(static fn (mixed $found): bool => is_array($found) && ($found['sides'][Sides::OUT]['minus'] ?? 0) > 0 && ! Sides::isBack($found['sides']));

            return $isKnown ? [] : [self::finding('minus_is_what_went', ['rows' => $sides->allLess(), 'at' => $from])];
        }
        $columns = $sides->passedOver();

        return $columns === [] || $seen->allBalancesProve() ? [] : [self::finding('direction_not_read', ['columns' => $columns])];
    }

    /**
     * أيّامٌ قائمةٌ من جدولٍ قطّعها بطريقةٍ أخرى: بالحملة هناك، وبالحملة والبلد هنا. لا رقمَ من هذا هو رقمٌ من ذاك، فيقوم
     * كلاهما ويُقال اليومُ نفسُه مرّتين.
     *
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofTheirColumns(ConnectImport $import, ConnectSource $source, Shape $shape, Seen $seen): array
    {
        $cut = $shape->cut();
        if ($cut === null) return [];

        $plain = static fn (array $by): array => array_map(TableFile::plain(...), $by);
        [$rows, $columns] = [0, []];
        foreach ($this->stands->byShape($source, $import, $shape->dataset, $seen->days()) as $one) {
            $its = Shape::of($one['body'])->cut() ?? [];
            // الأعمدةُ نفسُها بأسماءٍ أخرى هي هي، إلا إن لم يوجد شيءٌ من الملفّ ثانية: حملةٌ برقمها هناك وباسمها هنا
            $isOther = array_diff_key($its, $cut) !== [] || array_diff_key($cut, $its) !== [] || ($plain($its) !== $plain($cut) && $seen->there($shape->dataset) === 0);
            if ($isOther) [$rows, $columns] = [$rows + $one['rows'], [...$columns, ...array_values($its)]];
        }

        return $rows === 0 ? [] : [self::finding('days_by_other_columns', ['rows' => $rows, 'columns' => array_values(array_unique(array_filter($columns)))])];
    }

    /**
     * أيوافق كلُّ يومٍ ومبلغٍ في الملفّ الطريقةَ التي تُقرأ بها؟ وما يُقرأ بطريقتين يُسأل عنه، إلا إن حسمه شخصٌ لهذا الملفّ
     * بعينه، أو دخل من هذا المصدر ملفٌّ قبله بالجدول نفسِه ولا شيءَ في أيّامه يخالف ذلك.
     *
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofTheWays(ConnectImport $import, ConnectSource $source, ConnectMapping $mapping, Shape $shape, Proposal $proposal, Heard $heard): array
    {
        $readBy = static fn () => ConnectImport::query()->where('connect_source_id', $source->id)->where('connect_mapping_id', $mapping->id);
        // من قال معنى أعمدة الأوّل سُئل يومَها عمّا بقي مفتوحاً
        $isNew = $readBy()->where('id', '<', $import->id)->doesntExist();
        $wasRead = $readBy()->whereKeyNot($import->id)->where('state', ConnectImport::TAKEN)->exists();
        $findings = [];

        foreach (['days' => $heard->days($shape->days), 'amounts' => $heard->amounts($shape->amounts)] as $what => $is) {
            $isSettled = $isNew ? count($proposal->possible($shape, $what === 'days')) > 1 : $wasRead && ! $is['is_odd'];
            if ($is['state'] === 'other' || ($is['state'] === 'either' && ! $isSettled)) $findings[] = self::finding($what . ($is['state'] === 'other' ? '_another_way' : '_either_way'), ['example' => $is['example']]);
        }

        return $findings;
    }

    /**
     * ما تبدو الأعمدةُ أنها تعنيه. وحيث كان الجدولُ مختلفاً من قبل فما قُرئ به هو البداية. وما قُرئ به مصدرٌ آخرُ يقول ما
     * الأعمدة، ولا يقول بأيِّ عملةٍ ولا كيف تُكتب أيّامُه.
     *
     * @param  ?int  $sheet  كما قالها شخص
     * @return array<string, mixed>
     */
    private function proposed(Proposal $proposal, ?Kind $kind, ?ConnectMapping $changed, ?int $sheet, ConnectSource $source, bool $isElsewhere): array
    {
        if ($kind === null) return ['proposal' => null];

        $shape = $proposal->for($kind, $sheet);
        $body = $shape->body();

        if ($changed !== null && $isElsewhere) {
            $its = Shape::of([...Shape::of($changed->body)->body(), 'days' => null, 'amounts' => null, 'zone' => null, 'sheet' => $sheet, ...($source->currency === null ? [] : ['currency' => null])]);
            [$days, $amounts] = [$proposal->possible($its, true), $proposal->possible($its, false)];
            $shape = $its;
            $body = [...$its->body(), 'days' => count($days) === 1 ? $days[0] : null, 'amounts' => count($amounts) === 1 ? $amounts[0] : null];
        } elseif ($changed !== null) {
            $before = Shape::of($changed->body)->body();
            $there = static fn (array $one): bool => array_diff([...(array) ($one['from'] ?? []), ...array_filter([$one['in'] ?? null, $one['out'] ?? null, $one['side'] ?? null])], $body['headings']) === [];
            $body = [...$body, 'columns' => [...$body['columns'], ...array_filter($before['columns'], $there)], 'currency' => $before['currency'], 'zone' => $before['zone'], 'days' => $body['days'] ?? $before['days'], 'amounts' => $body['amounts'] ?? $before['amounts']];
        }

        return ['proposal' => $body, 'open' => Shape::of($body)->problems(), 'days' => $proposal->possible($shape, true), 'amounts' => $proposal->possible($shape, false)];
    }

    /**
     * @param  list<string>  $headings
     * @return array{missing: list<string>, new: list<string>, shape: string}
     */
    private static function changes(ConnectMapping $mapping, array $headings): array
    {
        $before = Shape::of($mapping->body);

        return ['missing' => array_values(array_diff($before->used(), $headings)), 'new' => array_values(array_diff($headings, $before->headings)), 'shape' => $mapping->name];
    }

    /** النسخةُ القائمةُ من الشكل الذي قُرئ به ملفٌّ من قبل */
    private function standing(string $company, int $mapping): ?ConnectMapping
    {
        $was = $this->shapes->find($company, $mapping);

        return $was === null ? null : $this->shapes->of($company)->firstWhere('shape', $was->shape);
    }

    /** @return list<array{code: string, level: string, with: array<string, mixed>}> */
    private function ofTheAccount(?Section $its, ConnectSource $source): array
    {
        if ($its === null) return [];
        if ($its->digest === null) return [self::finding('no_account_named')];

        $before = $this->readings->accountsOf($source);
        $isLikeIt = $before !== [] && $its->hint !== null && ConnectImport::query()->where('connect_source_id', $source->id)->where('state', ConnectImport::TAKEN)->where('account_hint', $its->hint)->exists();
        // ما يُعرف عن الحساب نفسِه في مكانٍ آخر يُعرف في هذه الشركة وحدَها
        $other = ConnectImport::query()->where('company_id', $source->company_id)->where('connect_source_id', '<>', $source->id)->where('state', ConnectImport::TAKEN)->where('account_digest', $its->digest)->with('source')->orderBy('id')->first();

        return match (true) {
            $before !== [] && ! in_array($its->digest, $before, true) => [self::finding($isLikeIt ? 'account_written_otherwise' : 'another_account', ['hint' => $its->hint])],
            $before === [] && $other !== null => [self::finding('account_of_another_source', ['name' => $other->source?->name])],
            default => [],
        };
    }

    /**
     * @param  list<Section>  $sections
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofTheBalances(array $sections, bool $areRepeated): array
    {
        $findings = [];
        foreach ($sections as $at => $section) {
            $which = ['statement' => $section->statement ?? (string) ($at + 1)];
            if ($section->fits() === false) $findings[] = self::finding('does_not_fit', [...$which, 'difference' => (string) $section->difference(), 'currency' => $section->currency]);
            elseif ($section->fits() === null) $findings[] = self::finding('not_checked', $which);
            // رصيداه يقولان إنّ الإشارةَ هي الصحيحة
            if ($section->turned > 0 && $section->fits() !== true) $findings[] = self::finding('sign_against_its_name', [...$which, 'lines' => $section->turned]);
            if ($section->partsOff > 0) $findings[] = self::finding('parts_do_not_fit', [...$which, 'lines' => $section->partsOff]);

            $next = $sections[$at + 1] ?? null;
            // اثنان يقولان الأيّامَ نفسَها لا يمضي أحدُهما من حيث انتهى الآخر
            if ($next !== null && ! ($areRepeated && $next->sharesDaysWith($section) && ! $next->goesOnFrom($section)) && $next->currency === $section->currency && $section->isFollowedBy($next->opening['amount'] ?? null) === false) {
                $findings[] = self::finding('does_not_go_on', ['day' => $next->from]);
            }
        }

        return $findings;
    }

    /**
     * كيف يتّصل الملفُّ بما دخل قبله وبعده، بأيِّ ترتيبٍ جاءا.
     *
     * @param  list<Section>  $sections
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofItsNeighbours(array $sections, ConnectSource $source): array
    {
        if ($sections === []) return [];

        $told = array_map(static fn (Section $one): array => $one->told(), $sections);
        [$first, $last] = [self::edge($told, false), self::edge($told, true)];
        [$from, $to] = [$first['days'][0] ?? $first['from'], $last['days'][1] ?? $last['to']];
        $taken = static fn () => ConnectImport::where('connect_source_id', $source->id)->where('state', ConnectImport::TAKEN)->whereNotNull('covers_to');
        // أيبدأ الثاني برصيد الأوّل؟ وnull حيث لا يُعرف
        $meets = static fn (?array $one, ?array $next): ?bool => ! isset($one['closing'], $next['opening']) || $one['currency'] !== $next['currency'] ? null : BigDecimal::of($one['closing']['amount'])->isEqualTo($next['opening']['amount']);

        // ورقتان من كشفٍ واحدٍ قد يجمعهما يوم، فلا يُعرف أيُّهما قبل الأخرى إلا من رصيديهما. وما غطّى الطرفَ ومضى لا يُقاس عليه ولا على ما قبله
        $before = $from === null ? null : $taken()->whereDate('covers_to', $from)->orderBy('id')->get()->first(static fn (ConnectImport $one): bool => $meets(self::edge($one->found['sections'] ?? [], true), $first) === true)
            ?? ($taken()->whereDate('covers_from', '<', $from)->whereDate('covers_to', '>=', $from)->exists() ? null : $taken()->whereDate('covers_to', '<', $from)->orderByDesc('covers_to')->orderByDesc('id')->first());
        $after = $to === null ? null : $taken()->whereDate('covers_from', $to)->orderBy('id')->get()->first(static fn (ConnectImport $one): bool => $meets($last, self::edge($one->found['sections'] ?? [], false)) === true)
            ?? ($taken()->whereDate('covers_from', '<=', $to)->whereDate('covers_to', '>', $to)->exists() ? null : $taken()->whereDate('covers_from', '>', $to)->orderBy('covers_from')->orderBy('id')->first());
        [$earlier, $later] = [self::edge($before->found['sections'] ?? [], true), self::edge($after->found['sections'] ?? [], false)];
        $findings = [];

        foreach ([
            ['something_comes_before', $first['is_first'], $earlier, $first, $before?->covers_to?->toDateString(), $from],
            ['more_follows', $last['is_whole'], $last, $later, $to, $later['days'][0] ?? $after?->covers_from?->toDateString()],
        ] as [$of, $isAnEnd, $one, $next, $day, $then]) {
            $meet = $meets($one, $next);
            // ورقةٌ من كشفٍ يقال عنها ذلك وحدَه، ولا يقال حيث جاءت التي تليها أو تسبقها
            if (! $isAnEnd) {
                if ($meet !== true) $findings[] = self::finding($of);
            } elseif ($meet === false) {
                $findings[] = self::finding('does_not_go_on', ['day' => $day]);
            } elseif ($day !== null && $then !== null && CarbonImmutable::parse($day)->addDay()->toDateString() < $then && ! ($meet === true && OneAfterAnother::isQuiet($day, $then, $next['opening']['amount']))) {
                $findings[] = self::finding('days_between', ['from' => $day, 'to' => $then]);
            }
        }
        if ($after !== null) $findings[] = self::finding('older_than_what_stands', ['day' => $after->covers_from?->toDateString()]);

        return $findings;
    }

    /**
     * أوّلُ ما في ملفٍّ من كشوفٍ أو آخرُه.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, mixed>|null
     */
    private static function edge(array $sections, bool $isLast): ?array
    {
        return array_reduce($sections, static fn (?array $one, array $other): array => match (true) {
            $one === null => $other,
            $isLast => ($other['days'][1] ?? $other['to'] ?? '') >= ($one['days'][1] ?? $one['to'] ?? '') ? $other : $one,
            // كشفٌ لم يتحرّك فيه شيءٌ له أيّامُه
            default => ($other['days'][0] ?? $other['from'] ?? '~') < ($one['days'][0] ?? $one['from'] ?? '~') ? $other : $one,
        });
    }

    /**
     * @param  array<string, mixed>  $rows
     * @return list<array{code: string, level: string, with: array<string, mixed>}>
     */
    private function ofTheRows(array $rows, ConnectSource $source): array
    {
        if (array_sum(array_column($rows['datasets'], 'rows')) === 0) return [self::finding('nothing_can_be_taken', ['lines' => $rows['refused']])];

        $there = array_sum(array_column($rows['datasets'], 'there'));
        $currencies = array_keys($rows['currencies']);

        return [
            ...($rows['refused'] === 0 ? [] : [self::finding('lines_refused', ['lines' => $rows['refused']])]),
            ...($there === 0 ? [] : [self::finding('already_there', ['rows' => $there])]),
            ...(count($currencies) < 2 ? [] : [self::finding('several_currencies', ['currencies' => $currencies])]),
            ...($source->currency === null || count($currencies) !== 1 || $currencies[0] === $source->currency ? [] : [self::finding('another_currency', ['currencies' => $currencies])]),
        ];
    }

    /** الملفُّ نفسُه حرفاً بحرف، دخل من هذا المصدر وما زال ما جاء به يقوم */
    private function broughtBefore(ConnectImport $import, ?string $dataset): ?ConnectImport
    {
        return ConnectImport::where('connect_source_id', $import->connect_source_id)->where('file_sha256', $import->file_sha256)->where('id', '<>', $import->id)
            ->whereIn('state', [ConnectImport::TAKING, ConnectImport::TAKEN, ConnectImport::UNDOING])->orderBy('id')->get()
            ->first(static fn (ConnectImport $one): bool => $dataset === null || $one->dataset === $dataset);
    }

    /**
     * @param  array<string, mixed>  $about
     * @param  list<array{code: string, level: string, with: array<string, mixed>}>  $findings
     * @return array<string, mixed>
     */
    private function told(ConnectImport $import, ?string $dataset, ?string $kind, ?ConnectMapping $mapping, array $about, array $findings): array
    {
        $before = $this->broughtBefore($import, $dataset);
        if ($before !== null) array_unshift($findings, self::finding('brought_before', ['day' => $before->taken_at?->toDateString()]));

        $found = [...$about, 'findings' => $findings];
        $isStopped = Arr::some($findings, static fn (array $one): bool => $one['level'] === self::STOPS);

        return [
            'dataset' => $dataset, 'kind' => $kind, 'connect_mapping_id' => $mapping?->id, 'found' => [...$found, 'since' => $this->stands->markOf($import->source, $import)], 'state' => ConnectImport::LOOKED, 'state_why' => null,
            // بصمةُ ما عُرض كلِّه: المصدرُ والملفُّ وحروفُه، ومعنى أعمدته وما قيل عنه، وما وُجد فيه
            'looked_digest' => $isStopped ? null : CanonicalJson::digest([$import->connect_source_id, $import->file_sha256, $import->letters, $mapping?->body, $import->told, $found]),
        ];
    }

    /**
     * @param  list<array{code: string, level: string, with: array<string, mixed>}>  $findings
     * @return list<string> ما يلزم أن يؤكّده شخص
     */
    public static function asked(array $findings): array
    {
        return array_values(array_unique(array_column(array_filter($findings, static fn (array $one): bool => $one['level'] === self::ASKS), 'code')));
    }

    /**
     * أكان كلُّ ما يُسأل عنه الآن قد سُئل عنه من قبل بأعداده نفسِها؟ فما أكّده شخصٌ هو ما رآه.
     *
     * @param  list<array{code: string, level: string, with: array<string, mixed>}>  $now
     * @param  list<array{code: string, level: string, with: array<string, mixed>}>  $before
     */
    public static function wasAsked(array $now, array $before): bool
    {
        $marks = static fn (array $all): array => array_map(static fn (array $one): string => CanonicalJson::digest([$one['code'], $one['with']]), array_values(array_filter($all, static fn (array $one): bool => $one['level'] === self::ASKS)));

        return array_diff($marks($now), $marks($before)) === [];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array{code: string, level: string, with: array<string, mixed>}
     */
    private static function finding(string $code, array $with = []): array
    {
        return ['code' => $code, 'level' => self::FINDINGS[$code], 'with' => $with];
    }
}
