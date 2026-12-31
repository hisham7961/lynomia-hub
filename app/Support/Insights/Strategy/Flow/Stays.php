<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Support\Platform\Counted;
use Illuminate\Support\Facades\DB;

/**
 * كم بقي كلُّ سجلٍّ في كلِّ مرحلة، من سجلِّ التدقيق: يحمل كلُّ تغيُّرِ حالٍ وقتَه وما كان قبله. قيدٌ لا يبدأ مما انتهى إليه ما
 * سبقه يعني أن الحالَ تغيّرت بينهما بلا أثر، فلا يُخمَّن متى، بل يُعدّ السجلُّ فيما لم يُقَس.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Process/{Mining,Middle}.php
 *
 * @phpstan-type Path array{stays: list<array{stage: ?string, from: ?int, to: int}>, stage: ?string, since: ?int, born: ?int, done: ?int, moves: list<int>, back: list<int>}
 */
final class Stays
{
    private const CHUNK = 500;

    /**
     * @param  list<\stdClass>  $rows  فيها id وstatus وcreated_at و`at` وقتُ النهاية إن كان لوحدته عمودٌ له
     * @return array<string, Path> بمعرّف السجل. `since` متى دخل مرحلتَه الحاليّة، و`born` متى فُتح، و`done` متى انتهى، و`back` متى عاد إلى مرحلةٍ خرج منها
     */
    public static function of(string $module, array $rows): array
    {
        $out = [];
        foreach (array_chunk($rows, self::CHUNK) as $some) {
            $said = [];
            $q = DB::table('audits')->where('module', $module)->whereIn('record_id', array_map(fn (\stdClass $r) => (string) $r->id, $some))
                ->where(fn ($w) => $w->where('action', 'إضافة')->orWhere(fn ($m) => $m->where('action', 'تعديل')->whereNotNull('after->status')));
            foreach ($q->orderBy('id')->get(['record_id', 'action', 'created_at', 'before->status as came', 'after->status as went']) as $a) $said[(string) $a->record_id][] = $a;
            foreach ($some as $r) $out[(string) $r->id] = self::path($module, $r, $said[(string) $r->id] ?? []);
        }

        return $out;
    }

    /** المدةُ كما تُقرأ بعد «خلال» و«بقي»: بالدقائق ثم الساعات ثم الأيام */
    public static function said(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => 'أقل من دقيقة',
            $seconds < 5400 => Counted::of(intdiv($seconds + 30, 60), 'minutes'),
            $seconds < 172800 => Counted::of(intdiv($seconds + 1800, 3600), 'hours'),
            default => Counted::of(intdiv($seconds + 43200, 86400), 'day'),
        };
    }

    /** @param list<int> $all */
    public static function median(array $all): ?int
    {
        if ($all === []) return null;
        sort($all);
        $n = count($all);

        return $n % 2 === 1 ? $all[intdiv($n, 2)] : intdiv($all[intdiv($n, 2) - 1] + $all[intdiv($n, 2)], 2);
    }

    /** @param list<\stdClass> $said قيودُه بترتيب كتابتها @return Path */
    private static function path(string $module, \stdClass $r, array $said): array
    {
        // فتحُه معلومٌ إن كُتب في سجل التدقيق. ما أُدخل بلا قيدٍ لا يُعرف متى دخل مرحلتَه الأولى
        $birth = null;
        $moves = [];
        foreach ($said as $a) {
            if ($a->action === 'إضافة') $birth ??= $a;
            else $moves[] = $a;
        }
        $born = $birth === null ? null : (int) strtotime((string) $r->created_at);
        $stage = Stages::of($module, $birth->went ?? ($moves[0]->came ?? null) ?? ($moves === [] ? $r->status : null));
        [$since, $stays, $times, $back, $seen] = [$born, [], [], [], [(string) $stage => true]];
        foreach ($moves as $a) {
            $came = $a->came === null ? $stage : Stages::of($module, $a->came);
            if ($came !== $stage) [$stage, $since] = [$came, null];
            $went = Stages::of($module, $a->went);
            if ($went === $stage) continue;   // الحالُ نفسُها بكتابةٍ أخرى
            $at = (int) strtotime((string) $a->created_at);
            $stays[] = ['stage' => $stage, 'from' => $since === null ? null : min($since, $at), 'to' => $at];
            $times[] = $at;
            if (isset($seen[(string) $went])) $back[] = $at;
            $seen[(string) $went] = true;
            [$stage, $since] = [$went, $at];
        }
        $now = Stages::of($module, $r->status);
        if ($now !== $stage) [$stage, $since] = [$now, null];
        $over = $stage !== null && Stages::ends($module, $stage);
        $done = ! $over ? null : $since ?? (Stages::stamps($module, $stage) && filled($r->at ?? null) ? (int) strtotime((string) $r->at) : null);

        return ['stays' => $stays, 'stage' => $stage, 'since' => $since, 'born' => $born, 'done' => $done, 'moves' => $times, 'back' => $back];
    }
}
