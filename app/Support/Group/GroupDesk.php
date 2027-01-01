<?php

namespace App\Support\Group;

use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\User;
use App\Support\Metrics\Books\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/GroupDesk.php
 *
 * إنشاءُ المجموعة وضمُّ الشركات وإنهاءُ عضويّتها. العضوُ شركةٌ تسيطر عليها المجموعة، ويُكتب كيف؛ والسيطرةُ حكمُ إنسان لا نسبة.
 */
final class GroupDesk
{
    /** فعلُ التدقيق. لا اسمَ فيه للمجموعة ولا لشركة: سطرُه لا شركةَ له فلا يقرؤه إلا كاتبُه والمالك */
    public const AUDIT = 'مجموعة شركات';

    public const DOES = ['add', 'end', 'withdraw', 'rename', 'archive', 'reopen'];

    /** @param array{name?: ?string, head?: ?string, members?: list<string>, from?: ?string, basis?: ?string} $in */
    public static function start(User $u, array $in): CompanyGroup
    {
        $head = (string) ($in['head'] ?? '');
        $others = array_values(array_unique(array_filter(array_map('strval', (array) ($in['members'] ?? [])), fn (string $c) => $c !== $head && $c !== '')));
        self::must($head !== '', 'head', 'اختر الشركةَ الأمّ.');
        self::must($others !== [], 'members', 'اختر شركةً واحدةً على الأقلِّ مع الأمّ.');
        abort_unless(Groups::mayWrite($u), 403, 'المجموعةُ لمن يحرّر القيود');
        self::must(Groups::mayWrite($u, [$head, ...$others]), 'members', 'اختر من الشركات المعروضة.');
        $name = self::name($in['name'] ?? null);
        $from = self::day($in['from'] ?? null, 'from', 'اكتب أوّلَ يومٍ للمجموعة.');
        $basis = self::text($in['basis'] ?? null, 'basis', 'اكتب كيف تسيطر الأمُّ على هذه الشركات.');

        return DB::transaction(function () use ($u, $name, $head, $others, $from, $basis) {
            // نقرتان لا تُنشئان مجموعتين
            Company::query()->whereKey($head)->lockForUpdate()->value('id');
            self::must(! CompanyGroup::query()->where('name', $name)->whereNull('archived_at')->whereHas('members', fn ($m) => $m->where('is_head', true)->where('company_id', $head)->whereDate('from_day', $from))->exists(), 'name', 'هذه المجموعةُ مكتوبةٌ من قبل.');
            $g = CompanyGroup::query()->create(['name' => $name, 'created_by' => $u->id]);
            foreach ([$head, ...$others] as $c) CompanyGroupMember::query()->create(['group_id' => $g->id, 'company_id' => $c, 'is_head' => $c === $head, 'from_day' => $from, 'basis' => $c === $head ? null : $basis, 'added_by' => $u->id]);
            self::log($g, 'أُنشئت', ['from' => $from]);

            return $g;
        });
    }

    /** @param array<string, mixed> $in */
    public static function act(User $u, string $id, string $do, array $in): string
    {
        abort_unless(in_array($do, self::DOES, true), 404);

        return DB::transaction(function () use ($u, $id, $do, $in) {
            // القفلُ قبل القراءة: طلبان معاً لا يضمّان الشركةَ مرّتين
            CompanyGroup::query()->whereKey($id)->lockForUpdate()->value('id');
            $g = CompanyGroup::query()->findOr($id, fn () => abort(404, Groups::GONE));
            abort_unless(Groups::reachesAll($u, $g), 404, Groups::GONE);
            abort_unless(Groups::mayWrite($u), 403, 'المجموعةُ لمن يحرّر القيود');
            self::must($g->archived_at === null || $do === 'reopen', 'do', 'المجموعةُ مؤرشفة. أعد فتحَها أوّلاً.');

            return match ($do) {
                'add' => self::add($u, $g, $in),
                'end' => self::end($u, $g, $in),
                'withdraw' => self::withdraw($u, $g, $in),
                'rename' => self::rename($g, $in),
                'archive' => self::archive($u, $g, $in),
                default => self::reopen($g),
            };
        }, 3);
    }

    /** @param array<string, mixed> $in */
    private static function add(User $u, CompanyGroup $g, array $in): string
    {
        $c = (string) ($in['company'] ?? '');
        self::must($c !== '' && Groups::mayWrite($u, [$c]), 'company', 'اختر من الشركات المعروضة.');
        $from = self::day($in['from'] ?? null, 'from', 'اكتب أوّلَ يومٍ لها في المجموعة.');
        $basis = self::text($in['basis'] ?? null, 'basis', 'اكتب كيف تسيطر المجموعةُ عليها.');
        $began = $g->began();
        self::must($from >= $began, 'from', "المجموعةُ بدأت في {$began}. اكتب ذلك اليومَ أو بعده.");
        $was = $g->members()->where('company_id', $c)->where(fn ($q) => $q->whereNull('to_day')->orWhereDate('to_day', '>=', $from))->orderBy('from_day')->orderBy('id')->first();
        self::must($was === null, 'company', 'هذه الشركةُ عضوٌ في المجموعة في ذلك اليوم أو بعده.');
        CompanyGroupMember::query()->create(['group_id' => $g->id, 'company_id' => $c, 'from_day' => $from, 'basis' => $basis, 'added_by' => $u->id]);
        self::log($g, 'ضُمّت شركة', ['company' => $c, 'from' => $from]);

        return 'ضُمّت الشركة إلى المجموعة';
    }

    /** @param array<string, mixed> $in */
    private static function end(User $u, CompanyGroup $g, array $in): string
    {
        $m = self::member($g, $in);
        self::must($m->to_day === null, 'member', 'انتهت عضويّتُها من قبل.');
        self::must(! $m->is_head, 'member', 'الأمُّ لا تخرج من مجموعتها. أرشف المجموعةَ وابدأ غيرَها.');
        $to = self::day($in['to'] ?? null, 'to', 'اكتب آخرَ يومٍ لها في المجموعة.');
        self::must($to >= $m->from(), 'to', 'دخلت في ' . $m->from() . '. اكتب ذلك اليومَ أو بعده.');
        $m->update(['to_day' => $to, 'ended_by' => $u->id, 'ended_at' => now(), 'end_reason' => self::text($in['reason'] ?? null, 'reason', 'اكتب لماذا خرجت.')]);
        self::log($g, 'خرجت شركة', ['company' => $m->company_id, 'to' => $to]);

        return 'انتهت عضويّتُها، وتبقى في قوائم ما قبلَ خروجها' . (CarbonImmutable::parse($to, 'UTC')->endOfMonth()->toDateString() === $to ? '' : '. وقوائمُ شهر خروجها لا تُعدّ: لا يُفصل بعضُه عن بعض');
    }

    /** @param array<string, mixed> $in */
    private static function withdraw(User $u, CompanyGroup $g, array $in): string
    {
        $m = self::member($g, $in);
        self::must(! $m->is_head, 'member', 'الأمُّ لا تُسحب. أرشف المجموعةَ وابدأ غيرَها.');
        self::must($g->members()->count() > 2, 'member', 'لا مجموعةَ بشركةٍ واحدة. أرشف المجموعة.');
        $m->update(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdraw_reason' => self::text($in['reason'] ?? null, 'reason', 'اكتب ما الخطأ.')]);
        self::log($g, 'سُحبت عضويةٌ كُتبت خطأً', ['company' => $m->company_id]);

        return 'سُحبت العضوية';
    }

    /** @param array<string, mixed> $in */
    private static function rename(CompanyGroup $g, array $in): string
    {
        $g->update(['name' => self::name($in['name'] ?? null)]);
        self::log($g, 'تغيّر اسمُها', []);

        return 'حُفظ الاسم';
    }

    /** @param array<string, mixed> $in */
    private static function archive(User $u, CompanyGroup $g, array $in): string
    {
        $g->update(['archived_by' => $u->id, 'archived_at' => now(), 'archive_reason' => self::text($in['reason'] ?? null, 'reason', 'اكتب لماذا تُؤرشف.')]);
        self::log($g, 'أُرشفت', []);

        return 'أُرشفت المجموعة، وتبقى قوائمُها المعتمدة';
    }

    private static function reopen(CompanyGroup $g): string
    {
        $g->update(['archived_by' => null, 'archived_at' => null, 'archive_reason' => null]);
        self::log($g, 'أُعيد فتحُها', []);

        return 'أُعيد فتحُ المجموعة';
    }

    /** @param array<string, mixed> $in */
    private static function member(CompanyGroup $g, array $in): CompanyGroupMember
    {
        $gone = 'لم تعد هذه الشركةُ في المجموعة.';
        $m = CompanyGroupMember::query()->findOr((string) ($in['member'] ?? ''), fn () => throw ValidationException::withMessages(['member' => $gone]));
        self::must((string) $m->group_id === (string) $g->id && $m->withdrawn_at === null, 'member', $gone);

        return $m;
    }

    private static function name(mixed $v): string
    {
        return self::text($v, 'name', 'اكتب اسمَ المجموعة.', 120);
    }

    public static function text(mixed $v, string $field, string $why, int $max = 300): string
    {
        $v = trim(is_string($v) ? $v : '');
        self::must($v !== '', $field, $why);
        self::must(mb_strlen($v) <= $max, $field, "النصُّ أطولُ من {$max} حرف.");

        return $v;
    }

    public static function day(mixed $v, string $field, string $why): string
    {
        self::must(is_string($v) && Ledger::isDay($v), $field, $why);

        return (string) $v;
    }

    /** @phpstan-assert true $ok */
    public static function must(bool $ok, string $field, string $why): void
    {
        if (! $ok) throw ValidationException::withMessages([$field => $why]);
    }

    /** @param array<string, ?string> $what */
    private static function log(CompanyGroup $g, string $did, array $what): void
    {
        hub_audit(self::AUDIT, 'companies', null, $did, ['reason' => null, 'after' => ['group' => (string) $g->id] + $what]);
    }
}
