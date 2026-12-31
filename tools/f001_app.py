import re,io
def sub(p, pairs):
    s=open(p,encoding='utf-8').read()
    for a,b,*n in pairs:
        c=s.count(a); want=n[0] if n else 1
        assert c==want, (p,a,c)
        s=s.replace(a,b)
    open(p,'w',encoding='utf-8').write(s)

C='\\App\\Support\\Finance\\Currency'
sub('app/Models/FinDocument.php',[
 ("number_format($billed + (float) $this->total, 3)", C+"::format($billed + (float) $this->total, $quote->currency)"),
 ("number_format((float) $quote->total, 3)", C+"::format($quote->total ?? 0, $quote->currency)"),
 ("number_format(max(0, (float) $quote->total - $billed), 3)", C+"::format(max(0, (float) $quote->total - $billed), $quote->currency)"),
])
sub('app/Support/Documents/ChangeOrderDoc.php',[
 ("$money = fn ($v) => number_format((float) $v, 3) . ' ' . $cur;", "$money = fn ($v) => $e("+C+"::text($v, (string) $co->currency));"),
])
sub('app/Support/Documents/Proposal.php',[
 ("$money = fn ($v) => number_format((float) $v, 3) . ' ' . $cur;", "$fig = fn ($v) => "+C+"::format($v, (string) $q->currency);\n        $money = fn ($v) => $e("+C+"::text($v, (string) $q->currency));"),
 ("number_format((float) $l->unit_price, 3)", "$fig($l->unit_price)"),
 ("<b>' . number_format((float) $l->line_total, 3) . '</b></td></tr>';", "<b>' . $fig($l->line_total) . '</b></td></tr>';"),
 ("<b>' . number_format((float) $l->line_total, 3) . ' ' . $cur . '</b></td></tr>';", "<b>' . $money($l->line_total) . '</b></td></tr>';"),
 ("($amt ? number_format($amt, 3) : '—')", "($amt ? $fig($amt) : '—')"),
])
sub('app/Support/Documents/ContractVars.php',[
 ("'المبلغ' => $contract->value !== null ? rtrim(rtrim(number_format((float) $contract->value, 3, '.', ','), '0'), '.') : null,", "'المبلغ' => $contract->value !== null ? "+C+"::format($contract->value, $contract->currency) : null,"),
])
sub('app/Support/Platform/FlowRunner.php',[
 ("number_format((float) ($q->total ?? 0), 3) . ' ' . (string) ($q->currency ?? '')", C+"::text($q->total ?? 0, (string) ($q->currency ?? ''))"),
])
sub('app/Support/Platform/Modules/FaceRow.php',[
 ("return $v === null ? null : number_format($v, floor($v) == $v ? 0 : \\App\\Support\\Finance\\Currency::decimals($this->row->{$this->fields['currency']['col'] ?? 'currency'} ?? setting('app.currency', 'د.ك')));",
  "return $v === null ? null : \\App\\Support\\Finance\\Currency::format($v, $this->row->{$this->fields['currency']['col'] ?? 'currency'} ?? setting('app.currency', 'د.ك'));"),
])
sub('app/Support/Insights/Recommendations.php',[
 ("->get(['id', 'doc_no', 'partner', 'total', 'paid', 'due']);", "->get(['id', 'doc_no', 'partner', 'total', 'paid', 'due', 'currency']);"),
 ("'باقٍ ' . number_format($rem, 1) . ' متأخر '", "'باقٍ ' . "+C+"::text($rem, $d->currency) . ' متأخر '"),
])
sub('app/Support/Finance/FinPayment.php',[
 ("private static function sum(User $actor, float $v, string $prefix = ''): string", "private static function sum(User $actor, float $v, ?string $cur, string $prefix = ''): string"),
 ("' (' . $prefix . number_format($v, 3) . ')'", "' (' . $prefix . Currency::format($v, $cur) . ')'"),
 ("'مبلغ العكس (' . number_format($amount, 3) . ') أكبر من صافي ما دُفع من هذا الحساب' . self::sum($actor, $net)", "'مبلغ العكس (' . Currency::format($amount, $fresh->currency) . ') أكبر من صافي ما دُفع من هذا الحساب' . self::sum($actor, $net, $fresh->currency)"),
 ("'مبلغ العكس (' . number_format($amount, 3) . ') أكبر من المدفوع' . self::sum($actor, $paid)", "'مبلغ العكس (' . Currency::format($amount, $fresh->currency) . ') أكبر من المدفوع' . self::sum($actor, $paid, $fresh->currency)"),
])
sub('app/Support/Finance/Pricing.php',[
 ("return number_format($v, $v == (int) $v ? 0 : Currency::decimals($cur)) . ' ' . ($cur ?: (string) setting('app.currency', 'د.ك'));", "return Currency::text($v, $cur ?: (string) setting('app.currency', 'د.ك'));"),
])
sub('app/Support/Finance/QuoteActions.php',[
 ("number_format((float) $q->total, 3) . ' ' . $q->currency", "Currency::text($q->total, $q->currency)"),
])
sub('app/Http/Controllers/Web/PayrollController.php',[
 ("number_format((float) $run->total, 3)", C+"::format($run->total, $run->currency)"),
 ("number_format($sum, 3)", C+"::format($sum, $run->currency)"),
])
sub('app/Http/Controllers/Web/QuoteController.php',[
 ("number_format($total, 3)", C+"::format($total, $q->currency)",2),
])
sub('app/Console/Commands/HubAutomation.php',[
 ("number_format($ba['spent'], 2) . ' من ' . number_format($ba['amount'], 2) . ' ' . $ba['currency']", C+"::format($ba['spent'], $ba['currency']) . ' من ' . "+C+"::text($ba['amount'], $ba['currency'])"),
 ("number_format((float) $rec->amount, 2) . ' ' . ($rec->currency ?: '')", C+"::text($rec->amount, $rec->currency)"),
])
sub('app/Console/Commands/HubDigest.php',[
 ("$v = rtrim(rtrim(number_format((float) $k['value'], $k['money'] ? 3 : 1), '0'), '.');", "$v = $k['money'] ? "+C+"::format($k['value'], $k['cur'] ?: $k['unit'])\n                    : rtrim(rtrim(number_format((float) $k['value'], 1), '0'), '.');"),
])
sub('app/Support/Insights/KpiCentre.php',[
 ("        $d = $money || $kind === self::KIND_MONEY ? 3 : self::kindDefaults($kind)['decimals'];\n        $txt = number_format((float) $value, $d);\n        if ($d > 0) $txt = rtrim(rtrim($txt, '0'), '.');      // ٨٠٫٠ ⇒ ٨٠\n\n        $u = trim((string) ($unit ?? self::kindDefaults($kind)['unit']));\n",
  "        $u = trim((string) ($unit ?? self::kindDefaults($kind)['unit']));\n        if ($money || $kind === self::KIND_MONEY) return "+C+"::text($value, $u);\n\n        $d = self::kindDefaults($kind)['decimals'];\n        $txt = number_format((float) $value, $d);\n        if ($d > 0) $txt = rtrim(rtrim($txt, '0'), '.');      // ٨٠٫٠ ⇒ ٨٠\n"),
 ("     * **والمبلغُ حتى ثلاثِ خانات** حين يحملها (١٢٫٣٤٥ لا ١٢)، والأصفارُ تُقصّ. و`decimals` النوعِ\n     * يبقى لتقريبِ خطِّ الأساس وحدَه: عمودُ الهدف بمنزلتين.\n",
  "     * **والمبلغُ بمنازل عملته** (الدينارُ ثلاثٌ دائماً). و`decimals` نوعِ المال يبقى لتقريبِ خطِّ\n     * الأساس وحدَه: عمودُ الهدف بمنزلتين.\n"),
])
