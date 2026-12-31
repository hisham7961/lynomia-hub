<?php

namespace App\Support\Law\Facts;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;

/** ما تُبنى منه صفحةُ حقيقةٍ واحدة، في الويب والجوال معاً: ما يُفعل بها، وحقولُها بما كُتب فيها، ومصادرُها التي يقرؤها الكاتب */
final class FactForm
{
    /** ما يُفعل بصفٍّ مكتوب ⇒ ما يعنيه */
    public const DOES = [
        'new' => ['اكتبها', 'إن لم تعرف يومَ بدايتها بدقّة فاكتب أوّلَ يومٍ تعرف أنها كانت صحيحةً فيه.'],
        'change' => ['تغيّرت', 'تنتهي الحاليةُ ليلةَ اليوم الذي تكتبه، وتبقى لمن يقرأ يوماً مضى.'],
        'correct' => ['كانت خطأً', 'تحلّ هذه محلَّها في كلِّ أيّامها. القديمةُ تبقى في السجل بسبب تصحيحها، ولا تُقرأ في يوم.'],
        'end' => ['انتهت', 'غادر المدير أو أُغلق الفرع، ولا شيءَ بعدها.'],
        'withdraw' => ['اسحبها', 'لم تكن صحيحةً قطّ. تخرج من كلِّ يومٍ مضى، ويعود ما كانت قد حلّت محلَّه.'],
        'verify' => ['تحقَّق منها', 'قابلتَها بمصدرها ووجدتَها كما كُتبت. يُكتب اسمُك بجانب اسم من كتبها.'],
    ];

    /** ما يكتب حقيقةً، وغيرُه يحسم واحدةً مكتوبة */
    private const WRITES = ['new', 'change', 'correct'];

    /**
     * @param  \Closure(string): string  $ask  ما طُلب: `fact` صفٌّ مكتوب، أو `key` لحقيقةٍ جديدة، ثم `do`، و`what` لِما ليس له، و`source`
     * @return array<string, mixed>
     */
    public static function of(User $u, LegalEntity|Company $x, \Closure $ask): array
    {
        abort_unless(EntityScope::writesOf($u, $x), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        $of = $x instanceof LegalEntity ? 'entity' : 'company';
        $private = EntityScope::seesPrivateOf($u, $x);
        $row = $ask('fact') === '' ? null : FactBook::find($x, $ask('fact'), $private);
        $key = $row === null ? $ask('key') : $row->fact_key;
        abort_unless((FactKey::KEYS[$key]['of'] ?? null) === $of && ($private || ! FactKey::isPrivate($key)), 404);
        $does = self::does($row, $key);
        abort_if($does === [], 404);
        $do = in_array($ask('do'), $does, true) ? $ask('do') : $does[0];
        $writes = in_array($do, self::WRITES, true);
        $src = $row === null ? null : FactSource::said($u, [$row])[(string) $row->id];
        $again = $do === 'correct' && $row !== null;

        return ['x' => $x, 'of' => $of, 'do' => $do, 'does' => array_intersect_key(self::DOES, array_flip($does)), 'writes' => $writes, 'key' => $key, 'kind' => FactKey::KEYS[$key], 'row' => $row, 'said' => $row?->said() ?? self::start($x, $key, $ask('what')),
            // التصحيحُ يبدأ من أيّام الصفِّ نفسِها ومصدرِه، والتغييرُ يومُه جديد. ومن جاء من صفحة محضرٍ يجده مختاراً
            'from' => $again || ($do === 'new' && $row !== null) ? $row->from() : null, 'until' => $again && $row->superseded_by_id === null ? $row->to() : null, 'note' => $again ? $row->source_note : null,
            'ref' => $row === null ? $ask('source') : ($again && $row->source_module !== null && ! ($src['hidden'] ?? false) ? $row->source_module . ':' . $row->source_id : null),
            'src' => $src, 'by' => $row === null ? null : EntityPage::people([$row->created_by])[$row->created_by] ?? null, 'why' => $do === 'verify' && $row !== null ? FactBook::unverifiable($u, $row) : null,
            'name' => $x instanceof LegalEntity ? EntityScope::name($u, $x) : (EntityPage::companyNames($u, collect([(string) $x->id]))[(string) $x->id] ?? 'الشركة'),
            'sources' => $writes ? FactSource::options($u, $x) : [], 'countries' => $writes ? Countries::NAMES : [], 'entities' => $writes && $key === 'shareholder' ? self::others($u, $x) + array_fill_keys(array_filter([$row?->said()['holder_entity_id'] ?? null]), 'كيانٌ لا يظهر لحسابك') : []];
    }

    /** @return list<key-of<self::DOES>> */
    private static function does(?LegalEntityFact $row, string $key): array
    {
        return match (true) {
            $row === null => ['new'],
            $row->withdrawn_at !== null => [],
            $row->provenance === LegalEntityFact::PROPOSED => ['new', 'withdraw'],
            // ما تلاه غيرُه لا يتغيّر ولا ينتهي مرّةً أخرى، وقد يكون مكتوباً خطأً
            $row->superseded_by_id !== null => ['correct', 'verify', 'withdraw'],
            in_array($key, FactKey::NONE, true) => ['correct', 'end', 'verify', 'withdraw'],
            default => ['change', 'correct', 'end', 'verify', 'withdraw'],
        };
    }

    /** ما يُملأ من نفسه: عملةُ الكيان لرأس ماله، ودولتُه لعنوانه، وما ليس له @return array<string, string> */
    private static function start(LegalEntity|Company $x, string $key, string $what): array
    {
        $out = [];
        if ($x instanceof LegalEntity && isset(FactKey::KEYS[$key]['fields']['currency'])) $out['currency'] = (string) $x->currency;
        if ($x instanceof LegalEntity && in_array($key, ['registered_address', 'branch', 'bank_account'], true)) $out['country'] = $x->country;
        if (in_array($key, FactKey::NONE, true)) $out['what'] = $what;

        return array_filter($out);
    }

    /** @return array<string, string> كياناتٌ عندنا قد تكون هي المالك */
    private static function others(User $u, LegalEntity|Company $x): array
    {
        return EntityScope::query($u)->whereKeyNot($x->getKey())->orderBy('created_at')->orderBy('id')->get()->mapWithKeys(fn (LegalEntity $e) => [(string) $e->id => EntityScope::name($u, $e)])->sort()->all();
    }
}
