<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Task;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * سجلُّ الملاحظات: يكتب ما وجده فحصٌ في مدّة، ويُغلق ما زال، ولا يمسّ ما قاله إنسان.
 *
 *  - الملاحظةُ نفسُها بشرطها وسجلِّها صفٌّ واحد مهما أُعيد الفحص، وتعود بقرارها إن زالت ثم عادت كما كانت.
 *  - ما تبدّل مبلغُه أو يومُه (`state`) يعود إلى الانتظار، ومعه ما قيل فيه من قبل.
 *  - ما غاب عن الجواب يُغلق إن قُرئ كلُّ ما في المدّة وحدَه: فحصٌ لم يُجرَ لا يشفي شيئاً.
 *  - لا تُحفظ من المدّة الواحدة أكثرُ من `STORED` ملاحظةٍ تنتظر قراراً، أكبرُها أوّلاً. والعددُ كلُّه في `books_checks`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/FindingRegister.php
 */
final class FindingRegister
{
    public const STORED = 300;

    public static function print(string $check, array $row): string
    {
        return hash('sha256', implode('|', [$check, $row['condition'], $row['source'], $row['identity']]));
    }

    public static function digest(string $state): string
    {
        return sha1($state);
    }

    public static function keep(string $companyId, string $check, string $from, string $to, AuditAnswer $x): void
    {
        $now = now();
        DB::transaction(function () use ($companyId, $check, $from, $to, $x, $now) {
            $row = ['to_day' => $to, 'status' => $x->status, 'code' => $x->code, 'said' => $x->said === null ? null : mb_substr($x->said, 0, 400), 'examined' => $x->examined, 'affected' => count($x->rows),
                'notes' => $x->notes === [] ? null : json_encode($x->notes, JSON_UNESCAPED_UNICODE), 'checked_at' => $now, 'updated_at' => $now];
            $key = ['company_id' => $companyId, 'check_key' => $check, 'from_day' => $from];
            // الصفُّ يُحجز أوّلاً ثم يُقفل: تشغيلان معاً يتتابعان
            DB::table('books_checks')->insertOrIgnore($key + $row + ['id' => (string) Str::uuid(), 'created_at' => $now]);
            DB::table('books_checks')->where($key)->lockForUpdate()->orderBy('id')->first();
            DB::table('books_checks')->where($key)->update($row);

            $held = DB::table('books_findings')->where($key)->lockForUpdate()->orderBy('id')->get(['id', 'fingerprint', 'state', 'gone_at', 'decision', 'decided_state', 'task_id', 'amount', 'facts'])->keyBy('fingerprint');
            $closed = self::closedTasks($held->where('decision', 'task')->pluck('task_id')->filter()->all());
            $still = $new = [];
            $waiting = 0;
            foreach ($x->rows as $r) {
                $print = self::print($check, $r);
                $state = self::digest($r['state']);
                $was = $held[$print] ?? null;
                if ($was === null) {
                    $new[$print] ??= $r;
                    continue;
                }
                $still[$was->id] = true;
                $done = $was->decision === 'task' && (isset($closed[$was->task_id]) || $was->task_id === null);
                if ($was->decision === null || $done || $was->decided_state !== $state) $waiting++;
                $facts = self::json($r['facts']);
                if ($was->state !== $state || $was->gone_at !== null || $done || ! self::same($was->amount, $r['amount']) || json_decode((string) $was->facts, true) != $r['facts']) {
                    DB::table('books_findings')->where('id', $was->id)->update(self::columns($r) + ['facts' => $facts, 'state' => $state, 'gone_at' => null, 'last_seen_at' => $now, 'updated_at' => $now]
                        + ($was->gone_at !== null ? ['back_at' => $now] : []) + ($done ? ['decision' => null, 'decided_state' => null] : []));
                }
            }
            foreach (array_chunk(array_keys($still), 500) as $ids) DB::table('books_findings')->whereIn('id', $ids)->update(['last_seen_at' => $now]);

            uasort($new, fn (array $a, array $b) => BigDecimal::of($b['amount'] ?? '0')->abs()->compareTo(BigDecimal::of($a['amount'] ?? '0')->abs()) ?: strcmp((string) $b['day'], (string) $a['day']) ?: strcmp($a['record'], $b['record']));
            $insert = [];
            foreach (array_slice($new, 0, max(0, self::STORED - $waiting), true) as $print => $r) {
                $insert[] = self::columns($r) + ['id' => (string) Str::uuid(), 'company_id' => $companyId, 'odoo_company_id' => $r['source'], 'check_key' => $check, 'found_as' => $r['condition'], 'fingerprint' => $print, 'from_day' => $from,
                    'facts' => self::json($r['facts']), 'state' => self::digest($r['state']), 'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($insert, 100) as $some) DB::table('books_findings')->insertOrIgnore($some);

            if (! $x->whole()) return;
            $gone = $held->filter(fn ($f) => $f->gone_at === null && ! isset($still[$f->id]))->pluck('id')->all();
            foreach (array_chunk($gone, 500) as $ids) DB::table('books_findings')->whereIn('id', $ids)->update(['gone_at' => $now, 'updated_at' => $now]);
        }, 3);
    }

    /** ما يتبدّل من الملاحظة بين فحصٍ وآخر @param array<string, mixed> $r @return array<string, mixed> */
    private static function columns(array $r): array
    {
        return ['kind' => $r['kind'], 'record' => $r['record'], 'reference' => $r['reference'], 'day' => $r['day'], 'amount' => $r['amount'], 'currency_code' => $r['currency'], 'partner_odoo_id' => $r['partner'],
            'open' => $r['open'] === null ? null : self::json($r['open'])];
    }

    private static function same(mixed $a, ?string $b): bool
    {
        if ($a === null || $b === null) return $a === null && $b === null;

        return BigDecimal::of((string) $a)->isEqualTo(BigDecimal::of($b)->toScale(6, \Brick\Math\RoundingMode::HalfUp));
    }

    /** @param array<mixed> $v */
    private static function json(array $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** مهامُّ أُغلقت أو حُذفت: ما زال شرطُها قائماً @param list<string> $ids @return array<string, true> */
    private static function closedTasks(array $ids): array
    {
        $out = array_fill_keys(array_map('strval', $ids), true);
        foreach (Task::query()->whereIn('id', $ids)->get(['id', 'status']) as $t) if (! hub_is_closed($t->status)) unset($out[(string) $t->id]);

        return $out;
    }
}
