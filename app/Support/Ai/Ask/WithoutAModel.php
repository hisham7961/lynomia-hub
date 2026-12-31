<?php

namespace App\Support\Ai\Ask;

use App\Models\User;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\WaitingTool;
use App\Support\Ai\Verify\Text;
use App\Support\Platform\Counted;
use Illuminate\Support\Str;

/**
 * **ما تجيبه السجلّاتُ لا يُسأل عنه نموذج** (C-061): «ماذا ينتظرني؟» يُجاب من «صندوقي» والذكاءُ مطفأ، وبلا نداءٍ ولا كلفة.
 *
 * يُعرف السؤالُ بكلماتٍ معلنة، ولا يُجاب هنا إلّا حين تكون **كلُّ** كلماته منها: كلمةٌ واحدةٌ غيرُها («مهامي في مشروع
 * العيادة») سؤالٌ أضيقُ ممّا نحسبه، فيذهب إلى النموذج كغيره. ومثلُه ما كلماتُه معلنةٌ ومعناه سجلٌّ بعينه أو شخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Talk/Asked.php و WithTheirAssistant.php
 */
final class WithoutAModel
{
    /** ما يُسمّى في الجواب؛ والباقي يُعدّ ويُحال إلى الصندوق */
    public const TOLD = 10;

    /** الكلماتُ بمجموعاتها، ومع كلٍّ ما تطلبه من الصندوق إن دلّت عليه */
    private const WORDS = [
        // تكفي واحدةٌ منها
        'sure' => ['ينتظرني' => null, 'تنتظرني' => null, 'ينطرني' => null, 'ناطرني' => null, 'منتظرني' => null, 'مستنيني' => null, 'انتظاري' => null, 'صندوقي' => null,
            'مهامي' => 'tasks', 'مهماتي' => 'tasks', 'موافقاتي' => 'approvals', 'اعتماداتي' => 'approvals', 'اجتماعاتي' => 'meetings'],
        // «ينتظر موافقتي»: إحدى هذه مع إحدى تلك
        'owed' => ['موافقتي' => 'approvals', 'اعتمادي' => 'approvals', 'قراري' => 'approvals'],
        'needs' => ['ينتظر' => null, 'تنتظر' => null, 'انتظار' => null, 'المنتظره' => null, 'يحتاج' => null, 'تحتاج' => null],
        // «المطلوب مني»، «ماذا عندي اليوم»: مع كلمةٍ من `about` أو `when`
        'mine' => ['مني' => null, 'عندي' => null, 'لدي' => null, 'واجباتي' => null, 'التزاماتي' => null, 'مواعيدي' => null, 'جدولي' => null, 'شغلي' => null, 'اعمالي' => null],
        'about' => ['مطلوب' => null, 'المطلوب' => null, 'مطلوبه' => null, 'المطلوبه' => null, 'مهام' => 'tasks', 'المهام' => 'tasks', 'مهمه' => 'tasks',
            'موافقات' => 'approvals', 'الموافقات' => 'approvals', 'موافقه' => 'approvals', 'اعتمادات' => 'approvals', 'الاعتمادات' => 'approvals',
            'اجتماع' => 'meetings', 'اجتماعا' => 'meetings', 'اجتماعات' => 'meetings', 'الاجتماعات' => 'meetings'],
        // نوعٌ لا يكفي مع «عندي»: «كم الطلبات عندي» طلباتُ البيع
        'kind' => ['طلب' => 'approvals', 'طلبا' => 'approvals', 'طلبات' => 'approvals', 'الطلبات' => 'approvals', 'اعتماد' => 'approvals', 'اعتمادا' => 'approvals'],
        'when' => ['اليوم' => 'today', 'لليوم' => 'today', 'هاليوم' => 'today', 'النهارده' => 'today', 'الاسبوع' => 'week', 'للاسبوع' => 'week', 'هالاسبوع' => 'week', 'الان' => null, 'الحين' => null, 'حاليا' => null, 'دلوقتي' => null,
            'متاخر' => 'overdue', 'المتاخر' => 'overdue', 'متاخره' => 'overdue', 'المتاخره' => 'overdue'],
        'brief' => ['لخص' => null, 'ملخص' => null],
    ];

    /** ما لا يغيّر المعنى. وليست فيها «علي»: هي «عليّ» واسمُ علَمٍ معاً، و«مهام علي» مهامُّ غيره (`SAYS`) */
    private const FILLER = ['ما', 'ماذا', 'الذي', 'التي', 'اللي', 'هي', 'هو', 'هل', 'يوجد', 'توجد', 'هناك', 'شيء', 'شي', 'امر', 'امور', 'الامور', 'اشياء', 'الاشياء', 'اي', 'كل', 'كلها', 'جميع', 'من', 'في', 'و', 'او', 'كم', 'عدد', 'قائمه', 'خلال', 'الي',
        'اعرض', 'اظهر', 'اعطني', 'اعطيني', 'تعطيني', 'عطني', 'ارني', 'وريني', 'اخبرني', 'ذكرني', 'قل', 'لي', 'اريد', 'اود', 'ابي', 'ابغي', 'ان', 'اعرف', 'اشوف', 'ممكن', 'وش', 'ايش', 'اش', 'شنو', 'شو', 'ايه',
        'المفتوحه', 'الحاليه', 'القائمه', 'المتبقيه', 'الباقيه', 'المعلقه', 'انجازه', 'فعله', 'عمله', 'مرحبا', 'اهلا', 'هلا', 'السلام', 'عليكم', 'رحمه', 'الله', 'بركاته', 'صباح', 'مساء', 'الخير', 'لو', 'سمحت', 'فضلك', 'رجاء'];

    /** صيغٌ من كلمتين تُردّ إلى كلمة: «هذا» قبل الوقت وحدَه، و«إليّ» و«عليّ» حيث لا تكون إلّا ضميراً («المهام المتأخّرة عليّ») */
    private const SAYS = [
        '/(?<!\p{L})[ولب]?هذا (?=(?:اليوم|الاسبوع)(?!\p{L}))/u' => '',
        '/(?<!\p{L})(?:ال)?(?:مسنده (?:الي|لي)|خاصه بي)(?!\p{L})/u' => 'لدي',
        '/(?<!\p{L})(ما|ماذا|وش|ايش|شنو|شو|ال\p{L}+) علي(?!\p{L})/u' => '$1 لدي',
    ];

    /** «من» في أوّل الجملة سؤالٌ عن شخص؛ و«أمورٌ مهمّة» صفةٌ لا مهمّة */
    private const ELSE = '/(?:^|[^\p{L}\p{N}\s]\s*)من (?!فضلك)|(?:امور|اشياء) مهمه/u';

    /**
     * أسؤالٌ عمّا ينتظر صاحبَه؟ وسائطُ `hub_waiting`، أو `null` لما سواه.
     *
     * @param  list<string>  $earlier  أسئلةُ المحادثة قبله (الأقدمُ أوّلاً)
     * @return array{what?: string, when?: string}|null
     */
    public static function asks(string $question, array $earlier = []): ?array
    {
        $text = (string) preg_replace(array_keys(self::SAYS), array_values(self::SAYS), Text::fold($question));
        // و«منى» اسمُ علَمٍ لا «منّي»
        if (preg_match(self::ELSE, $text) || preg_match('/(?<!\p{L})منى(?!\p{L})/u', $question)) return null;
        $said = $what = $until = [];
        $before = '';
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $w = self::known($word) ?? self::known((string) preg_replace('/^[وفبل]/u', '', $word));
            if ($w === null) return null;
            [$group, $means] = $w;
            if ($group === 'when') {
                $until[] = $means;
            } elseif ($means !== null) {
                // سجلٌّ بعينه: «المطلوب مني في اجتماع اليوم» أو «لاجتماع اليوم»، و«مهامي من اجتماع اليوم»
                if (($before === 'في' || preg_match('/^[بلف]/u', $word)) && array_intersect(['sure', 'mine', 'about'], $said) !== []) return null;
                if ($what !== [] && ! in_array($means, $what, true) && ! str_starts_with($word, 'و') && ! in_array($before, ['و', 'او'], true)) return null;
                $what[] = $means;
            }
            $said[] = $group;
            $before = $word;
        }
        $has = fn (string ...$groups) => array_diff($groups, $said) === [];
        $sure = $has('sure') || $has('owed', 'needs');
        if (! $sure && ($has('kind') || ! $has('mine', 'about') && ! $has('mine', 'when'))) return null;
        // ملخّصُ الاجتماعات ما قيل فيها لا مواعيدُها
        if ($has('brief') && in_array('meetings', $what, true)) return null;
        // وما ليس صريحاً يتبع ما قبله: «وما المطلوب مني؟» بعد سؤالٍ عن مشروعٍ سؤالٌ فيه
        if (! $sure && $earlier !== [] && self::asks((string) end($earlier), array_slice($earlier, 0, -1)) === null) return null;
        $what = array_values(array_unique($what));
        // «المتأخّر» أضيقُ من «اليوم» وهو من «الأسبوع»: يُؤخذ أضيقُ ما قيل
        $until = array_values(array_intersect(array_keys(WaitingTool::WHEN), $until));

        return array_filter(['what' => count($what) === 1 ? $what[0] : null, 'when' => $until[0] ?? null]);
    }

    /**
     * جوابُه من السجلّات بشكلِ جواب `AskPipeline`، أو `null`: ليس ممّا يُجاب هنا.
     *
     * @param  list<string>  $earlier
     * @return array<string, mixed>|null
     */
    public static function answer(User $u, string $question, string $correlation, float $started, ?\Closure $progress = null, array $earlier = []): ?array
    {
        // والمساعدُ مطفأٌ لا يُحال إليه سؤالٌ لأنّ قبله سؤالاً آخر
        if ($earlier !== [] && ! AskPolicy::ready($u)) $earlier = [];
        // بالأداة نفسِها التي يقرأ بها النموذج، وبحارسها: فالجوابُ المحفوظُ يُعاد فحصُه كغيره
        if (($args = self::asks($question, $earlier)) === null || AskToolRegistry::current()->refusal('hub_waiting', $args, $u) !== null) return null;
        if ($progress) $progress(['stage' => 'think', 'step' => 1]);
        $w = WaitingTool::of($u, $args);
        $read = WaitingTool::told($w)->toArray('hub_waiting', null);
        $ctx = AskContext::open();
        // العددُ الجامعُ وحدَه يُعرض تحت الجواب: التفصيلُ في نصِّه
        $ctx->addResult(['measured' => array_slice($read['measured'], 0, 1)] + $read);
        $lead = self::lead($w, $args);
        $told = array_slice($w['items'], 0, self::TOLD);
        $more = count($w['items']) - count($told);
        $partial = $w['failed'] !== [] || $w['full'] !== [];
        $code = $partial ? AskFailures::PARTIAL_RESULT : null;
        $budget = $ctx->budget();
        $ms = (int) round((microtime(true) - $started) * 1000);

        AskAudit::asked(['correlation' => $correlation, 'tools' => ['hub_waiting'], 'requested' => ['hub_waiting'],
            'modules' => array_map(fn (string $r) => Str::before($r, ':'), $w['refs']), 'sources' => count($ctx->sources()), 'rows' => (int) $budget['rows'], 'chars' => (int) $budget['chars'],
            'truncated' => $partial, 'executed' => 1, 'calls' => 0, 'generator' => self::LABEL, 'profile' => null, 'model' => null, 'depth' => 1, 'ms' => $ms, 'outcome' => $partial ? 'partial' : 'ok']);

        return ['ok' => true, 'answer' => implode("\n", array_filter([$lead, ...array_map(self::line(...), $told), $more > 0 ? 'وبقي ' . Counted::of($more, 'matter') . ' في «صندوقي».' : null])),
            'sources' => $ctx->sources(), 'failure' => $code, 'message' => $code === null ? null : AskFailures::message($code), 'partial' => $partial, 'budget' => $budget,
            'meta' => ['correlation' => $correlation, 'ms' => $ms, 'generator' => self::LABEL, 'live' => false, 'profile' => null, 'usage' => [], 'calls' => 0, 'without_model' => true], 'blocks' => [],
            'waiting' => ['lead' => $lead, 'items' => array_map(fn (array $i) => $i + ['when' => self::when($i)], $told), 'more' => $more]];
    }

    private const LABEL = 'من السجلّات بلا نموذج';

    /** مجموعةُ الكلمة وما تدلّ عليه @return array{string, ?string}|null */
    private static function known(string $w): ?array
    {
        foreach (self::WORDS as $group => $words) if (array_key_exists($w, $words)) return [$group, $words[$w]];

        return in_array($w, self::FILLER, true) ? ['', null] : null;
    }

    /** @param array<string, mixed> $w @param array{what?: string, when?: string} $args */
    private static function lead(array $w, array $args): string
    {
        $what = $args['what'] ?? null;
        $when = $args['when'] ?? null;
        $n = count($w['items']);
        $counted = Counted::of($n, match ($what) { 'tasks' => 'task', 'meetings' => 'meeting', default => 'matter' }) . ($what === 'approvals' ? ' من الموافقات والطلبات' : '');
        $of = $what === null ? '' : ' من ' . WaitingTool::WHAT[$what][0];
        $then = ['today' => 'اليوم', 'week' => 'خلال سبعة أيام'][$when] ?? 'الآن';
        $by = [];
        foreach ($w['by'] as $bucket => $k) $by[] = WaitingTool::state($bucket) . ': ' . $k;
        $head = match (true) {
            $n > 0 && $when === 'overdue' => "المتأخّرُ ممّا ينتظرك: {$counted}.",
            $n > 0 => "ينتظرك {$then} {$counted} (" . implode('، ', $by) . ').',
            // مصدرٌ لم يُقرأ، أو موعدٌ محجوب، لا يُقال معه «لا شيء»
            ($w['failed'] !== [] || $w['undated'] > 0) && $when === 'overdue' => "لم أجد فيما قُرئ متأخّراً{$of} ممّا ينتظرك.",
            $w['failed'] !== [] || $w['undated'] > 0 => "لم أجد فيما قُرئ شيئاً{$of} ينتظرك" . ($when === null ? '.' : " {$then}."),
            $when === 'overdue' => "لا شيءَ{$of} متأخّرٌ ممّا ينتظرك.",
            default => "لا شيءَ{$of} ينتظرك {$then}.",
        };

        return implode(' ', [$head, ...($w['later'] > 0 ? ['وغيرُه ' . Counted::of($w['later'], 'matter') . ' بعد ذلك أو بلا موعد.'] : []), ...WaitingTool::gaps($w)]);
    }

    /** @param array<string, mixed> $i */
    private static function line(array $i): string
    {
        $when = self::when($i);

        return '- ' . $i['label'] . ($i['title'] === null ? '' : ': ' . $i['title']) . ($when === '' ? '' : ' (' . $when . ')');
    }

    /** @param array<string, mixed> $i */
    private static function when(array $i): string
    {
        if ($i['bucket'] === WaitingTool::HIDDEN) return WaitingTool::state(WaitingTool::HIDDEN);
        if ($i['days'] === null) return $i['bucket'] === 0 ? 'طال انتظارُه' : '';
        $at = $i['kind'] === 'meeting' && strlen((string) $i['due']) >= 16 ? ' ' . substr((string) $i['due'], 11, 5) : '';

        return match (true) {
            $i['days'] < 0 => 'فات الموعدُ منذ ' . Counted::of(-$i['days'], 'day'),
            $i['days'] === 0 => 'الموعدُ اليوم' . $at,
            default => 'الموعدُ بعد ' . Counted::of($i['days'], 'day') . $at,
        };
    }
}
