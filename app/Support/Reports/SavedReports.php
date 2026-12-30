<?php

namespace App\Support\Reports;

use App\Models\ReportDelivery;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleUser;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Metrics\Books\Books;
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

    /** @return list<array<string, mixed>> محفوظاتُه بمواعيدها. و`open` = يفتحه اليوم، وإلا فلا يُذكر أيُّ تقريرٍ هو */
    public static function mine(User $u): array
    {
        $rows = self::rows($u);
        $plans = ReportSchedule::query()->whereIn('saved_view_id', $rows->pluck('id'))->with(['people' => fn ($q) => $q->orderBy('created_at')->orderBy('id'), 'people.user:id,name'])->get()->keyBy('saved_view_id');
        $missed = self::lastStatus($plans);

        return $rows->map(function (SavedView $v) use ($u, $plans, $missed) {
            [$key, $q] = self::ask($v);
            $d = ReportCatalogue::find($u, $key);
            $f = $d === null ? null : ReportFilters::of($u, $d, $q);
            $s = $plans[$v->id] ?? null;

            return ['id' => (string) $v->id, 'name' => (string) $v->name, 'open' => $f !== null, 'report' => $f === null ? null : $d->key, 'title' => $f === null ? null : $d->title, 'about' => $f?->words(),
                'params' => $f?->link() ?? [], 'url' => $f === null ? null : $d->url($f->link(), false), 'fixed' => ($q['period'] ?? '') === 'custom',
                'schedule' => $s === null ? null : ['id' => (string) $s->id, 'active' => $s->active, 'frequency' => $s->frequency, 'day' => $s->day, 'hour' => $s->hour, 'words' => Recurrence::words($s), 'status' => $s->last_status,
                    'next' => $s->active ? Recurrence::next($s, now()->toImmutable())->format('Y-m-d H:i') : null,
                    'people' => $s->people->map(fn (ReportScheduleUser $p) => ['id' => (string) $p->user_id, 'name' => (string) ($p->user->name ?? '—'), 'last' => $missed["{$s->id}:{$p->user_id}"] ?? null])->all()]];
        })->values()->all();
    }

    /** ما يصله من غيره @return list<array{id: string, name: string, from: string, words: string}> */
    public static function received(User $u): array
    {
        $out = [];
        foreach (ReportScheduleUser::query()->where('user_id', $u->id)->whereHas('schedule', fn ($q) => $q->where('active', true)->where('owner_id', '!=', $u->id))
            ->with(['schedule.report', 'schedule.owner:id,name'])->orderBy('created_at')->orderBy('id')->get() as $p) {
            /** @var ReportScheduleUser $p */
            $s = $p->schedule;
            if ($s?->report === null || ! self::readable($u, $s->report)) continue;
            $out[] = ['id' => (string) $p->id, 'name' => (string) $s->report->name, 'words' => Recurrence::words($s), 'from' => (string) ($s->owner->name ?? '—')];
        }

        return $out;
    }

    private static function readable(User $u, SavedView $v): bool
    {
        [$key, $q] = self::ask($v);
        $d = ReportCatalogue::find($u, $key);

        return $d !== null && ReportFilters::of($u, $d, $q) !== null;
    }

    /**
     * من يفتح هذا التقريرَ لهذه الشركة اليوم — وحدَهم يُعرضون ويُقبلون.
     *
     * @return array<string, string>
     */
    public static function eligible(ReportDefinition $d, string $company): array
    {
        $out = [];
        foreach (User::with('role')->orderBy('name')->orderBy('id')->get() as $x) {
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
            foreach ($people as $id) ReportScheduleUser::firstOrCreate(['schedule_id' => $s->id, 'user_id' => $id]);
            hub_audit(self::AUDIT_ON, null, (string) $v->id, (string) $v->name, ['after' => ['when' => Recurrence::words($s), 'people' => count($people)]]);

            return $s;
        });
    }

    public static function stop(SavedView $v): void
    {
        $s = ReportSchedule::query()->where('saved_view_id', $v->id)->first();
        if ($s === null || ! $s->active) return;
        $s->update(['active' => false]);
        hub_audit(self::AUDIT_OFF, null, (string) $v->id, (string) $v->name);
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

    /** آخرُ ما جرى لكلِّ مستلم @param Collection<array-key, ReportSchedule> $plans @return array<string, string> «الجدولة:المستلم» ⇒ الحال */
    private static function lastStatus(Collection $plans): array
    {
        $out = [];
        foreach (ReportDelivery::query()->whereIn('schedule_id', $plans->pluck('id'))->orderBy('created_at')->orderBy('slot')->orderBy('id')->get(['schedule_id', 'user_id', 'status']) as $r) $out["{$r->schedule_id}:{$r->user_id}"] = (string) $r->status;

        return $out;
    }
}
