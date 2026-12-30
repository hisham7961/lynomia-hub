<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **الحسمُ مرّةً واحدة، بعمليتين حقيقيّتين على MySQL** (D-036): معتمِدان يحسمان الطلبَ نفسَه في اللحظة
 * نفسِها — واحدٌ يعتمد وآخرُ يرفض — فينجح واحدٌ وتُسجَّل محاولةُ الآخر. وتقديمان متزامنان من الشخص نفسِه
 * على السجل نفسِه لا يتركان معلَّقين. (SQLite في الذاكرة لا يشترك فيه اتصالان.)
 */
class ApprovalRaceTest extends TestCase
{
    private const ROUNDS = 8;

    public function test_two_people_deciding_at_once_and_two_submissions_at_once(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        $tag = 'aprace-' . Str::lower(Str::random(8));
        $rid = (string) Str::uuid();
        $u = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];     // معتمِدان وصاحبُ الطلب
        $now = ['created_at' => now(), 'updated_at' => now()];
        $tasks = $aps = [];
        try {
            $db->table('roles')->insert(['id' => $rid, 'name' => $tag, 'is_owner' => false, 'scope' => 'all', 'flags' => json_encode(['approve' => 1]),
                'matrix' => json_encode(['tasks' => ['v' => 1, 'a' => 1, 'e' => 1], 'approvals' => ['v' => 1]])] + $now);
            foreach ($u as $i => $id) {
                $db->table('users')->insert(['id' => $id, 'name' => $tag . $i, 'email' => $tag . $i . '@test.local', 'password' => 'x', 'role_id' => $rid, 'status' => 'نشط'] + $now);
            }
            for ($i = 0; $i < self::ROUNDS; $i++) {
                $tasks[] = $t = (string) Str::uuid();
                $aps[] = $a = (string) Str::uuid();
                $db->table('tasks')->insert(['id' => $t, 'title' => $tag, 'status' => 'جديدة', 'version' => 1] + $now);
                $db->table('approvals')->insert(['id' => $a, 'title' => $tag, 'type' => 'عملية محمية', 'status' => 'معلّق', 'mod' => 'tasks', 'record_id' => $t, 'op' => 'e',
                    'payload' => json_encode(['title' => $tag . ' منفَّذ']), 'meta' => json_encode(['ver' => 1]), 'requested_by' => $u[2], 'version' => 1] + $now);
            }

            $sum = $this->race([[$u[0], 'decide', 'approve', $aps], [$u[1], 'decide', 'reject', $aps]]);
            $this->assertSame(self::ROUNDS, $sum['decided'], 'حُسم طلبٌ مرّتين، أو لم يُحسم');
            $this->assertSame(self::ROUNDS, $sum['refused']);
            foreach ($aps as $i => $id) {
                $events = $db->table('approval_events')->where('approval_id', $id)->orderBy('id')->get();
                $this->assertCount(1, $events->whereIn('action', ['approved', 'rejected']), 'قراران على طلبٍ واحد');
                $this->assertSame(['already_decided'], $events->where('action', 'refused')->pluck('reason')->all());
                $row = $db->table('approvals')->where('id', $id)->first();
                $won = $events->whereIn('action', ['approved', 'rejected'])->first();
                $this->assertSame([$won->actor_id, $won->to_status], [$row->decided_by, $row->status]);
                // والسجلُّ تغيّر إن اعتُمد ولم يتغيّر إن رُفض
                $this->assertSame($row->status === 'معتمد' ? $tag . ' منفَّذ' : $tag, $db->table('tasks')->where('id', $tasks[$i])->value('title'));
            }
            $this->assertSame($db->table('approvals')->whereIn('id', $aps)->where('status', 'معتمد')->count(), $sum['did']);

            // شخصٌ واحدٌ يقدّم من نافذتين في اللحظة نفسها
            $sum = $this->race([[$u[2], 'submit', '-', $tasks], [$u[2], 'submit', '-', $tasks]]);
            $this->assertSame(2 * self::ROUNDS, $sum['submitted']);
            foreach ($tasks as $t) {
                $mine = $db->table('approvals')->where('record_id', $t)->whereNotIn('id', $aps)->get();
                $this->assertCount(2, $mine);
                $this->assertCount(1, $mine->where('status', 'معلّق'), 'بقي طلبان معلّقان من الشخص نفسه على السجل نفسه');
                $this->assertSame($mine->where('status', 'معلّق')->first()->id, $mine->where('closed_as', 'superseded')->first()->superseded_by);
            }
        } finally {
            $all = $db->table('approvals')->whereIn('record_id', $tasks)->pluck('id')->all();
            $db->table('approval_events')->whereIn('approval_id', $all)->delete();
            $db->table('record_versions')->whereIn('record_id', [...$all, ...$tasks])->delete();
            $db->table('approvals')->whereIn('id', $all)->delete();
            $db->table('tasks')->whereIn('id', $tasks)->delete();
            $db->table('notifications_hub')->whereIn('record_id', $all)->delete();
            $db->table('audits')->whereIn('user_id', $u)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);   // وإلا انكسر فحصُ السلسلة بعده
            $db->table('users')->whereIn('id', $u)->delete();
            $db->table('roles')->where('id', $rid)->delete();
            DB::purge('race');
        }
    }

    /** صاحبُ الدور ومالكُ النظام على الخطوة نفسِها (D-038): تُؤخذ مرّةً، ونقرةُ الثاني لا تأخذ خطوةَ من بعده */
    public function test_one_step_of_a_chain_is_taken_once(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        $tag = 'chrace-' . Str::lower(Str::random(8));
        [$staff, $owners] = [(string) Str::uuid(), (string) Str::uuid()];
        $u = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];   // صاحبُ الدور، ومن بعده، والمالك، وصاحبُ الطلب
        $now = ['created_at' => now(), 'updated_at' => now()];
        $aps = [];
        try {
            $db->table('roles')->insert(['id' => $staff, 'name' => $tag, 'is_owner' => false, 'scope' => 'all', 'flags' => json_encode(['approve' => 1]),
                'matrix' => json_encode(['approvals' => ['v' => 1]])] + $now);
            $db->table('roles')->insert(['id' => $owners, 'name' => $tag . 'o', 'is_owner' => true, 'scope' => 'all', 'flags' => '[]', 'matrix' => '[]'] + $now);
            foreach ($u as $i => $id) {
                $db->table('users')->insert(['id' => $id, 'name' => $tag . $i, 'email' => $tag . $i . '@test.local', 'password' => 'x', 'role_id' => $i === 2 ? $owners : $staff, 'status' => 'نشط'] + $now);
            }
            for ($i = 0; $i < self::ROUNDS; $i++) {
                $aps[] = $a = (string) Str::uuid();
                $db->table('approvals')->insert(['id' => $a, 'title' => $tag, 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $u[3], 'approver_id' => $u[1],
                    'chain' => json_encode([$u[0]]), 'turn_id' => $u[0], 'version' => 1,
                    'meta' => json_encode(['chain_mode' => 'ordered', 'chain_steps' => [$u[0], $u[1]], 'chain_step' => 1, 'chain_taken' => []])] + $now);
            }

            $sum = $this->race([[$u[0], 'decide', 'approve', $aps, '1'], [$u[2], 'decide', 'approve', $aps, '1']]);
            $this->assertSame([self::ROUNDS, self::ROUNDS, 0], [$sum['steps'], $sum['refused'], $sum['decided']], 'أُخذت خطوتان بنقرتين على خطوةٍ واحدة');
            foreach ($aps as $id) {
                $this->assertSame([$u[1], 'معلّق'], [$db->table('approvals')->where('id', $id)->value('turn_id'), $db->table('approvals')->where('id', $id)->value('status')]);
                $this->assertSame(1, $db->table('approval_events')->where('approval_id', $id)->where('action', 'step')->count());
            }
        } finally {
            $db->table('approval_events')->whereIn('approval_id', $aps)->delete();
            $db->table('record_versions')->whereIn('record_id', $aps)->delete();
            $db->table('approvals')->whereIn('id', $aps)->delete();
            $db->table('notifications_hub')->whereIn('record_id', $aps)->delete();
            $db->table('audits')->whereIn('user_id', $u)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            $db->table('users')->whereIn('id', $u)->delete();
            $db->table('roles')->whereIn('id', [$staff, $owners])->delete();
            DB::purge('race');
        }
    }

    /** @param list<array{0:string,1:string,2:string,3:list<string>,4?:string}> $workers @return array<string,int> */
    private function race(array $workers): array
    {
        $env = array_filter(getenv(), 'is_string');
        $at = microtime(true) + 3;
        $procs = [];
        foreach ($workers as $w) {
            [$uid, $do, $what, $ids] = $w;
            $p = proc_open([PHP_BINARY, base_path('tests/Support/approval_race_worker.php'), (string) $at, $uid, $do, $what, implode(',', $ids), ...array_slice($w, 4)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $procs[] = [$p, $pipes];
        }
        $sum = ['decided' => 0, 'did' => 0, 'refused' => 0, 'submitted' => 0, 'steps' => 0];
        foreach ($procs as [$p, $pipes]) {
            $said = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($p), 'سقطت عمليةٌ: ' . mb_substr($said . $err, 0, 1500));
            foreach ((array) json_decode((string) $said, true) as $k => $v) $sum[$k] += $v;
        }

        return $sum;
    }
}
