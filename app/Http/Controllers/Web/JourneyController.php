<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Support\Finance\Currency;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;

/**
 * رحلة العميل: كل ما جرى معه في خيط زمني واحد — عروض، عقود، اجتماعات،
 * قرارات، فواتير (بمطابقة اسم الطرف)، وتعليقات فريقك عليه.
 *
 * والمحجوبُ عن دور القارئ لا يظهر فيها ولا يُشتقّ منه رقم (FieldMask).
 */
class JourneyController extends Controller
{
    /** ما يُعرض من كلِّ صنفٍ في الخيط؛ والأعدادُ والمجاميعُ من القاعدة لا من المعروض */
    private const SHOWN = 100;

    public function show(string $id)
    {
        abort_unless(hub_can(auth()->user(), 'clients', 'v'), 403);
        $client = hub_scope(Client::query(), 'clients')->findOrFail($id);
        \App\Support\Access\RecordReads::saw('clients', (string) $client->id, 'page');
        $name = trim((string) $client->name);
        FieldMask::rows('clients', $client);

        $events = [];
        $add = function ($at, string $ico, string $label, string $title, ?string $url, ?string $status = null) use (&$events) {
            if (! $at) return;
            $events[] = ['at' => (string) $at, 'ico' => $ico, 'label' => $label,
                         'title' => $title, 'url' => $url, 'status' => $status];
        };

        $add($client->created_at, '🌱', 'البداية', 'سُجّل العميل في النظام', null);

        // الوحدات التي تشير للعميل بحقل مرجعي صريح — التذاكر كانت الحلقة المفقودة
        // الوحيدة في الرؤية الشاملة (معلّقة على نص حر) حتى v2.144
        $counts = [];
        foreach ([['quotes', '🧾', 'عرض سعر'], ['contracts', '📜', 'عقد'],
                  ['meetings', '🤝', 'اجتماع'], ['decisions', '⚖️', 'قرار'],
                  ['tickets', '🎫', 'تذكرة']] as [$mk, $ico, $lbl]) {
            $md = hub_mod($mk);
            // ومن حُجب عنه حقلُ «العميل» في الابن حُجبت عنه الصلةُ نفسُها
            if (! $md || ! hub_can(auth()->user(), $mk, 'v') || FieldMask::hidden($mk, 'clientId')) continue;
            $sc = hub_status_col($mk);
            // النطاق يُفرض على الابن نفسه: رؤية العميل لا تمنح رؤية عروضه وعقوده
            $q = hub_scope(DB::table($md['table'])->whereNull('deleted_at'), $mk)->where('client_id', $client->id);
            $counts[$mk] = (clone $q)->count();
            $rows = $q->orderByDesc('created_at')->orderByDesc('id')->limit(self::SHOWN)
                ->get(array_values(array_unique(array_filter(['id', hub_display_col($mk), $sc, 'created_at']))));
            foreach (FieldMask::rows($mk, $rows) as $r) {
                $add($r->created_at, $ico, $lbl, FieldMask::title($mk, $r) ?: $r->id,
                    route('m.show', [$mk, $r->id]), $sc ? $r->{$sc} : null);
            }
        }

        $fin = $this->money($client, $name, $add);

        // تعليقات الفريق على سجل العميل
        $comments = DB::table('comments')->whereNull('deleted_at')
            ->where('module', 'clients')->where('record_id', $client->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SHOWN)
            ->get(['id', 'body', 'user_id', 'created_at']);
        $users = DB::table('users')->whereIn('id', $comments->pluck('user_id'))->pluck('name', 'id');
        foreach ($comments as $c) {
            $add($c->created_at, '💬', 'تعليق — ' . ($users[$c->user_id] ?? '؟'),
                \Illuminate\Support\Str::limit((string) $c->body, 90),
                route('m.show', ['clients', $client->id]) . '#c-' . $c->id);
        }

        // الأقدم أولاً — رحلة تُقرأ من بدايتها
        usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));

        return view('journey', ['client' => $client, 'name' => FieldMask::text('clients', 'name', $name), 'events' => $events, 'fin' => $fin,
            'counts' => $counts, 'cut' => max([0, $fin['count'], ...array_values($counts)]) > self::SHOWN ? self::SHOWN : null]);
    }

    /**
     * مستنداتُه المالية في الخيط، وحسابُه من **فواتير المبيعات الحيّة وحدَها**: الدفعةُ والمصروفُ
     * والمسودةُ والملغاةُ ليست «فواتيره». وكلُّ عملةٍ وحدَها — لا جمعَ لعملتين.
     *
     * والمطابقةُ بالمرجع الصريح أولاً، ثم باسم الطرف لما لم يُرحَّل بعد (الأسماء المكرّرة لا
     * تُرحَّل عمداً). والصفحةُ تقول أيّهما جاء من أين.
     *
     * @return array{see: ?bool, count: int, linked: int, byName: int, money: array<string, array{total: float, paid: float}>, total: float, paid: float}
     */
    private function money(Client $client, string $name, \Closure $add): array
    {
        // `see`: يرى الماليةَ · null صلتُها محجوبةٌ عن دوره · false لا يملك وحدتَها أصلاً
        $fin = ['see' => false, 'count' => 0, 'linked' => 0, 'byName' => 0, 'money' => [], 'total' => 0.0, 'paid' => 0.0];
        $byRef = ! FieldMask::hidden('fin', 'clientId');
        $byName = $name !== '' && ! FieldMask::hidden('fin', 'partner') && ! FieldMask::hidden('clients', 'name');
        if (! hub_can(auth()->user(), 'fin', 'v')) return $fin;
        if (! $byRef && ! $byName) return ['see' => null] + $fin;

        $q = hub_scope(DB::table('fin_documents')->whereNull('deleted_at'), 'fin')->where(fn ($w) => $w
            ->when($byRef, fn ($x) => $x->where('client_id', $client->id))
            ->when($byName, fn ($x) => $x->orWhere(fn ($y) => $y->whereNull('client_id')->where('partner', $name))));
        $fin['see'] = true;
        $fin['count'] = (clone $q)->count();
        $fin['linked'] = (clone $q)->whereNotNull('client_id')->count();
        $fin['byName'] = $fin['count'] - $fin['linked'];

        // «فاتورة» المجرّدة: مستنداتٌ أقدمُ من تسمية «فاتورة مبيعات»
        $sums = hub_fin_not_dead(clone $q)->whereIn('kind', ['فاتورة مبيعات', 'فاتورة'])
            ->groupBy('currency')->orderBy('currency')
            ->get(['currency', DB::raw('SUM(COALESCE(total,0)) as total'), DB::raw('SUM(COALESCE(paid,0)) as paid')]);
        foreach ($sums as $s) {
            $cur = Currency::canon($s->currency);
            $fin['money'][$cur] = ['total' => ($fin['money'][$cur]['total'] ?? 0.0) + (float) $s->total,
                                   'paid' => ($fin['money'][$cur]['paid'] ?? 0.0) + (float) $s->paid];
        }
        // مجموعٌ واحدٌ حين تكون العملةُ واحدة
        if (count($fin['money']) === 1) $fin = reset($fin['money']) + $fin;

        $docs = $q->orderByDesc(FieldMask::hidden('fin', 'date') ? 'created_at' : DB::raw('COALESCE(date, created_at)'))->orderByDesc('id')
            ->limit(self::SHOWN)->get(['id', 'doc_no', 'kind', 'date', 'created_at', 'total', 'currency', 'state']);
        [$hideTotal, $hideCur] = [FieldMask::hidden('fin', 'total'), FieldMask::hidden('fin', 'currency')];
        foreach (FieldMask::rows('fin', $docs) as $d) {
            $amount = $hideTotal ? '' : trim(number_format((float) $d->total, 2) . ' ' . ($hideCur ? '' : Currency::canon($d->currency)));
            $add($d->date ?: $d->created_at, '💵', $d->kind ?: 'مستند مالي',
                implode(' — ', array_filter([FieldMask::title('fin', $d), $amount])),
                route('m.show', ['fin', $d->id]), $d->state);
        }

        return $fin;
    }
}
