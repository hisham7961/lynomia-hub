<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiKnowledge;
use App\Models\AiOffice;
use App\Models\KbArticle;
use App\Models\RecordVersion;
use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **معرفةُ المكتب (E-010):** مقالٌ منشورٌ في قاعدة المعرفة اعتمده إنسانٌ غيرُ كاتبه ليقرأه الموظفون الرقميون في شركته، أو في مكتبٍ منها، إلى تاريخ.
 * النصُّ وفهرسُه حيث هما (`kb_articles` ودماغُ Hub)، وهنا الاعتمادُ وحدَه. وما انتهى أو سُحب أو تغيّر نصُّه بعد اعتماده لا يُقرأ.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Knowledge/{KnowledgeDesk,Sight,WhatItRestsOn}.php (أُعيدت كتابتُه)
 */
final class OfficeKnowledge
{
    /** المهارةُ التي يقرأ بها */
    public const SKILL = 'hub_office_knowledge';

    public const AUDIT_APPROVE = 'اعتماد معرفة للموظفين الرقميين';

    public const AUDIT_WITHDRAW = 'سحب معرفة من الموظفين الرقميين';

    private const PUBLISHED = 'منشور';

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_knowledge') && Offices::ready();
    }

    public static function digest(KbArticle $a): string
    {
        return hash('sha256', (string) json_encode([(string) $a->title, (string) $a->body], JSON_UNESCAPED_UNICODE));
    }

    /**
     * السارُّ الآن في شركةٍ، وما يخصّ مكتباً منها لمن فيه وحدَه. الأحدثُ اعتماداً أوّلاً.
     *
     * @return Collection<int, AiKnowledge>
     */
    public static function inForce(string $companyId, ?string $officeId): Collection
    {
        if (! self::ready()) return collect();

        return AiKnowledge::query()->with('article')->where('company_id', $companyId)->tap(fn ($q) => $q->whereNull('withdrawn_at')->where(fn ($w) => filled($officeId) ? $w->whereNull('office_id')->orWhere('office_id', $officeId) : $w->whereNull('office_id')))
            ->where('expires_on', '>=', BusinessDate::today())->latest('approved_at')->latest('id')->get()
            ->filter(fn (AiKnowledge $k) => self::broken($k) === null)->unique('article_id')->values()->toBase();
    }

    /** لماذا لا يُقرأ وإن لم يُسحب ولم ينتهِ؟ null = يُقرأ */
    private static function broken(AiKnowledge $k): ?string
    {
        $a = $k->article;

        return match (true) {
            $a === null => 'حُذف المقال',
            (string) $a->company_id !== $k->company_id => 'نُقل المقال إلى شركة أخرى',
            $a->status !== self::PUBLISHED || $a->archived => 'لم يعد المقال منشوراً',
            self::isEnded($a) => 'فات آخر يوم للعمل بالمقال',
            ! hash_equals($k->digest, self::digest($a)) => 'تغيّر نص المقال بعد اعتماده',
            default => null,
        };
    }

    private static function isEnded(KbArticle $a): bool
    {
        return $a->ends_on !== null && $a->ends_on->toDateString() < BusinessDate::today();
    }

    /**
     * أيرى المقالَ وعنوانَه ونصَّه؟
     *
     * @return \Illuminate\Database\Eloquent\Builder<KbArticle>|null
     */
    private static function visible(User $u): ?\Illuminate\Database\Eloquent\Builder
    {
        if (! hub_can($u, 'kb', 'v')) return null;
        foreach (['title', 'body'] as $f) if (hub_field_mode($u, 'kb', $f) === 'hide') return null;

        return hub_scope(KbArticle::query(), 'kb', $u);
    }

    /** ما يراه من هذه المقالات بنصّها @param iterable<string> $ids @return array<string, true> */
    public static function readable(User $u, iterable $ids): array
    {
        $ids = collect($ids)->unique()->values();
        $q = $ids->isEmpty() ? null : self::visible($u);

        return $q === null ? [] : $q->tap(fn ($w) => $w->whereIn('id', $ids))->pluck('id')->mapWithKeys(fn ($id) => [(string) $id => true])->all();
    }

    // ── من يعتمد ──

    /** أله أن يعتمد معرفةً لهذه الشركة، أو لهذا المكتب؟ null = له */
    public static function mayNotDecide(User $u, string $companyId, ?AiOffice $o): ?string
    {
        if (self::ready() && TwoPeople::isPerson($u) && ! hub_is_client($u) && (Door::manages($u, $companyId) || Offices::answers($u, $o))) return null;

        return 'يعتمد المعرفة مسؤول المكتب أو من يدير مركز الذكاء في هذه الشركة';
    }

    /**
     * من كتب كلَّ مقالٍ أو عدّله يوماً، من نسخ السجلّ: لا عمودَ في المقال يقول من عدّله آخراً.
     *
     * @param  iterable<KbArticle>  $articles
     * @return array<string, list<string>> بمعرّف المقال
     */
    private static function hands(iterable $articles): array
    {
        $all = collect($articles);
        $by = $was = [];
        // نشرُه أو أرشفتُه ليس كتابةً فيه: يُعدّ من غيّر العنوانَ أو النص
        foreach ($all->isEmpty() || ! SchemaCache::hasTable('record_versions') ? [] : RecordVersion::query()->where('module', 'kb')->tap(fn ($q) => $q->whereIn('record_id', $all->pluck('id')->all())->select(['record_id', 'version', 'changed_by', 'snapshot']))
            ->orderBy('record_id')->orderBy('version')->cursor() as $v) {
            [$title, $body] = [$v->snapshot['title'] ?? null, (string) ($v->snapshot['body'] ?? '')];
            // لقطةٌ قديمةٌ قُصّ نصُّها لا تقول إنه لم يتغيّر
            $now = mb_strlen($body) === 301 && str_ends_with($body, '…') ? null : md5((string) json_encode([$title, $body]));
            if ($v->changed_by !== null && ($now === null || ($was[$v->record_id] ?? null) !== $now)) $by[(string) $v->record_id][] = (string) $v->changed_by;
            $was[$v->record_id] = $now;
        }

        return $all->mapWithKeys(fn (KbArticle $a) => [(string) $a->id => array_values(array_unique(array_filter(array_map(strval(...), [$a->created_by, $a->updated_by, $a->owner_id, ...$by[(string) $a->id] ?? []]))))])->all();
    }

    /** المقالُ لا يعتمده من كتبه: المالكُ وحدَه يفعل، ويُسجَّل @param list<string> $by @param array<string, User>|null $people */
    private static function wrote(User $u, array $by, ?array $people = null): ?string
    {
        if (hub_is_owner($u)) return null;
        if (in_array((string) $u->id, $by, true)) return 'كتبته أنت أو عدّلته، فيعتمده غيرك';

        return ($one = TwoPeople::oneOf($u, $by, $people)) === null ? null : ApprovalWords::of($one);
    }

    /** لماذا لا يُعتمد هذا المقالُ لهذه الشركة؟ null = يُعتمد @param list<string>|null $by @param array<string, User>|null $people */
    private static function cannotApprove(User $u, KbArticle $a, string $companyId, ?array $by = null, ?array $people = null): ?string
    {
        return match (true) {
            (string) $a->company_id !== $companyId => 'المقال ليس لهذه الشركة',
            $a->status !== self::PUBLISHED || $a->archived => 'انشر المقال أولاً',
            self::isEnded($a) => 'فات آخر يوم للعمل بالمقال',
            blank($a->body) => 'المقال بلا نص',
            default => self::wrote($u, $by ?? self::hands([$a])[(string) $a->id], $people),
        };
    }

    /** ما له أن يعتمده من هذه @param \Illuminate\Support\Collection<int, KbArticle> $all @return \Illuminate\Support\Collection<int, KbArticle> */
    private static function approvable(User $u, Collection $all, string $companyId): Collection
    {
        $by = self::hands($all);
        $people = $all->isEmpty() || hub_is_owner($u) ? null : AccountHands::people(array_values(array_unique([(string) $u->id, ...array_merge(...array_values($by))])));

        return $all->filter(fn (KbArticle $a) => self::cannotApprove($u, $a, $companyId, $by[(string) $a->id], $people) === null);
    }

    /** ما يستطيع أن يعتمده الآن، بنصّه: لا يعتمد ما لم يقرأ @return array{id:string, title:string, text:string, seal:string}|null */
    public static function preview(User $u, string $companyId, string $articleId): ?array
    {
        $a = self::visible($u)?->where('id', $articleId)->first();
        if ($a === null || self::cannotApprove($u, $a, $companyId) !== null) return null;

        return ['id' => (string) $a->id, 'title' => (string) $a->title, 'text' => (string) $a->body, 'seal' => self::digest($a)];
    }

    /** ما يُختار منه في هذه الشركة @return array<string, string> */
    public static function choices(User $u, string $companyId): array
    {
        $q = self::visible($u);
        if ($q === null) return [];

        // النصُّ لا يُحمَّل هنا: يكفي أنه ليس فارغاً
        $all = $q->where('company_id', $companyId)->where('status', self::PUBLISHED)->where('archived', false)->tap(fn ($w) => $w->whereNotNull('body')->where('body', '!=', ''))->oldest('title')->oldest('id')
            ->selectRaw("id, title, company_id, status, archived, created_by, updated_by, owner_id, '-' AS body")->get();

        return self::approvable($u, $all, $companyId)->mapWithKeys(fn (KbArticle $a) => [(string) $a->id => (string) $a->title])->all();
    }

    /**
     * @param  string  $seal  بصمةُ النصِّ الذي قرأه: ما تغيّر بعده لا يُعتمد
     * @return array{ok:bool, why?:string}
     */
    public static function approve(User $u, string $companyId, ?AiOffice $o, string $articleId, string $seal, string $until): array
    {
        if (($no = self::mayNotDecide($u, $companyId, $o)) !== null) return ['ok' => false, 'why' => $no];
        if ($o !== null && ((string) $o->company_id !== $companyId || $o->state !== 'open')) return ['ok' => false, 'why' => 'هذا المكتب مغلق أو ليس لهذه الشركة'];
        $day = BusinessDate::at($until, '00:00');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) !== 1 || $day === null || $day->toDateString() !== $until) return ['ok' => false, 'why' => 'اكتب إلى متى تصلح هذه المعرفة'];
        if ($until <= BusinessDate::today() || $until > BusinessDate::now()->addYear()->toDateString()) return ['ok' => false, 'why' => 'تصلح المعرفة من غد إلى سنة على الأكثر، ثم تُراجع'];

        return DB::transaction(function () use ($u, $companyId, $o, $articleId, $seal, $until) {
            $a = self::visible($u)?->where('id', $articleId)->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($a === null) return ['ok' => false, 'why' => 'هذا المقال خارج ما تراه'];
            if (($no = self::cannotApprove($u, $a, $companyId)) !== null) return ['ok' => false, 'why' => $no];
            if (! hash_equals(self::digest($a), $seal)) return ['ok' => false, 'why' => 'تغيّر نص المقال بعد أن قرأته. اقرأه ثم اعتمده'];
            foreach (AiKnowledge::query()->where('article_id', $a->id)->where('company_id', $companyId)->where('office_id', $o?->id)->where('withdrawn_at', null)->oldest('id')->get() as $old) {
                $old->forceFill(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdrawn_why' => 'اعتُمد من جديد'])->save();
            }
            $k = AiKnowledge::create(['company_id' => $companyId, 'office_id' => $o?->id, 'article_id' => $a->id, 'digest' => $seal, 'approved_by' => $u->id, 'approved_at' => now(), 'expires_on' => $until]);
            // بلا عنوان المقال: سجلُّ التدقيق قد يقرؤه من لا يراه
            hub_audit(self::AUDIT_APPROVE, Staff::MODULE, $k->id, null, ['after' => ['article' => (string) $a->id, 'company_id' => $companyId, 'office_id' => $o?->id, 'until' => $until]]);
            if (in_array((string) $u->id, self::hands([$a])[(string) $a->id], true)) {
                hub_audit(TwoPeople::AUDIT_OWNER_SELF, Staff::MODULE, $k->id, null, ['reason' => 'كاتبُ المقال هو من اعتمده — مسموحٌ للمالك وحدَه']);
            }

            return ['ok' => true];
        });
    }

    /** @return array{ok:bool, why?:string} */
    public static function withdraw(User $u, AiKnowledge $k, string $why): array
    {
        if (($no = self::mayNotDecide($u, $k->company_id, $k->office)) !== null) return ['ok' => false, 'why' => $no];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب السحب'];

        return DB::transaction(function () use ($u, $k, $why) {
            $k = AiKnowledge::query()->whereKey($k->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($k->withdrawn_at !== null) return ['ok' => false, 'why' => 'سُحبت من قبل'];
            $k->forceFill(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdrawn_why' => $why])->save();
            // السببُ في الصفّ: سجلُّ التدقيق قد يقرؤه من لا يرى المقال
            hub_audit(self::AUDIT_WITHDRAW, Staff::MODULE, $k->id, null, ['after' => ['article' => $k->article_id, 'company_id' => $k->company_id]]);

            return ['ok' => true];
        });
    }

    public static function find(User $u, string $id): ?AiKnowledge
    {
        $k = self::ready() ? AiKnowledge::query()->with(['article', 'office'])->find($id) : null;

        return $k !== null && Acting::inCompany($u, $k->company_id) && isset(self::readable($u, [$k->article_id])[$k->article_id]) ? $k : null;
    }

    /**
     * ما لم يُسحب في شركة، بعين القارئ. وما لا يراه لا يُعرض ولا يُعدّ.
     *
     * @return list<array{id:string, article_id:string, title:string, office:?string, until:string, by:?string, state:string, why:?string, can:bool, renew:bool}>
     */
    public static function of(User $u, string $companyId): array
    {
        if (! self::ready() || ! Acting::inCompany($u, $companyId)) return [];
        $all = AiKnowledge::query()->with(['article', 'office'])->where('company_id', $companyId)->where('withdrawn_at', null)->latest('approved_at')->latest('id')->get();
        $seen = self::readable($u, $all->pluck('article_id'));
        // ومكتبٌ لا يراه لا يُعرف منه أنه موجود
        $desks = Offices::visible($u)->pluck('id')->flip();
        $all = $all->filter(fn (AiKnowledge $k) => isset($seen[$k->article_id]) && ($k->office_id === null || $desks->has($k->office_id)));
        $again = self::approvable($u, $all->pluck('article')->filter()->unique('id')->values()->toBase(), $companyId)->pluck('id')->flip();
        $by = $all->isEmpty() ? collect() : User::withTrashed()->tap(fn ($q) => $q->whereIn('id', $all->pluck('approved_by')->filter()->unique()->values()))->pluck('name', 'id');
        $today = BusinessDate::today();

        return array_values($all->map(function (AiKnowledge $k) use ($u, $by, $today, $again): array {
            $until = $k->expires_on->toDateString();
            $why = $until < $today ? 'انتهت مدتها' : self::broken($k);

            return ['id' => $k->id, 'article_id' => $k->article_id, 'title' => (string) $k->article?->title, 'office' => $k->office?->name, 'until' => $until, 'by' => $by[(string) $k->approved_by] ?? null,
                'state' => $why === null ? 'on' : 'off', 'why' => $why, 'can' => ($can = self::mayNotDecide($u, $k->company_id, $k->office) === null), 'renew' => $can && $why !== null && $again->has($k->article_id)];
        })->all());
    }
}
