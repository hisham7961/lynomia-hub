<?php

namespace App\Support\Law\Rules;

use App\Models\LawPack;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\User;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;

/** ما يُفعل من صفحات القواعد: الفعلُ، والصفحةُ بعده، وما يُقال. الحقُّ والمنطقُ في `RuleDesk` و`QualifiedDesk` */
final class RuleActions
{
    /** @param array<string, mixed> $in @return array{0: string, 1: ?string, 2: string} الصفحة (packs · pack · version · edit · people)، ومعرّفُها، وما يُقال */
    public static function run(User $u, string $do, array $in): array
    {
        $s = fn (string $f): string => hub_str($in[$f] ?? null);
        $pack = fn (): LawPack => LawPack::findOr($s('pack'), fn () => abort(404));
        $source = fn (): LawSource => LawSource::findOr($s('source'), fn () => abort(404));
        $v = fn (): LawRuleVersion => LawRuleVersion::with('rule.pack')->findOr($s('version'), fn () => abort(404));

        switch ($do) {
            case 'pack': return ['pack', RuleDesk::pack($u, $s('country'))->id, 'بدأت قواعدُ الدولة. اكتب أولاً ما تغطّيه وما لا تغطّيه.'];
            case 'source': return ['pack', RuleDesk::source($u, $pack(), $in, $s('source') ?: null)->pack_id, 'حُفظ المصدر'];
            case 'watch': return ['pack', ($s1 = $source())->pack_id, SourceWatch::set($u, $s1, $s('on') === '1')->state === 'on' ? 'تُتابَع صفحتُه من الآن. اضغط «اقرأها الآن» لتبدأ.' : 'أُوقفت متابعتُه، ولا نعرف بعدها إن تغيّر نصُّه'];
            case 'look':
                abort_unless(RuleScope::writes($u), 403, RuleScope::denied($u) ?? 'متابعةُ النصوص لمن يكتب القواعد');

                return ['pack', ($s1 = $source())->pack_id, SourceWatch::answer(SourceWatch::look($s1->id, true), $s1)];
            case 'skip':
                SourceMarks::skip($u, $c1 = LawSourceChange::findOr($s('change'), fn () => abort(404)), (int) $s('at'));

                $n = SourceMarks::citing(LawSource::findOrFail($c1->source_id));

                return ['pack', $c1->pack_id, 'لا يُنبَّه بتغيُّر هذا السطر من الآن. ما كان وما صار عند المصدر، وتعيده متى شئت.' . ($n > 0 ? ' ' . SourceMarks::warning($n) : '')];
            case 'unskip': return ['pack', ($s1 = $source())->pack_id, SourceMarks::unskip($u, $s1, $s('mark'))->state === 'on' ? 'عاد التنبيهُ بتغيُّر السطر' : 'يعود التنبيهُ بتغيُّر السطر حين تُتابَع صفحتُه'];
            case 'accept': return ['pack', ($s1 = $source())->pack_id, SourceWatch::answer(SourceMarks::accept($u, $s1, $s('seen')), $s1)];
            case 'changed': return ['pack', SourceWatch::done($u, LawSourceChange::findOr($s('change'), fn () => abort(404)), $s('note'))->pack_id, 'كُتب ما وجدتَه. والقواعدُ التي تحتاج نظراً باقيةٌ في قائمتها.'];
            case 'rule': return ['edit', RuleDesk::start($u, $pack(), $s('kind'))->id, 'بدأت مسودةُ القاعدة'];
            case 'next': return ['edit', RuleDesk::next($u, LawRule::findOr($s('rule'), fn () => abort(404)))->id, 'بدأت نسخةٌ جديدةٌ بما في السابقة. السابقةُ تسري حتى تُعتمد هذه.'];
            case 'write':
                abort_if(RuleForm::rows($x = $v()) === null, 422, 'شرطُ هذه القاعدة لا يعرضه النموذج، فلا يُعدَّل منه.');

                return ['version', RuleDesk::write($u, $x, RuleForm::content($in))->id, 'حُفظت المسودة'];
            case 'case': return ['version', RuleDesk::addCase($u, $v(), $s('name'), (array) ($in['given'] ?? []), $s('expect'))->id, 'أُضيف المثال'];
            case 'uncase': return ['version', RuleDesk::dropCase($u, $v(), (int) $s('at'))->id, 'حُذف المثال'];
            case 'discard':
                $at = ($x = $v())->rule?->pack_id;
                RuleDesk::discard($u, $x);

                return ['pack', $at, 'حُذفت المسودة'];
            case 'sign': return ['version', RuleDesk::sign($u, $v(), $s('seen'))->id, 'وُقّعت. لا يُحكم بها حتى يعتمدها شخصٌ ثانٍ.'];
            case 'approve': return ['version', RuleDesk::approve($u, $v(), $s('seen'), $s('confirmed'))->id, 'اعتُمدت، ويُحكم بها في أيّام سريانها'];
            case 'return': return ['version', RuleDesk::giveBack($u, $v(), $s('reason'))->id, 'أُعيدت مسودةً، وسقط توقيعُها'];
            case 'withdraw': return ['version', RuleDesk::withdraw($u, $v(), $s('reason'))->id, 'سُحبت، ولم يعد يُحكم بها'];
            case 'keep': return ['version', RuleDesk::keep($u, $v(), $s('reason'), $s('seen'))->id, 'كُتب أنها باقيةٌ كما هي'];
            case 'qualify': QualifiedDesk::record($u, $in);

                return ['people', null, 'سُجِّل المؤهَّل'];
            case 'unqualify': QualifiedDesk::revoke($u, $s('qualified'), $s('reason'));

                return ['people', null, 'سُحب التأهيل. وما وقّعه يبقى معتمداً ويحتاج نظراً.'];
            default: abort(422, 'لا فعلَ بهذا الاسم هنا');
        }
    }
}
