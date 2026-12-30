<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\MarketPaper;
use App\Models\User;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Facts;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Facades\DB;

/** شركةٌ تنظر في دخول «متاجر جدة». يكتب عنه من يتابع المنافسين، ويقرّر من يحمل رايةَ الاعتماد */
trait EntryFixture
{
    use MarketFixture;

    protected Market $market;

    protected User $decider;

    protected function bootEntry(): void
    {
        $this->bootMarket();
        $this->decider = $this->reader([$this->co->id], ['competitors' => ['v' => 1], 'decisions' => ['v' => 1, 'a' => 1]], ['flags' => ['approve' => 1]]);
        $this->market = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر جدة', 'country' => 'السعودية', 'buyers' => 'firms']);
    }

    /** جوابٌ رُئي مصدرُه أمس @param array<string, mixed> $x */
    protected function fact(string $question, array $x = [], ?User $u = null): MarketFact
    {
        $plain = ['kind' => $question === 'sales' ? 'assumed' : 'source', 'source' => 'تقرير الغرفة', 'seen_on' => '2026-07-01'];
        $of = Questions::isText($question) ? ['body' => 'جوابٌ مكتوب'] : ['number' => '100', 'counts' => 'المتاجر الصغيرة', 'currency' => 'SAR', 'year' => 2025];

        return EntryDesk::fact($u ?? $this->rep, $this->market, $x + $plain + $of + ['question' => $question]);
    }

    /** نسخةٌ حُسم فيها كلُّ شيء @param array<string, mixed> $x */
    protected function paper(array $x = [], ?User $u = null): MarketPaper
    {
        $last = EntryBook::latest([$this->market->id])[$this->market->id] ?? null;

        return EntryDesk::write($u ?? $this->rep, $this->market, $x + ['offer' => 'باقة المتاجر', 'asks' => array_fill_keys(array_keys(Questions::ASKS), ['state' => 'none']), 'stops' => 'إن لم يشترك 30 متجراً في الشهر الرابع'], $last->version ?? 0);
    }

    /** حالُ السؤال الآن */
    protected function stands(string $question): string
    {
        return Facts::standing([$this->market->id])[$this->market->id][$question]['state'];
    }

    /** بصمةُ ما في الصفحة الآن */
    protected function seen(?User $u = null): string
    {
        return (string) EntryBook::page($u ?? $this->decider, $this->market->refresh())['seen'];
    }

    protected function decides(string $verdict, ?User $u = null, string $why = 'الأرقامُ تكفي'): void
    {
        EntryDesk::decide($u ?? $this->decider, $this->market->refresh(), $verdict, $why, null, $this->seen($u));
    }

    /** من يتابع السوقَ في شركةٍ أخرى مفعَّلةٍ لها القدرة */
    protected function far(): User
    {
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);

        return $this->reader([$other->id], self::marketMatrix() + ['decisions' => ['v' => 1, 'a' => 1]], ['flags' => ['approve' => 1]]);
    }

    /** @return list<string> */
    protected function alerts(): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', 'market:paper:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }
}
