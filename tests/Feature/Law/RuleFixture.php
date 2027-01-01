<?php

namespace Tests\Feature\Law;

use App\Models\LawPack;
use App\Models\LawQualified;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\User;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\CompanyFeatures;

/** قواعدُ دولةٍ مُختلَقةٌ للتجربة: لا قانونَ في هذه الاختبارات، والأسماءُ والأرقامُ لا تعني شيئاً */
trait RuleFixture
{
    use LawFixture;

    protected User $writer;

    protected User $adviser;

    protected User $second;

    protected LawPack $pack;

    protected LawSource $text;

    protected function bootRules(): void
    {
        $this->bootLaw();
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->writer = $this->person(self::WRITE);
        $this->adviser = $this->person();
        $this->second = $this->person(self::READ + ['lawRules' => 1]);
        $this->pack = RuleDesk::pack($this->writer, 'KW');
        $this->text = RuleDesk::source($this->writer, $this->pack, ['kind' => 'other', 'title' => 'نصٌّ تجريبيّ', 'reference' => 'ت/1', 'url' => 'https://law.example.test/text']);
    }

    protected function qualified(?User $u = null, string $country = 'KW'): LawQualified
    {
        return LawQualified::create(['user_id' => ($u ?? $this->adviser)->id, 'country' => $country, 'title' => 'محامٍ', 'body' => 'جهةٌ تجريبية', 'licence_no' => 'T-1', 'starts_on' => '2027-01-01', 'recorded_by' => $this->owner->id]);
    }

    /** @param array<string, mixed> $c */
    protected function written(LawRuleVersion $v, array $c = []): LawRuleVersion
    {
        return RuleDesk::write($this->writer, $v, $c + ['title' => 'قاعدةٌ تجريبية', 'statement' => 'جملةٌ تجريبيةٌ تُقرأ.', 'expression' => ['test' => ['input' => 'employees', 'of' => 'one', 'op' => '>=', 'values' => ['7']]], 'inputs' => [],
            'outcome' => ['what' => 'فعلٌ تجريبيّ'], 'cites' => [['source' => $this->text->id, 'article' => 'بند 1', 'quote' => null]], 'from' => '2027-01-01', 'to' => '']);
    }

    /** مسودةٌ لا ينقصها شيء @param array<string, mixed> $c */
    protected function ready(array $c = [], string $kind = 'duty', string $yes = '7', string $no = '6'): LawRuleVersion
    {
        $v = $this->written(RuleDesk::start($this->writer, $this->pack, $kind), $c);
        $in = array_key_first(\App\Support\Law\Rules\RuleInputs::of($v));
        if ($in === null) return $v;
        RuleDesk::addCase($this->writer, $v, 'تنطبق', [$in => $yes], 'yes');

        return RuleDesk::addCase($this->writer, $v, 'لا تنطبق', [$in => $no], 'no');
    }

    protected function coverage(): LawRuleVersion
    {
        $v = LawRuleVersion::whereHas('rule', fn ($q) => $q->where('pack_id', $this->pack->id)->where('kind', 'coverage'))->orderBy('no')->firstOrFail();

        return $this->passed($this->written($v, ['title' => 'ما تغطّيه', 'statement' => 'تغطّي أمثلةً.', 'expression' => null, 'outcome' => ['lacks' => 'كلَّ ما سواها'], 'cites' => []]));
    }

    /** وقّعها المؤهَّلُ واعتمدها الثاني */
    protected function passed(LawRuleVersion $v): LawRuleVersion
    {
        if (LawQualified::where('user_id', $this->adviser->id)->doesntExist()) $this->qualified();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->unasked(fn () => RuleDesk::approve($this->second, $v->fresh(), RuleDesk::seen($v->fresh())));

        return $v->fresh();
    }
}
