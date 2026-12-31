<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\SectionAccess;

/** **«هل تغيّر شيءٌ عند المنافسين؟»** — حالُ الصفحات المراقَبة وأيامُها. ونصُّ ما تغيّر لا يدخل نموذجاً */
final class WatchedPagesTool extends SectionTool
{
    protected const SECTION = SectionAccess::MARKET;

    protected const ABOUT = 'صفحاتُ المنافسين التي نراقبها: متى قُرئت ومتى تغيّرت، وما ينتظر من يقرؤه. **استعملها لسؤال «هل تغيّر شيءٌ عند المنافسين؟».**';

    protected const NOTE = 'لا يصلك نصُّ ما تغيّر: قل إنه في صفحة المراقبة ولا تخمّنه. وما تعذّرت قراءتُه لا نعرف أتغيّر أم لا، فلا تقل إنه كما هو. وهذه صفحاتٌ اختارها زملاؤك، لا كلُّ ما عند المنافس.';

    public function key(): string
    {
        return 'hub_watched_pages';
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        $all = PageBook::pages($u, $c->id);
        $link = route('market.pages', ['company' => $c->id]);
        $on = array_filter($all, fn (array $p) => $p['on']);
        $measured = [
            self::count('صفحاتٌ نراقبها', count($on), $link, 'ما لم توقف مراقبتُه'),
            self::count('صفحاتٌ تغيّرت ولم يُقرأ خبرُها', count(array_filter($all, fn (array $p) => $p['waiting'] > 0)), $link, 'فيها تغيُّرٌ لم يقل أحدٌ إنه قرأه'),
            self::count('صفحاتٌ تعذّرت قراءتُها', count(array_filter($all, fn (array $p) => $p['miss'])), $link, 'في آخر محاولة، فلا نعرف أتغيّرت'),
        ];
        $rows = array_map(fn (array $p) => ['page' => $p['name'], 'rival' => $p['rival'], 'site' => $p['site'], 'watched' => $p['on'], 'state' => $p['said'], 'changed_on' => $p['news'][0]['seen_on'] ?? null, 'what_changed' => isset($p['news'][0]) ? $p['news'][0]['said'] : null, 'changes_not_read' => $p['waiting'], 'read_on' => $p['read_on']], $all);
        $refs = array_map(fn (array $p) => 'competitors:' . $p['rival_id'], array_filter($all, fn (array $p) => $p['rival_id'] !== null));

        return self::told($u, $c, $rows, $measured, array_values($refs), [], [$all === [] ? 'لا صفحةَ تُراقَب لهذه الشركة.' : null]);
    }
}
