<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageAddress;
use App\Support\Law\Countries;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/LegalRuleRegistry.php
 *
 * كيف تصير الجملةُ قاعدةً يُحكم بها: تُكتب مسودةً بمصدرها وأمثلتها، ويوقّعها مؤهَّلٌ مسجَّلٌ لدولتها، ثم يعتمدها شخصٌ ثانٍ. وكلٌّ
 * منهما يوقّع ما عُرض عليه بعينه (`seen`). ولا يُستثنى المالكُ من «شخصين»: القاعدةُ يُبنى عليها ما يخصّ الشركاتِ كلَّها.
 *
 * والقفلُ واحد: صفُّ الدولة، قبل أيِّ قراءة. فلا توقيعَ على مصدرٍ يتغيّر، ولا نسختين تُعتمدان معاً.
 */
final class RuleDesk
{
    public const AUDIT = 'قاعدة قانونية';

    // ── ما تُكتب به ──

    public static function pack(User $by, string $country): LawPack
    {
        self::mustWrite($by);
        self::refuse(! isset(Countries::NAMES[$country]), 'country', 'اختر الدولة.');

        return DB::transaction(function () use ($by, $country) {
            $had = LawPack::where('country', $country)->orderBy('id')->lockForUpdate()->get()->get(0);
            if ($had !== null) return $had;
            $p = LawPack::create(['country' => $country, 'created_by' => $by->id]);
            // أوّلُ ما يُكتب بيانُ ما تغطّيه: بلا اعتماده لا يُقرأ من قواعدها حكم
            self::open($by, $p, RuleKinds::COVERAGE);
            self::log("بدء قواعد {$p->country}");

            return $p;
        }, 3);
    }

    /** @param array<string, mixed> $in */
    public static function source(User $by, LawPack $p, array $in, ?string $id = null): LawSource
    {
        self::mustWrite($by);
        $v = ['kind' => hub_str($in['kind'] ?? null)];
        foreach (['title' => 300, 'issuer' => 200, 'reference' => 120] as $f => $max) $v[$f] = hub_fit(trim(hub_str($in[$f] ?? null)) ?: null, $max);
        $day = trim(hub_str($in['published_on'] ?? null));
        $url = trim(hub_str($in['url'] ?? null));
        $at = $url === '' ? null : PageAddress::of($url);
        self::refuse(! isset(LawSource::KINDS[$v['kind']]), 'kind', 'اختر نوعَ المصدر.');
        self::refuse($v['title'] === null, 'title', 'اكتب عنوانَ المصدر كما هو عند جهته.');
        self::refuse($day !== '' && (! FactShape::isDay($day) || $day > today()->toDateString()), 'published_on', 'اكتب يومَ نشرٍ صحيحاً مضى.');
        if (is_string($at)) self::refuse(true, 'url', $at);
        $v += ['published_on' => $day ?: null, 'url' => $at instanceof PageAddress ? $at->url : null];

        return self::locked($p, function () use ($by, $p, $v, $id) {
            if ($id === null) {
                $s = LawSource::create($v + ['pack_id' => $p->id, 'created_by' => $by->id, 'hands' => [(string) $by->id]]);
                self::log("مصدرٌ في قواعد {$p->country}: {$s->title}");

                return $s;
            }
            $s = LawSource::where('pack_id', $p->id)->whereKey($id)->firstOrFail();
            // ما وُقّع على قاعدةٍ تستند إليه صار جزءاً مما وُقّع عليه
            self::refuse(self::citing($s)->contains(fn (LawRuleVersion $x) => $x->state !== 'draft'), 'title', 'استندت إليه قاعدةٌ موقَّعة، فلا يتغيّر. سجّل المصدرَ الجديدَ وحدَه.');
            $s->update($v + ['hands' => array_values(array_unique([...(array) $s->hands, (string) $by->id]))]);
            SourceWatch::moved($s);
            self::log("تعديلُ مصدرٍ في قواعد {$p->country}: {$s->title}");

            return $s;
        });
    }

    /** النسخُ التي تستند إليه، إلا ما انتهى @return Collection<int, LawRuleVersion> */
    public static function citing(LawSource $s): Collection
    {
        return LawRuleVersion::query()->with('rule.pack')->where(fn ($q) => $q->whereIn('rule_id', LawRule::where('pack_id', $s->pack_id)->select('id'))->whereIn('state', ['draft', 'signed', 'active']))->oldest('id')->get()
            ->filter(fn (LawRuleVersion $v) => in_array((string) $s->id, array_column((array) $v->cites, 'source'), true))->values()->toBase();
    }

    /** قاعدةٌ جديدة، بنسختها الأولى مسودةً */
    public static function start(User $by, LawPack $p, string $kind): LawRuleVersion
    {
        self::mustWrite($by);
        self::refuse($kind === RuleKinds::COVERAGE || ! isset(RuleKinds::KINDS[$kind]), 'kind', 'اختر نوعَ القاعدة.');

        return self::locked($p, fn () => self::open($by, $p, $kind));
    }

    private static function open(User $by, LawPack $p, string $kind): LawRuleVersion
    {
        $r = LawRule::create(['pack_id' => $p->id, 'no' => (int) LawRule::where('pack_id', $p->id)->max('no') + 1, 'kind' => $kind, 'created_by' => $by->id]);

        return LawRuleVersion::create(['rule_id' => $r->id, 'no' => 1, 'title' => $kind === RuleKinds::COVERAGE ? 'ما تغطّيه قواعدُ ' . Countries::name($p->country) : 'قاعدةٌ لم تُسمَّ بعد', 'statement' => '', 'created_by' => $by->id, 'hands' => [(string) $by->id]]);
    }

    /** نسخةٌ بعد القائمة، تبدأ بما فيها */
    public static function next(User $by, LawRule $r): LawRuleVersion
    {
        self::mustWrite($by);

        return self::locked($r->pack()->firstOrFail(), function () use ($by, $r) {
            $all = LawRuleVersion::where('rule_id', $r->id)->orderByDesc('no')->get();
            $last = $all->get(0) ?? abort(404);
            self::refuse($all->contains(fn (LawRuleVersion $v) => in_array($v->state, ['draft', 'signed'], true)), 'rule', 'لهذه القاعدة نسخةٌ لم تُعتمد بعد. أكملها أو احذفها.');
            $v = LawRuleVersion::create($last->only(array_diff(LawRuleVersion::SUBSTANCE, ['in_force_from', 'in_force_to'])) + ['rule_id' => $r->id, 'no' => $last->no + 1, 'created_by' => $by->id, 'hands' => [(string) $by->id]]);
            self::log('بدء ' . self::name($v));

            return $v;
        });
    }

    /**
     * يكتب المسودة. وما وُقّع إن عُدّل عاد مسودةً وسقط توقيعُه
     *
     * @param  array{title: string, statement: string, expression: ?array<string, mixed>, inputs: array<string, array{label: string, type: string, unit?: ?string}>, outcome: array<string, mixed>, cites: list<array{source: string, article: string, quote: ?string}>, from: string, to: string}  $c
     */
    public static function write(User $by, LawRuleVersion $v, array $c): LawRuleVersion
    {
        self::mustWrite($by);

        return self::onVersion($v, function (LawRuleVersion $v, LawPack $p) use ($by, $c) {
            self::refuse(! in_array($v->state, ['draft', 'signed'], true), 'version', 'ما اعتُمد لا يُعدَّل. اكتب نسخةً بعده.');
            $kind = (string) $v->rule?->kind;
            [$outcome, $wrong] = RuleKinds::outcome($kind, $c['outcome']);
            if (trim($c['title']) === '' || mb_strlen($c['title']) > 200) $wrong['title'] = 'اكتب اسماً للقاعدة حتى 200 حرف.';
            if (trim($c['statement']) === '' || mb_strlen($c['statement']) > 5000) $wrong['statement'] = 'اكتب القاعدةَ بكلامٍ يُقرأ، حتى 5000 حرف.';
            foreach (['from', 'to'] as $f) if ($c[$f] !== '' && ! FactShape::isDay($c[$f])) $wrong[$f] = 'اكتب يوماً صحيحاً.';
            if ($c['from'] !== '' && $c['to'] !== '' && $c['to'] < $c['from']) $wrong['to'] = 'نهايتُها قبل بدايتها.';
            if ($kind !== RuleKinds::COVERAGE && $c['expression'] !== null && ($bad = RuleGrammar::wrong($c['expression'], RuleInputs::all($c['inputs']))) !== []) $wrong['when'] = implode(' ', $bad);
            $known = LawSource::where('pack_id', $p->id)->orderBy('id')->pluck('id')->map('strval')->all();
            foreach ($c['cites'] as $x) {
                if (! in_array($x['source'], $known, true)) $wrong['cites'] = 'اختر مصدراً من مصادر هذه الدولة.';
                elseif ($x['article'] === '') $wrong['cites'] = 'اكتب المادةَ أو البندَ من كلِّ مصدر.';
            }
            if ($wrong !== []) throw ValidationException::withMessages($wrong);
            // مثالٌ يسأل عمّا لم يعد في الشرط يُسقط، ولا يُترك ناجحاً بلا معنى
            $reads = RuleGrammar::reads($c['expression']);
            $cases = array_values(array_filter((array) $v->cases, fn (array $x) => array_diff(array_keys($x['given']), $reads) === []));
            $v->fill(['title' => trim($c['title']), 'statement' => trim($c['statement']), 'outcome' => $outcome, 'cites' => $c['cites'], 'in_force_from' => $c['from'] ?: null, 'in_force_to' => $c['to'] ?: null, 'cases' => $cases]
                + ($kind === RuleKinds::COVERAGE ? ['expression' => null, 'inputs' => null] : ['expression' => $c['expression'], 'inputs' => array_intersect_key($c['inputs'], array_flip($reads))]));
            self::touched($v, $by, 'كتابة');

            return $v;
        });
    }

    /** مثالٌ تُجرَّب به القاعدة قبل توقيعها @param array<string, mixed> $given */
    public static function addCase(User $by, LawRuleVersion $v, string $name, array $given, string $expect): LawRuleVersion
    {
        self::mustWrite($by);

        return self::onVersion($v, function (LawRuleVersion $v) use ($by, $name, $given, $expect) {
            self::refuse(! in_array($v->state, ['draft', 'signed'], true) || $v->expression === null, 'case', 'تُكتب الأمثلةُ على مسودةٍ لها شرط.');
            self::refuse(trim($name) === '' || mb_strlen($name) > 200, 'name', 'سمِّ المثال.');
            self::refuse(! in_array($expect, [RuleGrammar::YES, RuleGrammar::NO, RuleGrammar::UNKNOWN], true), 'expect', 'اختر الجوابَ المنتظر.');
            self::refuse(count((array) $v->cases) >= 20, 'case', 'عشرون مثالاً تكفي.');
            $kept = [];
            foreach (RuleInputs::of($v) as $k => $in) {
                $typed = trim(hub_str($given[$k] ?? null));
                if ($typed === '') continue;
                foreach (($parts = $in['many'] ? RuleForm::split($typed) : [$typed]) as $i => $x) {
                    $parts[$i] = RuleValue::read($in['type'], $x, $in['choices'] ?? []);
                    self::refuse($parts[$i] === null, "given.$k", "«{$in['label']}»: القيمةُ لا تُقرأ.");
                }
                $kept[$k] = implode(';', $parts);
            }
            $v->cases = [...(array) $v->cases, ['name' => trim($name), 'given' => $kept, 'expect' => $expect]];
            self::touched($v, $by, 'مثالٌ جديدٌ في');

            return $v;
        });
    }

    public static function dropCase(User $by, LawRuleVersion $v, int $at): LawRuleVersion
    {
        self::mustWrite($by);

        return self::onVersion($v, function (LawRuleVersion $v) use ($by, $at) {
            self::refuse(! in_array($v->state, ['draft', 'signed'], true) || ! isset($v->cases[$at]), 'case', 'لا مثالَ بهذا الرقم.');
            $v->cases = array_values(array_diff_key((array) $v->cases, [$at => 1]));
            self::touched($v, $by, 'حذفُ مثالٍ من');

            return $v;
        });
    }

    /** @return list<array{name: string, given: array<string, string>, expect: string, got: string}> الأمثلةُ كما تجيب القاعدةُ الآن */
    public static function tried(LawRuleVersion $v): array
    {
        $inputs = RuleInputs::of($v);
        $out = [];
        foreach ((array) $v->cases as $c) {
            $held = [];
            foreach ($inputs as $k => $in) $held[$k] = match (true) {
                ! isset($c['given'][$k]) => str_starts_with((string) $k, RuleInputs::ASKED) ? Held::unclear('فارغ') : Held::missing('فارغ'),
                $in['many'] => Held::set(explode(';', (string) $c['given'][$k]), true),
                // المبلغُ في المثال بعملة الشرط، وإن لم يذكر عملةً (سؤالٌ عن كتابته) فله عملةٌ ما
                default => Held::one((string) $c['given'][$k], $in['type'] === 'amount' ? self::unit($v->expression, $k) ?? 'XXX' : null),
            };
            $out[] = ['name' => $c['name'], 'given' => array_map('strval', $c['given']), 'expect' => $c['expect'], 'got' => RuleGrammar::judge($v->expression, $inputs, $held)];
        }

        return $out;
    }

    private static function unit(mixed $node, string $input): ?string
    {
        if (! is_array($node)) return null;
        if (($node['test']['input'] ?? null) === $input) return $node['test']['unit'] ?? null;
        foreach ([...(array) ($node['all'] ?? []), ...(array) ($node['any'] ?? []), $node['not'] ?? null] as $child) if (($u = self::unit($child, $input)) !== null) return $u;

        return null;
    }

    public static function discard(User $by, LawRuleVersion $v): void
    {
        self::mustWrite($by);
        self::onVersion($v, function (LawRuleVersion $v) {
            self::refuse($v->state !== 'draft', 'version', 'لا تُحذف إلا مسودة. وما وُقّع يُعاد أولاً.');
            self::refuse($v->rule?->kind === RuleKinds::COVERAGE && $v->no === 1, 'version', 'بيانُ التغطية يبقى: بلا اعتماده لا يُحكم بقواعد الدولة.');
            self::log('حذفُ مسودة ' . self::name($v));
            $r = $v->rule()->firstOrFail();
            $v->delete();
            if (! LawRuleVersion::where('rule_id', $r->id)->exists()) $r->delete();

            return $v;
        });
    }

    // ── التوقيعُ والاعتماد ──

    /** ما ينقصها قبل أن تُوقَّع @return list<string> */
    public static function lacks(LawRuleVersion $v): array
    {
        $kind = (string) $v->rule?->kind;
        $said = array_column(self::tried($v), 'expect');

        return array_values(array_filter([
            $v->statement === '' ? 'القاعدةُ بكلامٍ يُقرأ' : null,
            RuleKinds::outcome($kind, (array) $v->outcome)[1] !== [] ? ($kind === RuleKinds::COVERAGE ? 'ما لا تغطّيه' : 'ما تقوله حين تنطبق') : null,
            $v->in_force_from === null ? 'يومُ سريانها' : null,
            ...($kind === RuleKinds::COVERAGE ? [] : [
                (array) $v->cites === [] ? 'مصدرٌ ومادّتُه' : null,
                $v->expression === null ? 'متى تنطبق' : null,
                $v->expression !== null && RuleGrammar::wrong($v->expression, RuleInputs::all($v->inputs)) !== [] ? 'شرطٌ يُقرأ' : null,
                $v->expression !== null && ! isset($v->expression['always']) && (! in_array('yes', $said, true) || ! in_array('no', $said, true)) ? 'مثالٌ تنطبق فيه ومثالٌ لا تنطبق' : null,
                array_filter(self::tried($v), fn (array $c) => $c['got'] !== $c['expect']) !== [] ? 'أمثلةٌ تجيب كما يُنتظر' : null,
            ]),
        ]));
    }

    /** لماذا لا يوقّعها؟ null = يوقّع */
    public static function unsignable(User $u, LawRuleVersion $v): ?string
    {
        return match (true) {
            $v->state !== 'draft' => 'وُقّعت من قبل.',
            ! TwoPeople::isPerson($u) || RuleScope::qualification($u, (string) $v->rule?->pack?->country) === null => 'يوقّعها مؤهَّلٌ مسجَّلٌ لهذه الدولة.',
            self::lacks($v) !== [] => 'ينقصها: ' . implode('، ', self::lacks($v)) . '.',
            default => SourceWatch::standsInTheWay($v),
        };
    }

    public static function sign(User $by, LawRuleVersion $v, string $seen): LawRuleVersion
    {
        abort_unless(RuleScope::reads($by), 403, (string) RuleScope::denied($by));

        return self::onVersion($v, function (LawRuleVersion $v, LawPack $p) use ($by, $seen) {
            self::refuse(($why = self::unsignable($by, $v)) !== null, 'version', (string) $why);
            self::refuse(! hash_equals(self::seen($v), $seen), 'version', 'تغيّرت القاعدةُ أو مصدرُها منذ فتحتَ الصفحة. راجعها من جديد ثم وقّع.');
            StepUp::demand('action:law:rule_sign');
            $q = RuleScope::qualification($by, $p->country) ?? abort(403);
            $v->update(['state' => 'signed', 'signed_by' => $by->id, 'signed_at' => now(), 'signed_as' => $q->only(['title', 'body', 'licence_no']), 'qualified_id' => $q->id, 'signed_texts' => SourceMarks::keep($v), 'digest' => self::digest($v, self::sources($p))]);
            self::log('توقيعُ ' . self::name($v));

            return $v;
        });
    }

    /** لماذا لا يعتمدها؟ null = يعتمد */
    public static function unapprovable(User $u, LawRuleVersion $v, string $confirmed = ''): ?string
    {
        $signer = $v->signed_by === null ? null : User::with('role')->find($v->signed_by);
        // ومن كتب مصدرَها كتب فيما يُوقَّع عليه
        $texts = LawSource::query()->where(fn ($q) => $q->whereIn('id', array_column((array) $v->cites, 'source')))->oldest('id')->get();
        $others = array_values(array_unique(array_filter([(string) $v->signed_by, (string) $v->created_by, ...(array) $v->hands, ...$texts->flatMap(fn (LawSource $s) => [(string) $s->created_by, ...(array) $s->hands])->all()])));

        return match (true) {
            $v->state !== 'signed' => 'لا تُعتمد إلا بعد توقيع المؤهَّل.',
            ! RuleScope::approves($u) => 'يعتمدها حاملُ إذن «اعتماد القواعد القانونية».',
            // المالكُ ليس مستثنى هنا
            ! TwoPeople::isPerson($u) || in_array((string) $u->id, $others, true) => 'كتبتَ فيها أو في مصدرها أو وقّعتَها، فيعتمدها غيرُك.',
            ($one = TwoPeople::samePerson($u, $others)) !== null => ApprovalWords::of($one),
            // من سُحب تأهيلُه بعد أن وقّع وقبل الاعتماد لا يقوم توقيعُه
            $signer === null || RuleScope::qualification($signer, (string) $v->rule?->pack?->country)?->id !== $v->qualified_id => 'لم يعد تأهيلُ من وقّعها قائماً. تُعاد، ويوقّعها مؤهَّل.',
            ($changed = SourceWatch::standsInTheWay($v, $confirmed)) !== null => $changed,
            default => self::clash($v),
        };
    }

    /** @param string $confirmed بصمةُ الأسطر المُعلَّمة التي تبدّلت بعد التوقيع، كما قرأها (`SourceMarks::confirms`) */
    public static function approve(User $by, LawRuleVersion $v, string $seen, string $confirmed = ''): LawRuleVersion
    {
        abort_unless(RuleScope::approves($by), 403, 'اعتمادُ القواعد القانونية لحامل إذنه');

        return self::onVersion($v, function (LawRuleVersion $v, LawPack $p) use ($by, $seen, $confirmed) {
            self::refuse(($why = self::unapprovable($by, $v, $confirmed)) !== null, 'version', (string) $why);
            self::refuse(! hash_equals(self::seen($v), $seen) || ! hash_equals((string) $v->digest, self::digest($v, self::sources($p))), 'version', 'تغيّر ما يُعتمد منذ فتحتَ الصفحة. راجعه من جديد ثم اعتمد.');
            StepUp::demand('action:law:rule_approve');
            foreach (self::follows($v) as [$old, $to]) $to === null ? $old->update(['state' => 'superseded', 'ended_by' => $by->id, 'ended_at' => now(), 'end_reason' => "حلّت محلَّها النسخةُ {$v->no}"]) : $old->update(['capped_to' => $to]);
            $read = implode('. ', array_map(fn (array $x) => "كان: {$x['was']} وصار: {$x['now']}", SourceMarks::since($v)['marked']));
            $v->update(['state' => 'active', 'approved_by' => $by->id, 'approved_at' => now()]);
            self::log('اعتمادُ ' . self::name($v), $read === '' ? null : 'أكّد أن هذا لا يمسّها. ' . $read);

            return $v;
        });
    }

    /** ما يحدث للنسخ القائمة إن اعتُمدت هذه: تُنهى ليلةَ سريانها، أو تحلّ محلَّها كلَّها @return list<array{0: LawRuleVersion, 1: ?string}> */
    public static function follows(LawRuleVersion $v): array
    {
        $from = $v->in_force_from?->toDateString();
        $out = [];
        if ($from === null) return [];
        foreach (LawRuleVersion::where('rule_id', $v->rule_id)->where('state', 'active')->whereKeyNot($v->id)->orderBy('no')->get() as $old) {
            if ($old->until() !== null && $old->until() < $from) continue;
            $starts = (string) $old->in_force_from?->toDateString();
            if ($v->until() !== null && $starts > $v->until()) continue;
            $out[] = [$old, $starts < $from ? FactBook::before($from) : null];
        }

        return $out;
    }

    /** نسخةٌ تنتهي في وسط أخرى تترك أيّاماً بلا قاعدةٍ كانت مغطّاة: تُقال ولا تُصنع صامتة */
    private static function clash(LawRuleVersion $v): ?string
    {
        foreach (self::follows($v) as [$old]) if ($v->until() !== null && ($old->until() === null || $old->until() > $v->until())) return "تنتهي في {$v->until()}، والنسخةُ {$old->no} المعتمدةُ تسري بعده. مدّها أو أنهِ تلك أولاً.";

        return null;
    }

    /** تُعاد إلى كاتبها بسببها. لا تُجيز شيئاً، فلا تسأل «من أنت» */
    public static function giveBack(User $by, LawRuleVersion $v, string $reason): LawRuleVersion
    {
        abort_unless(RuleScope::approves($by) || RuleScope::writes($by), 403, 'إعادتُها لمن يكتبها أو يعتمدها');

        return self::onVersion($v, function (LawRuleVersion $v) use ($reason) {
            self::refuse($v->state !== 'signed', 'version', 'لا يُعاد إلا ما ينتظر الاعتماد.');
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $v->update(self::unsigned() + ['review_why' => hub_fit(trim($reason), 500)]);
            self::log('إعادةُ ' . self::name($v), $reason);

            return $v;
        });
    }

    /** يسقط حكمُها من ساعتها. شخصٌ واحدٌ يكفي: التوقّفُ عن القول أسلمُ من قولٍ خطأ */
    public static function withdraw(User $by, LawRuleVersion $v, string $reason): LawRuleVersion
    {
        abort_unless(RuleScope::approves($by) || RuleScope::qualification($by, (string) $v->rule?->pack?->country) !== null, 403, 'سحبُ القاعدة لمن يعتمدها أو لمؤهَّلٍ في دولتها');

        return self::onVersion($v, function (LawRuleVersion $v) use ($by, $reason) {
            self::refuse($v->state !== 'active', 'version', 'لا تُسحب إلا قاعدةٌ معتمدة.');
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $v->update(['state' => 'withdrawn', 'ended_by' => $by->id, 'ended_at' => now(), 'end_reason' => hub_fit(trim($reason), 500)]);
            self::log('سحبُ ' . self::name($v), $reason);

            return $v;
        });
    }

    /** تحتاج نظراً: تبقى تسري، ويُقال مع حكمها لماذا */
    public static function flag(LawRuleVersion $v, string $why): void
    {
        if ($v->state !== 'active') return;
        $v->update(['review_at' => $v->review_at ?? now(), 'review_why' => hub_fit($why, 500)]);
        self::log('تحتاج نظراً: ' . self::name($v), $why);
    }

    /** نظر فيها مؤهَّلٌ فوجدها قائمةً كما هي. وإن تغيّر حكمُها كُتبت نسخةٌ بعدها */
    public static function keep(User $by, LawRuleVersion $v, string $why, string $seen): LawRuleVersion
    {
        abort_unless(RuleScope::reads($by), 403, (string) RuleScope::denied($by));

        return self::onVersion($v, function (LawRuleVersion $v, LawPack $p) use ($by, $why, $seen) {
            self::refuse($v->state !== 'active' || $v->review_at === null, 'version', 'لا شيءَ ينتظر النظرَ فيها.');
            self::refuse(! TwoPeople::isPerson($by) || RuleScope::qualification($by, $p->country) === null, 'version', 'يقول إنها باقيةٌ مؤهَّلٌ مسجَّلٌ لهذه الدولة.');
            self::refuse(! hash_equals(self::seen($v), $seen), 'version', 'تغيّر سببُ النظر منذ فتحتَ الصفحة. اقرأه من جديد.');
            self::refuse(mb_strlen(trim($why)) < 5, 'reason', 'اكتب ما الذي قابلتَه، ولماذا بقيت.');
            StepUp::demand('action:law:rule_keep');
            $v->update(['review_at' => null, 'review_why' => null]);
            self::log('بقيت كما هي بعد النظر: ' . self::name($v), $why);

            return $v;
        });
    }

    // ── البصمة ──

    /** ما يُوقَّع عليه: محتواها كلُّه، وهويّةُ مصادرها @param Collection<string, LawSource> $sources */
    public static function digest(LawRuleVersion $v, Collection $sources): string
    {
        $said = [];
        foreach (LawRuleVersion::SUBSTANCE as $f) $said[$f] = $v->$f instanceof \DateTimeInterface ? $v->$f->format('Y-m-d') : $v->$f;

        return RuleGrammar::digest($said + ['rule' => (string) $v->rule_id, 'kind' => $v->rule?->kind, 'no' => $v->no, 'sources' => array_map(fn (array $c) => $sources->get($c['source'])?->said(), (array) $v->cites)]);
    }

    /** بصمةُ ما عُرض: محتواها، وحالُها، ومن وقّعها، وما تفعله بما قبلها، وما قيل عن مصدرٍ أُوقفت متابعتُه */
    public static function seen(LawRuleVersion $v): string
    {
        $p = $v->rule()->firstOrFail()->pack()->firstOrFail();
        $after = array_map(fn (array $x) => [$x[0]->id, $x[1]], self::follows($v));

        return hash_hmac('sha256', self::digest($v, self::sources($p)) . json_encode([$v->state, $v->signed_by, $v->signed_at?->timestamp, $v->review_why, $after, SourceMarks::prints($v), SourceWatch::stopped(array_column((array) $v->cites, 'source'))]), (string) config('app.key'));
    }

    /** @return Collection<string, LawSource> */
    public static function sources(LawPack $p): Collection
    {
        return LawSource::where('pack_id', $p->id)->orderBy('id')->get()->keyBy('id')->toBase();
    }

    public static function name(LawRuleVersion $v): string
    {
        return $v->rule?->ref() . ' نسخة ' . $v->no;
    }

    // ── الداخل ──

    private static function touched(LawRuleVersion $v, User $by, string $did): void
    {
        $v->hands = array_values(array_unique([...(array) $v->hands, (string) $by->id]));
        $v->fill(self::unsigned())->save();
        self::log($did . ' ' . self::name($v));
    }

    /** @return array<string, mixed> */
    private static function unsigned(): array
    {
        return ['state' => 'draft', 'signed_by' => null, 'signed_at' => null, 'signed_as' => null, 'signed_texts' => null, 'qualified_id' => null, 'digest' => null, 'review_why' => null];
    }

    private static function mustWrite(User $by): void
    {
        abort_unless(RuleScope::writes($by), 403, RuleScope::denied($by) ?? 'كتابةُ القواعد لمن يكتب الملفَّ القانوني');
    }

    /**
     * @template T
     *
     * @param  callable(LawRuleVersion, LawPack): T  $do
     * @return T
     */
    private static function onVersion(LawRuleVersion $v, callable $do): mixed
    {
        $p = $v->rule()->firstOrFail()->pack()->firstOrFail();

        return self::locked($p, fn () => $do(LawRuleVersion::with('rule.pack')->findOrFail($v->id), $p));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function locked(LawPack $p, callable $do): mixed
    {
        return DB::transaction(function () use ($p, $do) {
            LawPack::whereKey($p->id)->lockForUpdate()->value('id');

            return $do();
        }, 3);
    }

    public static function log(string $what, ?string $reason = null): void
    {
        hub_audit(self::AUDIT, null, null, $what, $reason === null ? [] : ['reason' => hub_fit($reason, 300)]);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
