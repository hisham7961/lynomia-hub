<?php

namespace App\Support\Sources\Odoo;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Models\Mirror\OdooSyncRun;
use App\Models\OdooConnection;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Redactor;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **محرّكُ الاستيراد** لحسابٍ واحد: محدودُ الزمن، يستأنف من موضعه، ولا يكرّر صفّاً.
 *
 * الدورةُ لكلِّ كيان: تُفتح (`cursor_write_utc` = لحظةُ بدئها، و`window_from_utc` = ما قبل آخر دورةٍ بعشر دقائق)،
 * ثم تُقلَّب الصفحاتُ بالمعرّف (`cursor_odoo_id`)، ثم تُغلق فيصير `complete_through_utc` لحظةَ بدئها. والصفحةُ
 * ومؤشّرُها في معاملةٍ واحدة: القطعُ في أيِّ موضعٍ يعيد آخرَ صفحةٍ فقط.
 *
 * وبنودُ المستند المعدَّل تُطابَق معه في الدورة نفسِها (`dropLines`): حذفُ بندٍ يعدّل مستندَه.
 * والمحذوفُ في أودو لا يظهر في نافذة التعديل، فيكشفه **التطابقُ الدوريّ** (`sweep`): أرقامُ السجلات وأوقاتُها
 * دون حقولها، على دفعاتٍ بمؤشّرٍ مستقلّ (`<الكيان>#ids`).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/SyncRunner.php (أُعيدت كتابتُه: مؤشّرٌ محفوظ P4، وإمساكُ
 * البند اليتيم P3، وSQL محمول)
 */
final class MirrorSync
{
    public const PAGE = 300;
    public const INDEX_PAGE = 1000;
    public const OVERLAP_MINUTES = 10;
    public const SWEEP_HOURS = 20;
    public const KEEP_RUNS_DAYS = 14;

    /** لا يُوسم محذوفاً أكثرُ من هذا في دفعةِ تطابقٍ واحدة: صلاحيةٌ ضُيّقت تبدو حذفاً */
    private const REMOVAL_FLOOR = ['orders' => 10, 'invoices' => 10, 'order_lines' => 50, 'invoice_lines' => 50];

    private OdooReader $reader;

    private MirrorMapper $mapper;

    private float $deadline;

    private function __construct(private readonly OdooConnection $conn, int $seconds, private readonly bool $allowRemoval)
    {
        $this->reader = new OdooReader($conn, min(30, max(10, $seconds)));
        $this->mapper = new MirrorMapper();
        $this->deadline = microtime(true) + $seconds;
    }

    /** هل لهذا الحساب شركةٌ مربوطةٌ مفعَّلة؟ وإلا فلا نداءَ ولا استيراد */
    public static function wanted(OdooConnection $c): bool
    {
        return $c->active && OdooCompany::query()->where('connection_id', $c->id)->whereNull('removed_at')
            ->whereIn('company_id', CompanyFeatures::onlyEnabled(MirrorScope::FEATURE))->exists();
    }

    /**
     * @return array{status: string, error: ?string, entities: array<string, array{status: string, read: int, error: ?string}>}
     *         `status`: done · partial (نفد الوقت) · failed · busy (تشغيلةٌ أخرى جارية) · off (لا شركةَ مفعَّلة)
     */
    public static function run(OdooConnection $c, int $seconds, ?string $entity = null, bool $allowRemoval = false): array
    {
        if ($entity !== null) ReadModels::spec($entity);
        if (! self::wanted($c)) return ['status' => 'off', 'error' => null, 'entities' => []];

        return self::locked($c, $seconds, fn () => (new self($c, $seconds, $allowRemoval))->all($entity));
    }

    /** يكتشف شركاتِ الحساب دون استيراد — للمالك قبل الربط. لا يحتاج تفعيلاً @return array{status: string, error: ?string, entities: array} */
    public static function discover(OdooConnection $c): array
    {
        return self::locked($c, 30, function () use ($c) {
            try {
                (new self($c, 30, false))->companies();
            } catch (OdooFailure $e) {
                return ['status' => 'failed', 'error' => $e->getMessage(), 'entities' => []];
            }

            return ['status' => 'done', 'error' => null, 'entities' => []];
        });
    }

    public static function hasData(string $connectionId): bool
    {
        return OdooCompany::query()->where('connection_id', $connectionId)->exists();
    }

    /**
     * يحفظ اتصالاً تبدّل خادمُه أو قاعدتُه: المعرّفاتُ نفسُها صارت لسجلاتٍ أخرى. تخرج الصفوفُ القديمة من الأرقام،
     * ويُلغى ربطُ الشركات، ويبدأ الاستيرادُ من أوّله. وتحت القفل، كي لا تكتب تشغيلةٌ جاريةٌ من الخادم القديم بعده.
     *
     * @return bool false = تشغيلةٌ جارية، ولم يُحفظ شيء
     */
    public static function moveSource(OdooConnection $c): bool
    {
        return self::locked($c, 60, function () use ($c) {
            DB::transaction(function () use ($c) {
                $c->save();
                $gone = ['removed_at' => now(), 'updated_at' => now()];
                foreach (ReadModels::FIGURES as $e) DB::table(ReadModels::spec($e)['table'])->where('connection_id', $c->id)->whereNull('removed_at')->update($gone);
                // والأسماءُ تُمحى: ليست أثراً لرقم، وبقاؤها يُلبس عميلَ الخادم الجديد اسمَ القديم
                foreach (['products', 'partners'] as $e) DB::table(ReadModels::spec($e)['table'])->where('connection_id', $c->id)->delete();
                OdooCompany::query()->where('connection_id', $c->id)->update($gone + ['company_id' => null, 'mapped_by' => null, 'mapped_at' => null]);
                OdooSyncCursor::query()->where('connection_id', $c->id)->delete();
                OdooSyncReject::query()->where('connection_id', $c->id)->delete();
            });

            return ['status' => 'done', 'error' => null, 'entities' => []];
        })['status'] === 'done';
    }

    private static function locked(OdooConnection $c, int $seconds, callable $work): array
    {
        // المهلةُ تتجاوز الزمنَ المحدود بما يكفي أطولَ صفحة: قفلُ تشغيلةٍ قُتلت يزول وحدَه
        $lock = Cache::lock('odoo-sync:' . $c->id, $seconds + 180);
        if (! $lock->get()) return ['status' => 'busy', 'error' => 'تشغيلةٌ أخرى جاريةٌ لهذا الحساب', 'entities' => []];
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function all(?string $only): array
    {
        OdooSyncRun::query()->where('connection_id', $this->conn->id)->where('status', 'running')
            ->update(['status' => 'partial', 'error' => 'انقطعت التشغيلة', 'finished_at' => now()]);
        OdooSyncRun::query()->where('connection_id', $this->conn->id)->where('started_at', '<', now()->subDays(self::KEEP_RUNS_DAYS))->delete();

        $entities = $only === null ? array_keys(ReadModels::SPECS) : [$only];
        $out = [];
        $stop = $this->record('companies', $out, fn (OdooSyncRun $run) => $this->companies($run));
        if ($stop === null && $out['companies']['status'] !== 'failed') {
            foreach ($entities as $e) {
                if ($this->late()) break;
                $stop = $this->record($e, $out, fn (OdooSyncRun $run) => $e === 'partners' ? $this->partners($run) : $this->pass($e, $run));
                if ($stop !== null) break;
            }
            foreach ($stop === null ? array_intersect(ReadModels::FIGURES, $entities) : [] as $e) {
                if ($this->late()) break;
                if (! $this->sweepDue($e)) continue;
                // رُفض تطابقُ المستندات فبنودُها تعود ولا تُحذف: الرقمُ يُجمع منها
                $parent = ReadModels::spec($e)['parent'] ?? null;
                $keepAll = $parent !== null && ($out[$parent . '#ids']['status'] ?? 'done') === 'failed';
                $stop = $this->record($e . '#ids', $out, fn (OdooSyncRun $run) => $this->sweep($e, $run, $keepAll));
                if ($stop !== null) break;
            }
        }
        $states = array_column($out, 'status');
        $error = $stop;
        foreach ($out as $r) $error ??= $r['error'];

        return ['status' => in_array('failed', $states, true) ? 'failed'
            : (in_array('partial', $states, true) || $this->unread($entities, $out) ? 'partial' : 'done'), 'error' => $error, 'entities' => $out];
    }

    /** كياناتٌ لم يبلغها الوقت */
    private function unread(array $entities, array $out): bool
    {
        return array_diff($entities, array_keys($out)) !== [];
    }

    /**
     * يسجّل تشغيلةَ كيانٍ ونتيجتَها. والعطلُ يخصّ كيانَه وحده إلا عطلَ الاتصال: يعيد رسالتَه فتقف البقيّة.
     *
     * @param  array<string, array{status: string, read: int, error: ?string}>  $out
     * @param  callable(OdooSyncRun): bool  $work  true = اكتمل
     */
    private function record(string $entity, array &$out, callable $work): ?string
    {
        $run = new OdooSyncRun(['connection_id' => $this->conn->id, 'entity' => $entity, 'status' => 'running', 'started_at' => now(),
            'read_count' => 0, 'created_count' => 0, 'updated_count' => 0, 'skipped_count' => 0]);
        $run->save();
        $stop = null;
        try {
            $run->status = $work($run) ? 'done' : 'partial';
        } catch (\Throwable $e) {
            $ours = $e instanceof OdooFailure;
            // رسالةُ قاعدة البيانات قد تحمل قيمَ الصفّ: لا يُحفظ منها إلا نوعُها، والتفصيلُ في مركز الأخطاء
            $message = $ours ? $e->getMessage() : 'خطأٌ داخليّ في الاستيراد (' . class_basename($e) . ')';
            if (! $ours) \App\Support\Ops\ErrorLog::capture('php', 'استيراد أودو ' . $entity . ': ' . Redactor::sql($e->getMessage()), $e->getFile(), $e->getLine());
            $run->status = 'failed';
            $run->error = mb_substr(Redactor::text($message), 0, 500);
            if ($entity !== 'companies') {
                $cur = $this->cursor($entity);
                $cur->forceFill(['failures' => $cur->failures + 1, 'last_error' => $run->error])->save();
            }
            if ($ours && $e->stopsTheConnection()) $stop = $run->error;
        }
        $run->finished_at = now();
        $run->save();
        $out[$entity] = ['status' => $run->status, 'read' => (int) $run->read_count, 'error' => $run->error];

        return $stop;
    }

    private function late(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    /* ───────────── الشركات ───────────── */

    private function companies(?OdooSyncRun $run = null): bool
    {
        $rows = $this->reader->companies();
        $live = OdooCompany::query()->where('connection_id', $this->conn->id)->whereNull('removed_at')->pluck('odoo_id')->map('intval')->all();
        $ids = array_column($rows, 'id');
        $now = now()->format('Y-m-d H:i:s');
        $put = array_map(fn (array $r) => $this->envelope($r['id'], $now) + [
            'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
            'currency_code' => OdooValue::currency($r['currency_id'] ?? null),
            'source_write_utc' => MirrorMapper::at($r['write_date'] ?? null),
        ], $rows);

        DB::transaction(function () use ($put, $ids, $live, $now) {
            $this->upsert('odoo_companies', $put);
            OdooCompany::query()->where('connection_id', $this->conn->id)->whereNotIn('odoo_id', $ids)->whereNull('removed_at')->update(['removed_at' => $now]);
            // شركةٌ ظهرت بعد أن بدأ الاستيراد: سجلاتُها القديمة خارج نافذة التعديل، فيُعاد من الأوّل.
            // وحتى يكتمل فالأرقامُ «غيرُ متاحة» لا ناقصة.
            if (array_diff($ids, $live) !== []) {
                OdooSyncCursor::query()->where('connection_id', $this->conn->id)->whereIn('entity', ReadModels::FIGURES)->update([
                    'cursor_write_utc' => null, 'cursor_odoo_id' => null, 'window_from_utc' => null, 'complete_through_utc' => null, 'first_completed_at' => null]);
            }
        });

        foreach (OdooCompany::query()->where('connection_id', $this->conn->id)->whereNull('removed_at')->orderBy('odoo_id')->get() as $c) {
            $this->mapper->companies[(int) $c->odoo_id] = ['id' => $c->id, 'currency' => $c->currency_code];
        }
        $this->reader->forCompanies(array_keys($this->mapper->companies));
        $run?->forceFill(['read_count' => count($rows)]);

        return true;
    }

    /* ───────────── الدورة ───────────── */

    /** @param null|callable(list<array<string, mixed>>): list<array<string, mixed>> $keep  تصفيةٌ قبل الحفظ */
    private function pass(string $entity, OdooSyncRun $run, ?callable $keep = null): bool
    {
        $cur = $this->cursor($entity);
        if ($cur->cursor_write_utc === null) {
            $cur->forceFill([
                'cursor_write_utc' => self::nowUtc(), 'cursor_odoo_id' => 0,
                'window_from_utc' => $cur->complete_through_utc === null ? null
                    : self::utc($cur->complete_through_utc)->subMinutes(self::OVERLAP_MINUTES)->format('Y-m-d H:i:s'),
            ])->save();
        }
        $this->retryHeld($entity, $run);

        do {
            $records = $this->reader->page($entity, (int) $cur->cursor_odoo_id, $cur->window_from_utc, self::PAGE);
            $last = count($records) < self::PAGE;
            $total = $last && $cur->first_completed_at === null && $entity !== 'partners' ? $this->reader->count($entity) : null;
            $run->read_count += count($records);
            $next = $last ? [
                'complete_through_utc' => $cur->cursor_write_utc, 'cursor_write_utc' => null, 'cursor_odoo_id' => null, 'window_from_utc' => null,
                'first_completed_at' => $cur->first_completed_at ?? now()->format('Y-m-d H:i:s'),
            ] + ($total === null ? [] : ['source_count' => $total]) : ['cursor_odoo_id' => $records[array_key_last($records)]['id']];
            $gone = $cur->window_from_utc === null ? [] : $this->droppedLines($entity, array_column($records, 'id'));
            $this->ingest($entity, $keep ? $keep($records) : $records, $run, function () use ($cur, $next, $gone) {
                foreach ($gone as $table => $ids) {
                    foreach (array_chunk($ids, 500) as $chunk) DB::table($table)->whereIn('id', $chunk)->update(['removed_at' => now(), 'updated_at' => now()]);
                }
                $cur->forceFill($next + ['failures' => 0, 'last_error' => null])->save();
            });
        } while (! $last && ! $this->late());

        return $last;
    }

    /**
     * بنودٌ عندنا لهذه المستندات المعدَّلة ولم تعد في أودو. وما فاق حدَّ التطابق يُترك له: قد يكون صلاحيةً ضُيّقت.
     *
     * @param  list<int>  $changed
     * @return array<string, list<string>> الجدولُ ⇒ معرّفاتُ صفوفنا
     */
    private function droppedLines(string $entity, array $changed): array
    {
        $lines = ['orders' => 'order_lines', 'invoices' => 'invoice_lines'][$entity] ?? null;
        if ($lines === null || $changed === []) return [];
        $table = ReadModels::spec($lines)['table'];
        $here = DB::table($table . ' as l')->join(ReadModels::spec($entity)['table'] . ' as d', 'd.id', '=', 'l.' . ($entity === 'orders' ? 'order_id' : 'invoice_id'))
            ->where('d.connection_id', $this->conn->id)->whereIn('d.odoo_id', $changed)->whereNull('l.removed_at')->pluck('l.id', 'l.odoo_id')->all();
        if ($here === []) return [];
        $there = [];
        $after = 0;
        do {
            $ids = $this->reader->linesOf($lines, $changed, $after, self::INDEX_PAGE);
            foreach ($ids as $id) $there[$id] = true;
            $after = $ids === [] ? $after : max($ids);
        } while (count($ids) === self::INDEX_PAGE);
        $gone = array_values(array_diff_key($here, $there));

        return $gone === [] || count($gone) > max(self::REMOVAL_FLOOR[$lines], (int) (count($here) / 5)) && ! $this->allowRemoval ? [] : [$table => $gone];
    }

    /** ما أُمسك في تشغيلاتٍ سابقة: يُسأل عنه برقمه. وما لم يعد في أودو يسقط من القائمة */
    private function retryHeld(string $entity, OdooSyncRun $run): void
    {
        $ids = OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $entity)
            ->orderBy('last_tried_at')->orderBy('odoo_id')->limit(self::PAGE)->pluck('odoo_id')->map('intval')->all();
        if ($ids === []) return;
        $records = $this->reader->byIds($entity, $ids);
        $run->read_count += count($records);
        $this->ingest($entity, $records, $run);
        OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $entity)
            ->whereIn('odoo_id', array_diff($ids, array_column($records, 'id')))->delete();
    }

    /**
     * يحفظ دفعةً ومؤشّرَها معاً. والصفُّ المرفوضُ يُمسك وحده.
     *
     * @param  list<array<string, mixed>>  $records
     */
    private function ingest(string $entity, array $records, ?OdooSyncRun $run = null, ?callable $advance = null): void
    {
        $spec = ReadModels::spec($entity);
        if (isset($spec['parent'])) $this->bringParents($spec['parent'], $records, $entity === 'order_lines' ? 'order_id' : 'move_id', $run);

        $now = now()->format('Y-m-d H:i:s');
        $rows = $held = [];
        foreach ($records as $r) {
            try {
                $rows[$r['id']] = $this->envelope($r['id'], $now) + $this->mapper->map($entity, $r);
            } catch (RowRejected $e) {
                $held[$r['id']] = $e->reason;
            }
        }
        DB::transaction(function () use ($spec, $entity, $rows, $held, $now, $run, $advance) {
            $had = $rows === [] ? 0 : DB::table($spec['table'])->where('connection_id', $this->conn->id)->whereIn('odoo_id', array_keys($rows))->count();
            $held += $this->write($spec['table'], $rows);
            $this->hold($entity, $held, array_keys(array_diff_key($rows, $held)), $now);
            if ($run) {
                $run->updated_count += $had;
                $run->created_count += max(0, count($rows) - $had - count(array_intersect_key($held, $rows)));
                $run->skipped_count += count($held);
            }
            if ($advance) $advance();
        });
    }

    /** البندُ قد يسبق مستندَه إلى نافذتنا: يُجلب المستندُ برقمه الآن بدل أن يُتخطّى البند */
    private function bringParents(string $parent, array $records, string $ref, ?OdooSyncRun $run): void
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => OdooValue::id($r[$ref] ?? null), $records))));
        $this->mapper->parents = $this->parents($parent, $ids);
        $missing = array_values(array_diff($ids, array_keys($this->mapper->parents)));
        if ($missing === []) return;
        $found = $this->reader->byIds($parent, $missing);
        if ($found === []) return;
        if ($run) $run->read_count += count($found);
        $this->ingest($parent, $found);
        $this->mapper->parents += $this->parents($parent, $missing);
    }

    /** @return array<int, array{id: string, company: string, currency: string}> */
    private function parents(string $entity, array $ids): array
    {
        return $ids === [] ? [] : DB::table(ReadModels::spec($entity)['table'])->where('connection_id', $this->conn->id)->whereIn('odoo_id', $ids)->whereNull('removed_at')
            ->get(['id', 'odoo_id', 'odoo_company_id', 'currency_code'])
            ->mapWithKeys(fn ($r) => [(int) $r->odoo_id => ['id' => $r->id, 'company' => $r->odoo_company_id, 'currency' => $r->currency_code]])->all();
    }

    /* ───────────── العملاء: من ورد في مستندٍ مستورد وحده ───────────── */

    /** لا تُنسخ دفترُ العناوين كلُّه: يُجلب من له أمرٌ أو فاتورة، ثم تُتابَع تعديلاتُ المعروفين */
    private function partners(OdooSyncRun $run): bool
    {
        while (($ids = $this->unknownPartners()) !== []) {
            if ($this->late()) return false;
            $records = $this->reader->byIds('partners', $ids);
            $run->read_count += count($records);
            $this->ingest('partners', $records, $run);
            // محذوفٌ أو محجوبٌ عن مستخدم القراءة: أثرٌ بلا اسم كي لا يُسأل عنه كلَّ مرّة
            $now = now()->format('Y-m-d H:i:s');
            $this->upsert('odoo_partners', array_map(fn ($id) => ['removed_at' => $now, 'name' => '#' . $id] + $this->envelope($id, $now),
                array_values(array_diff($ids, array_column($records, 'id')))));
        }
        $cur = $this->cursor('partners');
        if ($cur->first_completed_at === null) {
            $cur->forceFill(['first_completed_at' => now(), 'complete_through_utc' => self::nowUtc(), 'failures' => 0, 'last_error' => null])->save();

            return true;
        }

        return $this->pass('partners', $run, function (array $records) {
            $known = array_flip(DB::table('odoo_partners')->where('connection_id', $this->conn->id)
                ->whereIn('odoo_id', array_column($records, 'id'))->pluck('odoo_id')->map('intval')->all());

            return array_values(array_filter($records, fn ($r) => isset($known[$r['id']])));
        });
    }

    /** @return list<int> */
    private function unknownPartners(): array
    {
        $of = fn (string $table, string $col) => DB::table($table . ' as d')->where('d.connection_id', $this->conn->id)->whereNotNull('d.' . $col)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('odoo_partners as p')->whereColumn('p.connection_id', 'd.connection_id')->whereColumn('p.odoo_id', 'd.' . $col))
            ->distinct()->orderBy('d.' . $col)->limit(self::PAGE)->pluck('d.' . $col)->map('intval')->all();
        $ids = array_unique([...$of('odoo_sales_orders', 'partner_odoo_id'), ...$of('odoo_invoices', 'partner_odoo_id'), ...$of('odoo_partners', 'commercial_odoo_id')]);

        return array_slice(array_values($ids), 0, self::PAGE);
    }

    /* ───────────── التطابقُ الدوريّ ───────────── */

    private function sweepDue(string $entity): bool
    {
        if ($this->cursor($entity)->first_completed_at === null) return false;
        $s = $this->cursor($entity . '#ids');

        return $s->cursor_write_utc !== null || $s->complete_through_utc === null
            || self::utc($s->complete_through_utc)->lt(CarbonImmutable::now('UTC')->subHours(self::SWEEP_HOURS));
    }

    /**
     * يطابق أرقامَ السجلات: الغائبُ من أودو يُوسم `removed_at`، والناقصُ عندنا أو المختلفُ وقتُ تعديله
     * (أو العائدُ بعد غياب) يُعاد جلبُه.
     */
    private function sweep(string $entity, OdooSyncRun $run, bool $keepAll = false): bool
    {
        $table = ReadModels::spec($entity)['table'];
        $mine = fn () => DB::table($table)->where('connection_id', $this->conn->id)->whereIn('odoo_company_id', array_column($this->mapper->companies, 'id'));
        $cur = $this->cursor($entity . '#ids');
        if ($cur->cursor_write_utc === null) {
            $total = $this->reader->count($entity);
            if ($total === 0 && $mine()->whereNull('removed_at')->exists() && ! $this->allowRemoval) {
                throw new OdooFailure(OdooFailure::REJECTED, 'يقول أودو إنه لا سجلاتَ لديه ولدينا منها — لم يُحذف شيء. راجع صلاحياتِ مستخدم القراءة');
            }
            $cur->forceFill(['cursor_write_utc' => self::nowUtc(), 'cursor_odoo_id' => 0, 'source_count' => $total])->save();
            $this->cursor($entity)->forceFill(['source_count' => $total])->save();
        }
        do {
            $after = (int) $cur->cursor_odoo_id;
            $there = $this->reader->index($entity, $after, self::INDEX_PAGE);
            $last = count($there) < self::INDEX_PAGE;
            $upto = $last ? null : array_key_last($there);
            $here = $mine()->where('odoo_id', '>', $after)->when($upto !== null, fn ($q) => $q->where('odoo_id', '<=', $upto))
                ->get(['odoo_id', 'source_write_utc', 'removed_at'])->keyBy(fn ($r) => (int) $r->odoo_id);
            $alive = $here->whereNull('removed_at');
            $gone = $keepAll ? [] : $alive->keys()->reject(fn ($id) => isset($there[$id]))->values()->all();
            if (count($gone) > max(self::REMOVAL_FLOOR[$entity], (int) ($alive->count() / 5)) && ! $this->allowRemoval) {
                throw new OdooFailure(OdooFailure::REJECTED, 'غاب من أودو ' . count($gone) . ' سجلاً دفعةً واحدة — لم يُحذف شيء. إن كان الحذفُ مقصوداً فشغّل hub:odoo-sync --allow-removal');
            }
            $again = array_keys(array_filter($there, fn ($w, $id) => ! ($h = $here->get($id)) || $h->removed_at !== null || $h->source_write_utc !== MirrorMapper::at($w), ARRAY_FILTER_USE_BOTH));
            $run->read_count += count($there);
            foreach (array_chunk($again, self::PAGE) as $chunk) $this->ingest($entity, $this->reader->byIds($entity, $chunk), $run);

            DB::transaction(function () use ($table, $gone, $cur, $last, $upto) {
                foreach (array_chunk($gone, 500) as $chunk) {
                    DB::table($table)->where('connection_id', $this->conn->id)->whereIn('odoo_id', $chunk)->update(['removed_at' => now(), 'updated_at' => now()]);
                }
                $cur->forceFill(($last ? ['complete_through_utc' => $cur->cursor_write_utc, 'cursor_write_utc' => null, 'cursor_odoo_id' => null,
                    'first_completed_at' => $cur->first_completed_at ?? now()] : ['cursor_odoo_id' => $upto]) + ['failures' => 0, 'last_error' => null])->save();
            });
        } while (! $last && ! $this->late());

        return $last;
    }

    /* ───────────── الكتابة ───────────── */

    /** @return array<string, mixed> */
    private function envelope(int $odooId, string $now): array
    {
        return ['id' => (string) Str::uuid(), 'connection_id' => $this->conn->id, 'odoo_id' => $odooId, 'synced_at' => $now, 'removed_at' => null,
            'transform_version' => MirrorMapper::VERSION, 'created_at' => $now, 'updated_at' => $now];
    }

    private function upsert(string $table, array $rows): void
    {
        if ($rows === []) return;
        $update = array_values(array_diff(array_keys(reset($rows)), ['id', 'connection_id', 'odoo_id', 'created_at']));
        DB::table($table)->upsert(array_values($rows), ['connection_id', 'odoo_id'], $update);
    }

    /** الدفعةُ معاً؛ فإن رفضت القاعدةُ صفّاً أُعيدت صفّاً صفّاً وأُمسك المرفوضُ وحده @return array<int, string> المرفوض */
    private function write(string $table, array $rows): array
    {
        try {
            DB::transaction(fn () => $this->upsert($table, $rows));

            return [];
        } catch (QueryException $e) {
            if (! $this->rowsFault($e)) throw $e;
        }
        $held = [];
        foreach ($rows as $id => $row) {
            try {
                DB::transaction(fn () => $this->upsert($table, [$row]));
            } catch (QueryException $e) {
                if (! $this->rowsFault($e)) throw $e;
                $held[$id] = 'write';
            }
        }

        return $held;
    }

    /** ‏22xxx قيمةٌ لا تصلح و23xxx قيدٌ خُرق: عيبُ الصفّ. وما سواهما عيبُ القاعدة أو المخطّط فلا يُلصق بالصفّ */
    private function rowsFault(QueryException $e): bool
    {
        return in_array(substr((string) $e->getCode(), 0, 2), ['22', '23'], true);
    }

    /** @param array<int, string> $held @param list<int> $written */
    private function hold(string $entity, array $held, array $written, string $now): void
    {
        $mine = fn () => OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $entity);
        if ($written !== []) $mine()->whereIn('odoo_id', $written)->delete();
        foreach ($held as $id => $code) {
            $r = $mine()->where('odoo_id', $id)->orderBy('id')->first() ?? new OdooSyncReject(['connection_id' => $this->conn->id, 'entity' => $entity, 'odoo_id' => $id, 'attempts' => 0]);
            $r->forceFill(['code' => $code, 'attempts' => $r->attempts + 1, 'last_tried_at' => $now])->save();
        }
    }

    private function cursor(string $entity): OdooSyncCursor
    {
        $c = OdooSyncCursor::query()->firstOrCreate(['connection_id' => $this->conn->id, 'entity' => $entity], ['failures' => 0]);

        return $c->wasRecentlyCreated ? $c->refresh() : $c;
    }

    private static function nowUtc(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }

    private static function utc(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored, 'UTC');
    }
}
