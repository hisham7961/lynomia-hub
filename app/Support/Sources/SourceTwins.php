<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCompany;
use App\Support\Platform\Counted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **ما في المستورد نفسِه من مكرّرٍ وناقص**: رمزُ صنفٍ يحمله صنفان، ومستندٌ له مبلغٌ ولا بندَ له. يُقال ولا يُدمج ولا يُحذف:
 * ما تشابه في رمزه ليس دليلاً على أنه واحد، والإصلاحُ في أودو. ولا يُذكر صنفٌ لم تتعامل به هذه الشركة، فالحسابُ قد يجمع شركات.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Quality/Checks/{DuplicateSourceIdentities,IncompleteOrderLines,IncompleteInvoiceLines}.php
 */
final class SourceTwins
{
    private const SHOWN = 5;

    /** ما يدخل رقماً: مؤكَّدُ الأوامر ومرحَّلُ الفواتير */
    private const PAPERS = [
        'orders' => [['sale', 'done'], 'order_day', 'order'],
        'invoices' => [['posted'], 'invoice_day', 'invoice'],
    ];

    /**
     * @param  Collection<int, OdooCompany>  $sources  من `MirrorScope` حصراً
     * @return list<string>
     */
    public static function notes(string $part, Collection $sources): array
    {
        if ($sources->isEmpty()) return [];

        return $part === 'products' ? self::codes($sources) : (isset(self::PAPERS[$part]) ? self::bare($part, $sources) : []);
    }

    /** @param Collection<int, OdooCompany> $sources @return list<string> */
    private static function codes(Collection $sources): array
    {
        $used = fn (Builder $lines) => $lines->selectRaw('1')->whereColumn('s.product_odoo_id', 'odoo_products.odoo_id')
            ->whereColumn('s.connection_id', 'odoo_products.connection_id')->whereIn('s.odoo_company_id', $sources->pluck('id')->all())->whereNull('s.removed_at');
        $live = fn () => DB::table('odoo_products')->whereIn('connection_id', $sources->pluck('connection_id')->unique()->all())->whereNull('removed_at')->where('active', true)
            ->whereNotNull('default_code')->where('default_code', '!=', '');
        // الرموزُ المكرّرةُ في الحساب كلِّه أوّلاً، ثم من تعاملت به الشركة: الثاني أغلى فلا يُسأل عن كلِّ صنف
        $codes = $live()->selectRaw('connection_id, lower(default_code) as code')->groupByRaw('connection_id, lower(default_code)')->havingRaw('count(*) > 1')->orderBy('code')->pluck('code')->unique(null, true)->values()->all();
        $by = [];
        foreach (array_chunk($codes, 500) as $some) {
            foreach ($live()->whereIn(DB::raw('lower(default_code)'), $some)->where(fn ($w) => $w->whereExists($used(DB::table('odoo_sales_order_lines as s')))->orWhereExists($used(DB::table('odoo_invoice_lines as s'))))
                ->orderBy('default_code')->orderBy('odoo_id')->orderBy('id')->get(['connection_id', 'default_code', 'name']) as $r) {
                $by[$r->connection_id . '|' . mb_strtolower((string) $r->default_code)][] = $r;
            }
        }
        $by = array_values(array_filter($by, fn (array $x) => count($x) > 1));
        $say = array_map(fn (array $x) => "الرمزُ «{$x[0]->default_code}» يحمله أكثرُ من صنف: " . implode('، ', array_map(fn (object $r) => '«' . $r->name . '»', array_slice($x, 0, 3))) . (count($x) > 3 ? ' وغيرُها' : '')
            . '. مبيعاتُه ومخزونُه مقسومةٌ بينها. إن كانت صنفاً واحداً فادمجها في أودو', array_slice($by, 0, self::SHOWN));

        return count($by) > self::SHOWN ? [...$say, 'ومعها رموزٌ مكرّرةٌ أخرى: ' . (count($by) - self::SHOWN)] : $say;
    }

    /** @param Collection<int, OdooCompany> $sources @return list<string> */
    private static function bare(string $part, Collection $sources): array
    {
        [$states, $day, $noun] = self::PAPERS[$part];
        $papers = fn () => $part === 'orders'
            ? DB::table('odoo_sales_orders as p')->whereNotExists(DB::table('odoo_sales_order_lines as l')->selectRaw('1')->whereColumn('l.order_id', 'p.id')->whereNull('l.removed_at'))
            : DB::table('odoo_invoices as p')->whereNotExists(DB::table('odoo_invoice_lines as l')->selectRaw('1')->whereColumn('l.invoice_id', 'p.id')->whereNull('l.removed_at'));
        $q = fn () => $papers()->whereIn('odoo_company_id', $sources->pluck('id')->all())->whereNull('removed_at')->whereIn('state', $states)->where('amount_untaxed', '!=', 0);
        if (($n = $q()->count()) === 0) return [];
        $names = $q()->orderByDesc($day)->orderByDesc('odoo_id')->orderBy('id')->limit(self::SHOWN)->pluck('name')->filter()->all();

        return ['لها مبلغٌ ولا بنودَ لها عندنا: ' . Counted::of($n, $noun) . ($names === [] ? '' : '، منها ' . implode('، ', $names)) . '. مجموعُها صحيح، ولا تظهر في التوزيع بالصنف'];
    }

    /**
     * ما يحتاج نظراً من المستورد كلِّه، لمركز الجودة: الاسمُ والحالُ وسببُه والرابط.
     *
     * @return list<array{company: string, part: string, tone: string, state: string, why: ?string, url: string}>
     */
    public static function open(\App\Models\User $u): array
    {
        $out = [];
        foreach (SourceQuality::companies($u) as $id => $name) {
            foreach (SourceQuality::rows($u, (string) $id) as $p) {
                if ($p['on'] && in_array($p['tone'], ['wn', 'bad'], true)) $out[] = ['company' => $name, 'part' => $p['label'], 'tone' => $p['tone'], 'state' => $p['state'], 'why' => $p['gaps'][0] ?? null,
                    'url' => route('sources.quality', ['company' => (string) $id])];
            }
        }

        return $out;
    }
}
