<?php

namespace App\Support\Ai\Ask;

use App\Models\User;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\WaitingTool;
use App\Support\Ai\Verify\Text;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\Counted;
use Illuminate\Support\Str;

/**
 * **ما تجيبه السجلّاتُ لا يُسأل عنه نموذج** (C-061): «ماذا ينتظرني؟» يُجاب من «صندوقي» والذكاءُ مطفأ، وبلا نداءٍ ولا كلفة.
 *
 * يُعرف السؤالُ بكلماتٍ معلنة، ولا يُجاب هنا إلّا حين تكون **كلُّ** كلماته منها: كلمةٌ واحدةٌ غيرُها («مهامي في مشروع
 * العيادة») سؤالٌ أضيقُ ممّا نحسبه، فيذهب إلى النموذج كغيره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Talk/Asked.php و WithTheirAssistant.php
 */
final class WithoutAModel
{
    /** ما يُسمّى في الجواب؛ والباقي يُعدّ ويُحال إلى الصندوق */
    public const TOLD = 10;

    /** تكفي واحدةٌ منها ليكون السؤالُ عمّا ينتظر صاحبَه؛ ومعها نوعُ ما يطلبه إن دلّت عليه */
    private const SURE = ['ينتظرني' => null, 'تنتظرني' => null, 'ينطرني' => null, 'بانتظاري' => null, 'صندوقي' => null,
        'مهامي' => 'tasks', 'مهماتي' => 'tasks', 'موافقاتي' => 'approvals', 'موافقتي' => 'approvals', 'اعتماداتي' => 'approvals', 'اعتمادي' => 'approvals', 'قراري' => 'approvals', 'اجتماعاتي' => 'meetings'];

    /** وهذه تقوله مع كلمةٍ من `ABOUT` أو `WHEN`: «المطلوب مني»، «ماذا عندي اليوم» */
    private const MINE = ['مني', 'عندي', 'لدي'];

    private const ABOUT = ['مطلوب' => null, 'المطلوب' => null, 'مهام' => 'tasks', 'المهام' => 'tasks', 'مهمه' => 'tasks', 'المهمه' => 'tasks',
        'موافقات' => 'approvals', 'الموافقات' => 'approvals', 'موافقه' => 'approvals', 'الموافقه' => 'approvals', 'اعتمادات' => 'approvals', 'الاعتمادات' => 'approvals', 'طلبات' => 'approvals', 'الطلبات' => 'approvals',
        'اجتماع' => 'meetings', 'اجتماعات' => 'meetings', 'الاجتماعات' => 'meetings'];

    private const WHEN = ['اليوم' => 'today', 'الان' => null, 'الحين' => null, 'الاسبوع' => 'week',
        'متاخر' => 'overdue', 'المتاخر' => 'overdue', 'متاخره' => 'overdue', 'المتاخره' => 'overdue', 'المتاخرات' => 'overdue'];

    /** ما لا يغيّر المعنى. وليست فيها «علي»: هي «عليّ» واسمُ علَمٍ معاً، و«مهام علي» مهامُّ غيره */
    private const FILLER = ['ما', 'ماذا', 'الذي', 'التي', 'اللي', 'هي', 'هو', 'هل', 'يوجد', 'هناك', 'شيء', 'شي', 'اي', 'كل', 'جميع', 'من', 'في', 'كم', 'عدد', 'قائمه', 'هذا', 'هذه', 'خلال', 'يحتاج', 'تحتاج', 'الي',
        'اعرض', 'اظهر', 'اعطني', 'اعطيني', 'عطني', 'ارني', 'وريني', 'اخبرني', 'ذكرني', 'قل', 'لي', 'اريد', 'ابي', 'وش', 'ايش', 'اش', 'شنو', 'شو', 'لخص', 'ملخص', 'المفتوحه', 'الحاليه', 'القائمه',
        'مرحبا', 'السلام', 'عليكم', 'صباح', 'مساء', 'الخير', 'لو', 'سمحت', 'فضلك', 'رجاء'];

    /** أسؤالٌ عمّا ينتظر صاحبَه؟ وسائطُ `hub_waiting`، أو `null` لما سواه @return array{what?: string, when?: string}|null */
    public static function asks(string $question): ?array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', Text::fold($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sure = $mine = $about = $when = false;
        $what = $until = [];
        foreach ($words as $word) {
            $w = self::known($word) ?? self::known(preg_replace('/^[وفبل]/u', '', $word) ?? '');
            if ($w === null) return null;
            if (array_key_exists($w, self::SURE)) [$sure, $what[]] = [true, self::SURE[$w]];
            elseif (array_key_exists($w, self::ABOUT)) [$about, $what[]] = [true, self::ABOUT[$w]];
            elseif (array_key_exists($w, self::WHEN)) [$when, $until[]] = [true, self::WHEN[$w]];
            elseif (in_array($w, self::MINE, true)) $mine = true;
        }
        if (! $sure && ! ($mine && ($about || $when))) return null;
        $what = array_values(array_unique(array_filter($what)));
        // «المتأخّر» أضيقُ من «اليوم» وهو من «الأسبوع»: يُؤخذ أضيقُ ما قيل
        $until = array_values(array_intersect(array_keys(WaitingTool::WHEN), $until));

        return array_filter(['what' => count($what) === 1 ? $what[0] : null, 'when' => $until[0] ?? null]);
    }

    /**
     * جوابُه من السجلّات بشكلِ جواب `AskPipeline`، أو `null`: ليس ممّا يُجاب هنا.
     *
     * @return array<string, mixed>|null
     */
    public static function answer(User $u, string $question, string $correlation, float $started, ?\Closure $progress = null): ?array
    {
        // بالأداة نفسِها التي يقرأ بها النموذج، وبحارسها: فالجوابُ المحفوظُ يُعاد فحصُه كغيره
        if (($args = self::asks($question)) === null || AskToolRegistry::current()->refusal('hub_waiting', $args, $u) !== null) return null;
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
            'meta' => ['correlation' => $correlation, 'ms' => $ms, 'generator' => self::LABEL, 'live' => false, 'profile' => null, 'usage' => [], 'calls' => 0, 'without_model' => true],
            'waiting' => ['lead' => $lead, 'items' => array_map(fn (array $i) => $i + ['when' => self::when($i)], $told), 'more' => $more]];
    }

    private const LABEL = 'من السجلّات بلا نموذج';

    private static function known(string $w): ?string
    {
        return array_key_exists($w, self::SURE + self::ABOUT + self::WHEN) || in_array($w, self::MINE, true) || in_array($w, self::FILLER, true) ? $w : null;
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
        foreach ($w['by'] as $bucket => $k) $by[] = Inbox::BUCKETS[$bucket]['label'] . ': ' . $k;
        $head = match (true) {
            $n > 0 && $when === 'overdue' => "المتأخّرُ ممّا ينتظرك: {$counted}.",
            $n > 0 => "ينتظرك {$then} {$counted} (" . implode('، ', $by) . ').',
            // مصدرٌ لم يُقرأ لا يُقال عنه «لا شيء»
            $w['failed'] !== [] => "لم أجد فيما قُرئ شيئاً{$of} ينتظرك.",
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
        if ($i['days'] === null) return $i['bucket'] === 0 ? 'طال انتظارُه' : '';
        $at = $i['kind'] === 'meeting' && strlen((string) $i['due']) >= 16 ? ' ' . substr((string) $i['due'], 11, 5) : '';

        return match (true) {
            $i['days'] < 0 => 'فات الموعدُ منذ ' . Counted::of(-$i['days'], 'day'),
            $i['days'] === 0 => 'الموعدُ اليوم' . $at,
            default => 'الموعدُ بعد ' . Counted::of($i['days'], 'day') . $at,
        };
    }
}
