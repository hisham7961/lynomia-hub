<?php

namespace Tests\Support\HiddenFields;

use App\Http\Controllers\Web\SearchController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/**
 * **المسحُ الدائم للحقول المحجوبة** — أبوابُ القراءة كلُّها بعين قارئٍ واحد، ثلاثَ مرّات:
 *
 *  ١) **بلا حجب:** يرى القيمَ المزروعة، فالمسحُ ليس أعمى. وتمتلئ خبيئةُ الشاشات بما رآه.
 *  ٢) **وقد حُجب عنه كلُّ حقل، والخبيئةُ كما هي:** لا يظهر مزروعٌ ولا مجموعُه ولا فرقُه، ولا ما خُبّئ لمن يراه.
 *  ٣) **وقد تبدّلت القيمُ المحجوبةُ كلُّها:** تبقى الصفحةُ هي هي حرفاً بحرف. فإن تغيّرت فقد قالت عن المحجوب
 *     شيئاً لا علامةَ له: نسبةً، أو ترتيباً، أو لوناً، أو عدداً، أو وجوداً في قائمة.
 *
 * وما استُثني ففي `Exceptions` بسببه، ويُثبَت كلَّ مرّةٍ أنّه ما زال لازماً: البابُ يتغيّر بالحقول المذكورة، بكلٍّ
 * منها، وبها وحدَها.
 */
trait Sweep
{
    use World, Doors, InteractsWithMobileAuth;

    /** @var list<string> ما خالف — يُجمَع كلُّه قبل السقوط، فتشغيلةٌ واحدةٌ تقول كلَّ شيء */
    private array $faults = [];

    /** @var array<string, list<string>> روابطُ أقسام Premier (`PremierWorld`) */
    private array $opened = [];

    /** @param callable(string, string): bool $mine أبوابُ هذه الحصّة: (الاسم، المسار) */
    protected function sweep(callable $mine): void
    {
        $this->begin();
        $doors = array_filter($this->doors(fn ($n, $u) => ! Exceptions::skipped($n, $u) && $mine($n, $u)));
        $this->assertNotSame([], $doors);
        $all = array_keys($doors + $this->unopened);

        // ١) بلا حجب
        $this->warm();
        [$shut, $blind] = [array_keys($this->unopened), []];
        foreach ($doors as $n => $urls) {
            [$opened, $pages] = $this->sighted($urls);
            if (! $opened) { $shut[] = $n; unset($doors[$n]); }   // المغلقُ وهو مكشوفٌ مغلقٌ وهو محجوب
            elseif ($pages) $blind[$n] = $pages;
        }
        // وما لا يتغيّر ولو بلا حجبٍ لا يقول محجوباً، ويُثبَت أنّه كذلك في (٣)
        $doors = array_diff_key($doors, array_flip(Exceptions::silent()));

        // ٢) والخبيئةُ كما هي
        $this->mask('all');
        [$was, $lost] = [[], []];
        foreach ($doors as $n => $urls) foreach ($urls as $u) {
            $page = $this->page($u);
            if (! is_int($page[0]) || $page[0] >= 500) $this->faults[] = "$n $u — {$page[0]}: " . mb_substr($page[1], 0, 200);
            if ($page[0] !== 200) $lost[$n][] = $u;
            $was[$n][$u] = self::zip($page);
        }
        // وما يُغلَق إن حُجب أصلُه يُفحص وأصلُه ظاهرٌ وحدَه
        $gates = array_intersect_key(Exceptions::gates(), $doors);
        $ajar = [];
        foreach ($gates as $n => $fields) $ajar[$n] = $this->ajar($doors[$n], $fields);

        // ٣) والقيمُ غيرُها
        $this->seedWorld(1);
        $this->assertSame([], $this->seedErrors);
        $this->mask('none');
        $this->again();
        foreach ($blind as $n => $pages) foreach ($pages as $u => $page) if (self::core($this->page($u)[1]) !== self::unzip($page)[1]) { unset($blind[$n]); break; }
        $this->tally($all, $shut, array_keys($blind));
        foreach ($lost as $n => $urls) foreach ($urls as $u) {
            if ($this->page($u)[0] !== 200) continue;   // لا يُفتح حتى بلا حجب
            if (! isset($gates[$n])) $this->faults[] = "$n $u — يُغلَق بالحجب فلا يُفحص: اكتب في `Exceptions::GATES` الحقولَ التي تفتحه";
            elseif ($ajar[$n][$u][0] !== 200) $this->faults[] = "$n $u — مغلقٌ وإن ظهرت حقولُه في `Exceptions::GATES`: صحِّحها";
        }
        foreach ($gates as $n => $fields) {
            if (empty($lost[$n])) $this->faults[] = "$n — في `Exceptions::GATES` بلا حاجة: احذفه";
            $this->restage($fields, 0);
            foreach ($this->ajar($doors[$n], $fields) as $u => $page) $this->same("$n $u (وأصلُه ظاهر)", $ajar[$n][$u], self::unzip($page));
            $this->restage($fields, 1);
        }
        $this->mask('all');
        $this->again();
        $owed = array_intersect_key(Exceptions::owed(), $was);
        foreach (array_diff_key($was, $owed) as $n => $urls) foreach ($urls as $u => $page) $this->same("$n $u", $page, $this->page($u));
        foreach ($owed as $n => $fields) $this->owes($n, $fields, $was[$n]);

        $this->assertSame([], $this->faults, count($this->faults) . " موضعاً:\n" . implode("\n", array_slice($this->faults, 0, 40)));
    }

    private function begin(): void
    {
        // يرفع السقفَ ولا يخفضه: يبقى بعد هذا الاختبار لكلِّ ما يليه في العمليّة، فكان يُسقط الحزمةَ حيث لا سقفَ أصلاً
        if (ini_parse_quantity((string) ini_get('memory_limit')) !== -1) ini_set('memory_limit', (string) max(ini_parse_quantity((string) ini_get('memory_limit')), 1 << 30));
        // البحثُ الفوريُّ يقطعه الوقت: على خادمٍ مزدحمٍ يعيد بعضَ نتائجه، فتختلف صفحتان لا يفرّقهما محجوب
        SearchController::$miniBudgetMs = PHP_INT_MAX;
        $this->beforeApplicationDestroyed(function () {
            SearchController::$miniBudgetMs = SearchController::MINI_BUDGET_MS;
            [$this->marks, $this->sides, $this->ids, $this->faults] = [[], [], [], []];   // كائنُ الاختبار يبقى حتى آخر الحزمة
        });
        $this->travelTo(Carbon::parse(self::NOW));
        $this->seedCore();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->shift = true;
        $this->makeReader();
        $this->mask('none');
        $this->seedWorld(0);
        $this->assertSame([], $this->seedErrors);
        $this->opened = PremierWorld::open($this->owner, $this->reader, $this->ids) + SourcesWorld::open($this->owner, (string) $this->ids['companies'][0]);
        $this->openApiSessions();
        $this->actingAs($this->reader)->get('/esign');   // أوّلُ فتحٍ يزرع قوالبَه الافتراضيّة ويختم ذلك في الخبيئة، فلا يُردّ
    }

    /** أوّلُ الطلبات تختلف عمّا بعدها (جلسةٌ تُفتح وحضورٌ يُسجَّل) */
    private function warm(): void
    {
        for ($i = 0; $i < 2; $i++) $this->open('/notifications/count');
    }

    /** بخبيئةٍ فارغة: تبدّلت القاعدةُ من تحتها بلا نموذجٍ يُبطلها */
    private function again(): void
    {
        Cache::flush();
        $this->warm();
    }

    /** @return array{0: int|string, 1: string} */
    private function page(string $url): array
    {
        [$code, $body] = $this->open($url);

        return [$code, self::plain($body)];
    }

    /** صلبُ الصفحة دون شريطها: عدّادُ الشريط يتغيّر في كلِّ صفحة ولو لم تعرض شيئاً */
    private static function core(string $body): string
    {
        return preg_match('~<main\b.*</main>~s', $body, $m) ? $m[0] : $body;
    }

    /** @param array{0: int|string, 1: string} $page @return array{0: int|string, 1: string} */
    private static function zip(array $page): array
    {
        return [$page[0], (string) gzcompress($page[1], 1)];
    }

    /** @param array{0: int|string, 1: string} $page @return array{0: int|string, 1: string} */
    private static function unzip(array $page): array
    {
        return [$page[0], (string) gzuncompress($page[1])];
    }

    /**
     * أيرى القارئُ وقد كُشف له كلُّ شيءٍ مزروعاً في هذا الباب؟ يكفي أوّلُ رابطٍ يُظهره. وإلّا فصفحاتُه كلُّها،
     * تُقابَل بعد تبدّل القيم: من لا يطبع قيمةً قد يطبع عدداً منها.
     *
     * @param list<string> $urls @return array{0: bool, 1: array<string, array{0: int|string, 1: string}>} [فُتح، ما لم يُر فيه شيء]
     */
    private function sighted(array $urls): array
    {
        $pages = [];
        foreach ($urls as $u) {
            [$code, $body] = $this->open($u);
            if ($code !== 200) continue;
            if ($this->seen(self::core($body))) return [true, []];
            $pages[$u] = self::zip([$code, self::core(self::plain($body))]);
        }

        return [$pages !== [], $pages];
    }

    /** البابُ وقد كُشفت لقارئه الحقولُ التي يُغلَق بدونها، وحدَها @param list<string> $urls @param list<string> $fields @return array<string, array{0: int|string, 1: string}> */
    private function ajar(array $urls, array $fields): array
    {
        $this->mask('all', $fields);
        $this->again();
        $out = [];
        foreach ($urls as $u) $out[$u] = self::zip($this->page($u));

        return $out;
    }

    /** ما لا يُفتح وما لا يُظهر شيئاً مكتوبٌ بسببه، ولا يزيد المكتوبُ عن الواقع @param list<string> $mine @param list<string> $shut @param list<string> $blind */
    private function tally(array $mine, array $shut, array $blind): void
    {
        $lists = ['CLOSED' => [$shut, Exceptions::closed(), 'لا يُفتح لقارئٍ يملك كلَّ شيء، أو لا يُعرف رابطُه: أضِفه إلى `Doors::given()`'], 'SILENT' => [$blind, Exceptions::silent(), 'لا يتغيّر بشيءٍ من المزروع ولو بلا حجب، فالمسحُ أعمى فيه: ازرع له في `World`']];
        foreach ($lists as $list => [$is, $said, $what]) {
            foreach (array_diff($is, $said) as $n) $this->faults[] = "$n — {$what}، أو اكتبه في `Exceptions::$list` بسببه";
            foreach (array_diff(array_intersect($said, $mine), $is) as $n) $this->faults[] = "$n — في `Exceptions::$list` بلا حاجة: احذفه";
        }
    }

    /**
     * استثناءٌ يُثبَت: بقيم حقوله الأولى يعود البابُ كما كان (فلا يفضح غيرَها)، وبأيٍّ منها وحدَه يتغيّر (فلا زائدَ فيها).
     *
     * @param list<string> $fields
     * @param array<string, array{0: int|string, 1: string}> $was
     */
    private function owes(string $door, array $fields, array $was): void
    {
        $this->restage($fields, 0);
        $this->again();
        foreach ($was as $u => $page) $this->same("$door $u (بعد استثنائه)", $page, $this->page($u));
        foreach ($fields as $f) {
            $this->restage([$f], 1);
            $this->again();
            $moves = false;
            foreach ($was as $u => $page) if ($moves = $this->page($u) !== self::unzip($page)) break;
            if (! $moves) $this->faults[] = "$door — استثناءُ $f بلا حاجة: احذفه من `Exceptions::OWED`";
            $this->restage([$f], 0);
        }
        $this->restage($fields, 1);
        $this->again();
    }

    /** @param array{0: int|string, 1: string} $was مضغوطٌ متنُه @param array{0: int|string, 1: string} $now */
    private function same(string $what, array $was, array $now): void
    {
        $old = self::unzip($was);
        if ($old === $now) return;
        if ($old[0] !== $now[0]) { $this->faults[] = "$what — تبدّل الجوابُ من {$old[0]} إلى {$now[0]}"; return; }
        $names = array_slice(array_diff($this->seen($now[1]), $this->seen($old[1])), 0, 6);
        $this->faults[] = "$what — تغيّرت بتغيّر محجوب" . ($names ? ' (' . implode('، ', $names) . ')' : '') . ': ' . self::delta($old[1], $now[1]);
    }

    /** أوّلُ ما اختلف بين متنين: ما كان ⇒ ما صار */
    private static function delta(string $a, string $b): string
    {
        $cut = fn (string $s) => array_values(array_filter(array_map('trim', (array) preg_split('/(?<=>)|\n|(?<=[,{}])(?=")/', $s)), fn ($l) => $l !== '' && ! preg_match('~^</\w+>$~', $l)));
        [$x, $y] = [$cut($a), $cut($b)];
        $out = [];
        foreach ($x as $i => $l) {
            if ($l === ($y[$i] ?? null)) continue;
            $out[] = mb_substr($l, 0, 120) . ' ⇒ ' . mb_substr($y[$i] ?? '∅', 0, 120);
            if (count($out) === 2) break;
        }

        return implode(' | ', $out) ?: 'زاد آخرُها: ' . mb_substr($y[count($x)] ?? '', 0, 120);
    }
}
