<?php

namespace App\Support\Reports;

use App\Models\ReportSchedule;
use App\Models\ReportScheduleUser;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\SchemaCache;
use App\Support\Reports\Schedule\Recurrence;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * التقاريرُ المحفوظةُ باسمٍ ومواعيدُها. المحفوظُ هو السؤالُ لا الجواب: صفٌّ في `saved_views` القائم بوحدة `report`،
 * والفترةُ النسبيّةُ تبقى نسبيّة. والأرقامُ تُقرأ بحقِّ من يفتحها يومَ يفتحها.
 */
final class SavedReports
{
    public const LIMIT = 30;
    public const MAX_PEOPLE = 20;
    public const AUDIT_ON = 'جدولة تقرير';
    public const AUDIT_OFF = 'إيقاف جدولة تقرير';

    public static function save(User $u, ReportRun $run, string $name): SavedView
    {
        if (self::rows($u)->count() >= self::LIMIT) throw ValidationException::withMessages(['name' => 'بلغت حدَّ ' . self::LIMIT . ' تقريراً محفوظاً. احذف واحداً أوّلاً']);

        return SavedView::create(['user_id' => $u->id, 'module' => SavedView::REPORT, 'name' => $name, 'query' => http_build_query(['report' => $run->def->key] + $run->filters->link())]);
    }

    public static function find(User $u, string $id): ?SavedView
    {
        return SavedView::query()->where('user_id', $u->id)->where('module', SavedView::REPORT)->find($id);
    }

    /** @return array{0: string, 1: array<string, string>} مفتاحُ التقرير ومرشّحاتُه */
    public static function ask(SavedView $v): array
    {
        parse_str((string) $v->query, $q);
        $q = array_filter($q, 'is_string');
        $key = $q['report'] ?? '';
        unset($q['report']);

        return [$key, $q];
    }

    /** @return list<array<string, mixed>> محفوظاتُه بمواعيدها. و`open` = يفتحه اليوم، وإلا فلا يُذكر أيُّ تقريرٍ هو ولا اسمُه */
    public static function mine(User $u): array
    {
        $rows = self::rows($u);
        $plans = ! SchemaCache::hasTable('report_schedules') ? collect() : ReportSchedule::query()->whereIn('saved_view_id', $rows->pluck('id'))->with(['people' => fn ($q) => $q->orderBy('created_at')->orderBy('id'), 'people.user:id,name'])->get()->keyBy('saved_view_id');

        return $rows->map(function (SavedView $v) use ($u, $plans) {
            [$d, $f, $q] = self::read($u, $v);
            $s = $plans[$v->id] ?? null;

            return ['id' => (string) $v->id, 'name' => $f === null ? self::unnamed($v) : (string) $v->name, 'open' => $f !== null, 'report' => $f === null ? null : $d?->key, 'title' => $f === null ? null : $d?->title, 'about' => $f?->words(),
                'params' => $f?->link() ?? [], 'url' => $f === null ? null : $d?->url($f->link(), false), 'fixed' => ($q['period'] ?? '') === 'custom',
                'schedule' => $s === null ? null : ['id' => (string) $s->id, 'active' => $s->active, 'frequency' => $s->frequency, 'day' => $s->day, 'hour' => $s->hour, 'words' => Recurrence::words($s), 'status' => $s->last_status,
                    'next' => $s->active ? Recurrence::next($s, now()->toImmutable())->format('Y-m-d H:i') : null,
                    'people' => $s->people->map(fn (ReportScheduleUser $p) => ['id' => (string) $p->user_id, 'name' => (string) ($p->user->name ?? '—'), 'last' => $p->last_status])->all()]];
        })->values()->all();
    }

    /** اسمُه إن كان يفتحه اليوم: الاسمُ المقترحُ هو «التقرير، الشركة»، فلا يبقى بعد سحبهما */
    public static function called(User $u, SavedView $v): string
    {
        return self::read($u, $v)[1] === null ? self::unnamed($v) : "«{$v->name}»";
    }

    public static function unnamed(SavedView $v): string
    {
        return 'تقريرٌ محفوظ في ' . $v->created_at?->format('Y-m-d');
    }

    /** ما يصله من غيره @return list<array{id: string, name: string, from: string, words: string}> */
    public static function received(User $u): array
    {
        if (! SchemaCache::hasTable('report_schedule_people')) return [];
        $out = [];
        foreach (ReportScheduleUser::query()->where('user_id', $u->id)->whereHas('schedule', fn ($q) => $q->where('active', true)->where('owner_id', '!=', $u->id))
            ->with(['schedule.report', 'schedule.owner:id,name'])->orderBy('created_at')->orderBy('id')->get() as $p) {
            /** @var ReportScheduleUser $p */
            $s = $p->schedule;
            if ($s?->report === null || self::read($u, $s->report)[1] === null) continue;
            $out[] = ['id' => (string) $p->id, 'name' => (string) $s->report->name, 'words' => Recurrence::words($s), 'from' => (string) ($s->owner->name ?? '—')];
        }

        return $out;
    }

    /** سؤالُ المحفوظ كما يفتح لهذا القارئ. بلا مرشّحاتٍ = لا يفتح @return array{0: ?ReportDefinition, 1: ?ReportFilters, 2: array<string, string>} */
    private static function read(User $u, SavedView $v): array
    {
        [$key, $q] = self::ask($v);
        [$d, $of] = [ReportCatalogue::definition($key), ReportCatalogue::readable($u)[$key] ?? null];

        return [$d, $d === null || $of === null ? null : ReportFilters::of($u, $d, $q, companies: $of), $q];
    }

    /**
     * من يفتح هذا التقريرَ لهذه الشركة اليوم — وحدَهم يُعرضون ويُقبلون.
     *
     * @return array<string, string>
     */
    public static function eligible(ReportDefinition $d, string $company): array
    {
        $out = [];
        foreach (User::with(['role', 'memberships'])->orderBy('name')->orderBy('id')->get() as $x) {
            /** @var User $x */
            if (! $x->isActive() || ($d->area === 'sales' ? MirrorScope::denied($x) : MirrorScope::deniedArea((string) $d->area, $x)) !== null) continue;
            if (($d->cash && ! Books::seesCash($x)) || ($d->names && ! MirrorScope::seesCustomers($x))) continue;
            if (($ids = hub_company_ids($x)) === null || in_array($company, $ids, true)) $out[(string) $x->id] = (string) $x->name;
        }

        return $out;
    }

    /** @param array{frequency: string, day?: int|string|null, hour: int|string, people: list<string>} $d */
    public static function schedule(User $u, SavedView $v, array $d): ReportSchedule
    {
        [$key, $q] = self::ask($v);
        $def = ReportCatalogue::find($u, $key);
        $f = $def === null ? null : ReportFilters::of($u, $def, $q);
        abort_if($def === null || $f === null, 404);
        $bad = fn (string $k, string $why) => throw ValidationException::withMessages([$k => $why]);
        if (($q['period'] ?? '') === 'custom') $bad('frequency', 'فترتُه بتاريخين ثابتين فيصل الرقمُ نفسُه كلَّ مرّة. احفظه بفترةٍ نسبيّةٍ كالشهر الماضي');
        $people = array_values(array_unique($d['people']));
        if ($people === [] || array_diff($people, array_map('strval', array_keys(self::eligible($def, $f->company)))) !== []) $bad('people', 'اختر من يفتح هذا التقريرَ اليوم');
        $day = $d['frequency'] === Recurrence::DAILY ? null : (int) ($d['day'] ?? 0);
        if ($day !== null && ($day < 1 || $day > ($d['frequency'] === Recurrence::WEEKLY ? 7 : Recurrence::LAST_SAFE_DAY))) $bad('day', 'اختر اليوم');

        return DB::transaction(function () use ($u, $v, $d, $people, $day) {
            $s = ReportSchedule::query()->where('saved_view_id', $v->id)->lockForUpdate()->first() ?? new ReportSchedule(['saved_view_id' => $v->id, 'owner_id' => $u->id]);
            $s->fill(['frequency' => $d['frequency'], 'day' => $day, 'hour' => (int) $d['hour'], 'active' => true, 'since' => now(), 'failures' => 0, 'last_status' => null])->save();
            ReportScheduleUser::query()->where('schedule_id', $s->id)->whereNotIn('user_id', $people)->delete();
            foreach ($people as $id) ReportScheduleUser::updateOrCreate(['schedule_id' => $s->id, 'user_id' => $id], ['last_status' => null]);
            self::log(self::AUDIT_ON, $v, ['when' => Recurrence::words($s), 'people' => count($people)]);

            return $s;
        });
    }

    public static function stop(SavedView $v): void
    {
        // مشروطٌ لا «اقرأ ثم اكتب»: نقرتان أو نقرةٌ والمُرسِلُ يعمل قيدٌ واحد
        if (ReportSchedule::query()->where('saved_view_id', $v->id)->where('active', true)->update(['active' => false]) === 1) self::log(self::AUDIT_OFF, $v);
    }

    /** يُحذف مع موعده، والموعدُ القائمُ يُسجَّل إيقافُه */
    public static function remove(SavedView $v): void
    {
        DB::transaction(function () use ($v) {
            self::stop($v);
            $v->delete();
        });
    }

    /** القيدُ بوحدة التقرير وشركته: من لا يقرؤهما في السجلّ لا يقرأ اسمَه فيه @param array<string, mixed> $after */
    private static function log(string $action, SavedView $v, array $after = []): void
    {
        [$key, $q] = self::ask($v);
        hub_audit($action, ReportCatalogue::definition($key)?->module, null, (string) $v->name, ['company_id' => $q['company'] ?? null, 'after' => ['saved' => (string) $v->id] + $after]);
    }

    /** مستلمٌ يُخرج نفسَه @return bool false = ليس مستلماً */
    public static function leave(User $u, string $id): bool
    {
        return ReportScheduleUser::query()->whereKey($id)->where('user_id', $u->id)->delete() > 0;
    }

    /** @return Collection<int, SavedView> */
    private static function rows(User $u): Collection
    {
        /** @var Collection<int, SavedView> $rows */
        $rows = SavedView::query()->where('user_id', $u->id)->where('module', SavedView::REPORT)->orderBy('name')->orderBy('id')->get();

        return $rows;
    }
}
