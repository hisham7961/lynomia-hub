<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\Facts;
use App\Support\Insights\Strategy\SectionAccess;

/** **«أندخل السوقَ السعودي؟»** — ما لا نعرفه أولاً، ثم ما نفترضه، ثم ما نعرفه بمصدره. والقرارُ لصاحبه */
final class MarketEntryTool extends SectionTool
{
    protected const SECTION = SectionAccess::MARKET;

    protected const ABOUT = 'الأسواقُ التي ندرس دخولَها: ما لا نعرفه عن كلٍّ منها وما نفترضه وما نعرفه بمصدره، وورقةُ الدخول وقرارُها. بلا `market` تعود الأسواقُ كلُّها. **استعملها لكلِّ سؤالٍ عن دخول سوقٍ أو بلد.**';

    protected const NOTE = 'ابدأ بما لا نعرفه. وما حالُه «نفترضه» لا يُقال حقيقة: قل إنه افتراض. ولا تُجب من عندك عن سؤالٍ جوابُه `null`. ولا تنصح بالدخول ولا بتركه، ولا تذكر ما يطلبه القانون: يُسأل عنه مختصّ.';

    public function key(): string
    {
        return 'hub_market_entry';
    }

    protected function args(): array
    {
        return ['market' => ['type' => 'string', 'description' => 'اسمُ السوق كما في القائمة؛ وبلا اسمٍ تعود الأسواقُ كلُّها']];
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        ['rows' => $all, 'more' => $more] = EntryBook::markets($u, $c->id);
        $ask = hub_ar_norm((string) ($args['market'] ?? ''));
        $hit = $ask === '' ? [] : array_values(array_filter($all, fn (array $m) => hub_ar_norm($m['name']) === $ask));
        if (count($hit) === 1) return $this->one($u, $c, $hit[0]['id']);

        $link = route('markets.index', ['company' => $c->id]);
        $rows = array_map(fn (array $m) => ['market' => $m['name'], 'country' => $m['country'], 'state' => $m['state'] === 'open' ? 'ندرسه' : 'تركناه', 'unknown' => $m['tally']['unknown'], 'assumed' => $m['tally']['assumed'], 'known' => $m['tally']['known'],
            'paper' => $m['paper'] === null ? 'لم تُكتب' : "النسخة {$m['paper']['version']} في {$m['paper']['on']}", 'verdict' => $m['paper']['verdict_label'] ?? null, 'decided_on' => $m['paper']['decided_on'] ?? null, 'changed_since_paper' => self::moved($m['paper'])], $all);

        return self::told($u, $c, $rows, [self::count('أسواقٌ ندرسها', count(array_filter($all, fn (array $m) => $m['state'] === 'open')), $link, 'ما لم نتركه')], [], [],
            [$all === [] ? 'لا سوقَ مسجَّلاً لهذه الشركة.' : ($ask === '' ? 'الأعدادُ من أسئلةٍ ثابتةٍ تُسأل عن كلِّ سوق.' : 'لا سوقَ واحداً بهذا الاسم: أعِد النداءَ بـ`market` من القائمة، أو اسأله أيَّها يريد.'), $more > 0 ? "ولم يُقرأ {$more} سوقاً لكثرتها." : null]);
    }

    private function one(User $u, CompanyPick $c, string $id): AskToolResult
    {
        $page = EntryBook::page($u, EntryBook::market($u, $id));
        $link = route('markets.show', $id);
        $rows = [];
        foreach ($page['parts'] as $qs) foreach ($qs as $q) {
            $facts = array_merge(...array_column($q['lines'], 'facts'));
            $join = fn (string $k) => implode('؛ ', array_values(array_unique(array_filter(array_column($facts, $k))))) ?: null;
            $rows[] = ['question' => $q['ask'], 'state' => $q['state_label'], 'answer' => $join('said'), 'basis' => $join('kind_label'), 'source' => $join('source'), 'seen_on' => $join('seen_on')];
        }
        // رقمٌ رسميٌّ عن البلد كلِّه: يُقال بسنته ومصدره، ولا يُعدّ جواباً عن سؤال
        foreach ($page['official']['rows'] ?? [] as $r) if ($r['said'] !== null) $rows[] = ['question' => $r['label'] . ' (عن البلد كله)', 'state' => 'إحصاء رسمي', 'answer' => "{$r['said']} في {$r['year']}", 'basis' => $r['note'], 'source' => $page['official']['source'], 'seen_on' => $r['read_on']];
        $measured = [];
        foreach (['unknown' => ['ما لا نعرفه', 'بلا جواب، أو جوابُه قديمٌ أو فيه قولان'], 'assumed' => ['ما نفترضه', 'كُتب افتراضاً بلا مصدر'], 'known' => ['ما نعرفه', 'له مصدرٌ أو قائلٌ ويوم']] as $k => [$label, $means]) $measured[] = self::count($label, $page['tally'][$k], $link, $means);
        $p = $page['paper'];

        return self::told($u, $c, $rows, $measured, [], [], ['السوق: ' . $page['market']['name'] . '.', $page['said'], $page['market']['state'] === 'open' ? null : 'تركنا هذا السوق: قل ذلك.',
            $p === null ? 'لم تُكتب ورقةُ الدخول بعد.' : "آخرُ ورقةٍ النسخةُ {$p['version']} في {$p['on']}: {$p['verdict_label']}" . ($p['decided_on'] === null ? '.' : " في {$p['decided_on']}."), self::moved($p) === null ? null : 'وتغيّر بعد كتابتها: ' . self::moved($p) . '.']);
    }

    /** @param array<string, mixed>|null $paper */
    private static function moved(?array $paper): ?string
    {
        return implode('، ', $paper['moved'] ?? []) ?: null;
    }
}
