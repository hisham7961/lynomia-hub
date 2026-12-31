<?php

namespace App\Support\Ai\FollowUp;

use App\Models\AiCommitment;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Auditor\AuditorAi;
use App\Support\Ai\Auditor\Text;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Platform\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **التزاماتٌ قيلت في محضرٍ أو تعليق** (C-046) — تدخل المتابعةَ نفسَها بحدودها، مرّةً واحدة.
 *
 * - **المحضر**: عملٌ أُسند إلى حاضرٍ باسمه. والاسمُ من نصّ المحضر، ويطابق حاضراً واحداً لا أكثر؛ وما التبس لا يُسأل عنه أحد.
 * - **التعليق**: وعدُ كاتبه في سجلّ عمل (`ON`). لا القنواتُ ولا الرسائل، ولا تعليقُ عميل، ولا مهمّةٌ خاصّة.
 * - **مرّةً واحدة**: ما تابعناه من تقريرٍ أو محضرٍ أو تعليقٍ لا يُنشأ ثانيةً لصاحبه (`known`)، ولو عُدّل المحضرُ وأُعيدت قراءتُه.
 *
 * كلٌّ منهما بإعداده، ومطفأٌ افتراضاً: يوسّع ما يقرؤه الذكاءُ من كلام الناس.
 */
final class CommitmentsElsewhere
{
    public const CURSORS = ['meetings' => 'followup.cursor_minutes', 'comments' => 'followup.cursor_comments'];

    private const ON = ['projects', 'tasks', 'meetings', 'decisions', 'issues', 'tickets', 'requests'];

    private const MINUTES_PER_RUN = 15;

    private const COMMENTS_PER_RUN = 100;

    private const PER_SOURCE = 5;

    /** عمرُ الاجتماع بيومه هو لا بيوم تعديل محضره: محضرٌ كُتب متأخّراً يُقرأ، وتصحيحُ محضرٍ قديمٍ لا يوقظ وعودَه */
    private const MEETING_DAYS = 45;

    /** الوعدُ نفسُه من مصدرين في هذه الأيّام وعدٌ واحد */
    private const SAME_DAYS = 30;

    private const MINUTES = 'تتسلّم "minutes": محضرَ اجتماعٍ بتاريخه. استخرج **الأعمالَ المحدّدةَ التي أُسندت إلى شخصٍ باسمه** أو تعهّد بها، خمسةً على الأكثر. تجاهل العامَّ وما لا صاحبَ مذكوراً له. '
        . 'الشكل: {"commitments": [{"who": اسمُ صاحبه منسوخاً كما كُتب، "what": وصفٌ قصيرٌ للعمل (أقلّ من ١٢٠ حرفاً)، "due": "YYYY-MM-DD" إن ذُكر موعدٌ أو دلّ عليه التاريخ وإلا null، "quote": نصٌّ منسوخٌ حرفيّاً من المحضر يحمل الاسمَ والعمل}]}. لا شيءَ ⇒ {"commitments": []}.';

    private const COMMENTS = 'تتسلّم "comments": تعليقاتٍ كتبها موظّفون على سجلّات عمل، كلٌّ برقمه "n" وتاريخه. استخرج **الالتزاماتِ الصريحة** وحدَها: عملٌ محدّدٌ قال الكاتبُ إنّه هو سيُنجزه. تجاهل العامَّ والمبهم وما يطلبه من غيره. '
        . 'الشكل: {"commitments": [{"n": رقمُ التعليق، "what": وصفٌ قصيرٌ للعمل (أقلّ من ١٢٠ حرفاً)، "due": "YYYY-MM-DD" إن ذكر موعداً أو دلّ عليه وإلا null، "quote": نصٌّ منسوخٌ حرفيّاً من التعليق}]}. لا شيءَ ⇒ {"commitments": []}.';

    public static function on(string $source): bool
    {
        return $source === 'meetings' ? (string) setting('followup.minutes', '0') === '1' : (string) setting('followup.comments', '0') === '1';
    }

    /** @return array{read: int, found: int, calls: int, code: ?string} */
    public static function run(?GovernedCompletion &$gc, bool $dry = false): array
    {
        $out = ['read' => 0, 'found' => 0, 'calls' => 0, 'code' => null];
        if (FollowUp::accuracy()['disabled']) return ['code' => 'ACCURACY_DISABLED'] + $out;
        foreach (['meetings' => 1, 'comments' => 20] as $source => $size) {
            if (! self::on($source)) continue;
            $rows = $source === 'meetings' ? self::minutes() : self::comments();
            $out['read'] += $rows->count();
            if ($dry) continue;
            foreach ($rows->chunk($size) as $chunk) {
                $chunk = $chunk->values();
                if ($gc === null) {
                    $opened = FollowUp::session(40);
                    if (is_string($opened)) return ['code' => $opened] + $out;
                    $gc = $opened;
                }
                $res = $source === 'meetings' ? self::askMinutes($gc, $chunk[0]) : self::askComments($gc, $chunk);
                $out['calls']++;
                // المؤشّرُ لا يتقدّم فوق ما لم يُقرأ
                if (! $res['ok']) {
                    $out['code'] = $res['code'];
                    if ($gc->stopsBatch((string) $res['code'])) return $out;
                    continue 2;   // عيبٌ في هذا المصدر وحدَه: الآخرُ يُقرأ
                }
                $found = array_filter((array) ($res['json']['commitments'] ?? []), 'is_array');
                try {
                    $out['found'] += $source === 'meetings' ? self::fromMinutes($chunk[0], $found) : self::fromComments($chunk, $found);
                } catch (\Throwable $e) {
                    // قُرئ ودُفع ثمنُه: يُبلَّغ عن عطبه ويمضي المؤشّر، فلا يحبس نصٌّ واحدٌ ما بعده في كلِّ جولة
                    report($e);
                    $out['code'] = 'STORE_FAILED';
                }
                $last = $chunk[$chunk->count() - 1];
                Settings::put(self::CURSORS[$source], $last->at . '|' . $last->id, 'followup');
            }
        }

        return $out;
    }

    private static function askMinutes(GovernedCompletion $gc, \stdClass $m): array
    {
        return FollowUp::call($gc->forCompany($m->company_id === null ? null : (string) $m->company_id)->carrying(Sensitivity::of('meetings', 'dt', 'notes')), self::MINUTES,
            ['minutes' => ['date' => substr((string) ($m->dt ?? $m->at), 0, 10), 'text' => FollowUp::clip($m->notes, 6000)]]);
    }

    /** @param Collection<int, \stdClass> $rows */
    private static function askComments(GovernedCompletion $gc, Collection $rows): array
    {
        return FollowUp::call($gc->forCompany(null)->carrying(Classification::highest(...$rows->map(fn (\stdClass $c) => Sensitivity::about((string) $c->module))->values()->all())), self::COMMENTS,
            ['comments' => $rows->map(fn (\stdClass $c, int $i) => ['n' => $i + 1, 'date' => substr((string) $c->at, 0, 10), 'text' => FollowUp::clip($c->body)])->all()]);
    }

    /** @return Collection<int, \stdClass> محاضرُ كُتبت أو عُدّلت بعد المؤشّر */
    private static function minutes(): Collection
    {
        return self::after('meetings', DB::table('meetings')
            // محضرٌ قديمٌ بلا كاتبٍ مسجَّلٍ يُقرأ، وما كتبه عميلٌ لا
            ->where(fn ($w) => $w->whereNull('created_by')->orWhere(fn ($x) => FollowUp::byStaff($x, 'meetings.created_by')))->whereNull('deleted_at')->whereRaw('COALESCE(dt, created_at) >= ?', [today()->subDays(self::MEETING_DAYS)->toDateTimeString()])->whereRaw("TRIM(COALESCE(notes, '')) <> ''")
            ->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'مُلغى')), 'updated_at', self::MINUTES_PER_RUN, ['id', 'dt', 'notes', 'parts', 'created_by', 'project_id', 'company_id', 'updated_at as at']);
    }

    /** @return Collection<int, \stdClass> */
    private static function comments(): Collection
    {
        // سجلٌّ محذوفٌ لا يُقرأ تعليقُه، ولا تعليقُ عميل
        $live = fn ($w) => array_map(fn (string $m) => $w->orWhere(fn ($x) => $x->where('module', $m)->whereExists(fn ($q) => $q->selectRaw('1')->from($t = (string) hub_mod($m)['table'])->whereColumn($t . '.id', 'comments.record_id')->whereNull($t . '.deleted_at'))), self::ON);

        return self::after('comments', FollowUp::byStaff(DB::table('comments'), 'comments.user_id')->whereNull('comments.deleted_at')->where(function ($w) use ($live) { $live($w); })
            ->when(hub_has_col('tasks', 'private'), fn ($q) => $q->where(fn ($w) => $w->where('module', '!=', 'tasks')->orWhereNotExists(fn ($q) => $q->selectRaw('1')->from('tasks')->whereColumn('tasks.id', 'comments.record_id')->where('tasks.private', true)))),
            'created_at', self::COMMENTS_PER_RUN, ['id', 'module', 'record_id', 'user_id', 'body', 'created_at as at']);
    }

    /** @param list<string> $cols @return Collection<int, \stdClass> */
    private static function after(string $source, \Illuminate\Database\Query\Builder $q, string $col, int $limit, array $cols): Collection
    {
        $floor = now()->subDays(FollowUp::lookbackDays())->toDateTimeString();
        [$at, $id] = array_pad(explode('|', (string) setting(self::CURSORS[$source], ''), 2), 2, '');
        $q->where($col, '<', now()->toDateTimeString());
        $at > $floor ? $q->where(fn ($w) => $w->where($col, '>', $at)->orWhere(fn ($x) => $x->where($col, $at)->where('id', '>', $id))) : $q->where($col, '>=', $floor);

        return $q->orderBy($col)->orderBy('id')->limit($limit)->get($cols);
    }

    private static function fromMinutes(\stdClass $m, array $found): int
    {
        $made = 0;
        $ids = array_values(array_unique(array_filter([...(array) json_decode((string) $m->parts, true), $m->created_by], 'is_string')));
        $people = $ids === [] ? [] : User::query()->whereIn('id', $ids)->where('status', 'نشط')->orderBy('id')->get()->all();
        foreach (array_slice($found, 0, self::PER_SOURCE) as $c) {
            $who = is_string($c['who'] ?? null) ? trim($c['who']) : '';
            $quote = is_string($c['quote'] ?? null) ? $c['quote'] : '';
            // الاسمُ في الاقتباس نفسِه: لا يُحمَّل أحدٌ عملَ غيره
            if ($who === '' || ! FollowUp::quoted($quote, (string) $m->notes) || ! str_contains(' ' . Text::norm($quote) . ' ', ' ' . Text::norm($who) . ' ')) continue;
            $u = self::one($people, $who);
            if ($u !== null) $made += self::keep($u, $c, $quote, 'meetings', (string) $m->id, (string) ($m->dt ?? $m->at), ['project_id' => $m->project_id]);
        }

        return $made;
    }

    /** @param Collection<int, \stdClass> $rows */
    private static function fromComments(Collection $rows, array $found): int
    {
        $made = 0;
        $per = [];
        foreach ($found as $c) {
            $r = is_numeric($c['n'] ?? null) ? ($rows[(int) $c['n'] - 1] ?? null) : null;
            $quote = is_string($c['quote'] ?? null) ? $c['quote'] : '';
            if ($r === null || ($per[$r->id] = ($per[$r->id] ?? 0) + 1) > self::PER_SOURCE || ! FollowUp::quoted($quote, (string) $r->body)) continue;
            $u = User::query()->where('status', 'نشط')->find((string) $r->user_id);
            if ($u instanceof User) $made += self::keep($u, $c, $quote, 'comments', (string) $r->id, (string) $r->at,
                ['project_id' => $r->module === 'projects' ? $r->record_id : null, 'task_id' => $r->module === 'tasks' ? $r->record_id : null]);
        }

        return $made;
    }

    /** الحاضرُ الواحدُ الذي يعنيه الاسم: اسمُه كلُّه أو أوّلُه. واثنان ⇒ لا أحد @param list<User> $people */
    private static function one(array $people, string $who): ?User
    {
        $who = Text::norm($who);
        foreach ([fn (string $n) => $n === $who, fn (string $n) => str_starts_with($n . ' ', $who . ' ')] as $is) {
            $hit = array_values(array_filter($people, fn (User $u) => $is(Text::norm((string) $u->name))));
            if ($hit !== []) return count($hit) === 1 ? $hit[0] : null;
        }

        return null;
    }

    private static function keep(User $u, array $c, string $quote, string $source, string $id, string $at, array $links): int
    {
        $what = AuditorAi::str($c['what'] ?? $quote, 190);
        if ($what === '' || hub_is_client($u) || ! self::sees($u, $source, $id) || self::known((string) $u->id, $what, $quote, $source, $id)) return 0;
        $said = Carbon::parse($at)->startOfDay();
        AiCommitment::create(['user_id' => (string) $u->id, 'what' => $what, 'quote' => AuditorAi::str($quote, 400), 'source_module' => $source, 'source_id' => $id, 'said_on' => $said->toDateString(),
            'due_on' => CommitmentExtractor::due($c['due'] ?? null, $said), 'status' => 'open', 'dedupe' => sha1($u->id . '|' . $source . '|' . $id . '|' . Text::norm($what))] + array_filter($links));

        return 1;
    }

    /** أتُوبع هذا الوعدُ من قبل، من أيِّ مصدر؟ بوصفه نفسِه، أو باقتباسٍ من الجملة نفسِها في المصدر نفسِه (سبعون في المئة من كلمات أقصرهما) */
    public static function known(string $userId, string $what, string $quote, string $source, string $id): bool
    {
        $words = fn (?string $s) => array_unique(array_filter(explode(' ', Text::norm($s)), fn (string $w) => $w !== ''));
        $quote = $words($quote);
        foreach (FollowUp::models(AiCommitment::query()->where('user_id', $userId)
            // والمصدرُ نفسُه بلا حدٍّ لعمره، كما يمنع المفتاحُ الفريد (`dedupe`)
            ->where(fn ($w) => $w->where('said_on', '>=', today()->subDays(self::SAME_DAYS)->toDateString())->orWhere(fn ($x) => $x->where('source_module', $source)->where('source_id', $id)))->orderBy('id')->get()) as $c) {
            // تقريران يذكران الوعدَ نفسَه: كما كان، يُتابع كلٌّ منهما
            if (! ($source === 'updates' && $c->source_module === 'updates') && Text::norm($c->what) === Text::norm($what)) return true;
            if ($source === 'updates' || $c->source_module !== $source || (string) $c->source_id !== $id) continue;
            $old = $words($c->quote);
            if ($old !== [] && $quote !== [] && count(array_intersect($old, $quote)) >= 0.7 * min(count($old), count($quote))) return true;
        }

        return false;
    }

    // ── العرض ──

    /** أيرى هذا القارئُ ما قيل فيه؟ المحضرُ بحقله، والتعليقُ بسجلّه. والتقاريرُ يحكمها قناعُها في الشاشة */
    public static function sees(User $u, string $source, string $id): bool
    {
        if ($source === 'meetings') return AskTools::sees($u, 'meetings', $id) && hub_field_mode($u, 'meetings', 'notes') !== 'hide';
        if ($source !== 'comments') return true;
        $c = DB::table('comments')->whereNull('deleted_at')->where('id', $id)->first(['module', 'record_id', 'internal']);

        return $c !== null && in_array($c->module, self::ON, true) && AskTools::sees($u, (string) $c->module, (string) $c->record_id);
    }

    /** أيُقال نصُّه لهذا القارئ الآن؟ يُسأل في كلِّ موضعٍ يُطبع فيه `what`: شاشةٌ وصباحٌ وإشعار */
    public static function reads(User $u, AiCommitment $c): bool
    {
        return self::sees($u, (string) $c->source_module, (string) $c->source_id);
    }

    /** كيف صار عليه: قاله، أو أُسند إليه */
    public static function how(AiCommitment $c): string
    {
        return $c->source_module === 'meetings' ? 'أُسند إليك في اجتماعِ' : 'قلتَه في';
    }

    /** @return array{said: string, link: string, url: ?string} أين قيل، ورابطُه لمن يراه */
    public static function where(User $u, AiCommitment $c): array
    {
        $id = (string) $c->source_id;
        if ($c->source_module === 'meetings') return ['said' => 'في اجتماع', 'link' => 'المحضر', 'url' => self::sees($u, 'meetings', $id) ? route('m.show', ['meetings', $id]) : null];
        if ($c->source_module === 'comments') {
            $on = self::sees($u, 'comments', $id) ? DB::table('comments')->where('id', $id)->first(['module', 'record_id']) : null;

            return ['said' => 'في تعليق', 'link' => 'التعليق', 'url' => $on === null ? null : route('m.show', [$on->module, $on->record_id])];
        }

        return ['said' => 'في تقرير', 'link' => 'التقرير', 'url' => route('m.show', ['updates', $id])];
    }
}
