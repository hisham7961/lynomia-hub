<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Contracts\ReadsAFile;
use App\Support\Connect\Files\Bank\Said;
use App\Support\Connect\Files\Bank\Statements;
use Brick\Math\BigDecimal;
use DOMElement;
use Generator;
use XMLReader;

/**
 * ISO 20022: تقريرُ يومٍ (camt.052) وكشفُ حسابٍ (camt.053) وإشعارٌ بحركاتٍ مفردة (camt.054)، بالإصدارات التي تستعملها البنوك.
 *
 * القيدُ حركةٌ واحدةٌ في الحساب ولو ضمّ دفعاتٍ كثيرة: تلك أجزاؤه، تُقاس عليه ولا تُعدّ بجانبه. و`CdtDbtInd` يقول إلى أين
 * ذهب المالُ في العكس أيضاً. لا تعريفَ يُقرأ ولا إبدالَ يُجرى ولا شيءَ يُجلب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Camt.php
 */
final class Camt implements ReadsAFile
{
    /** الرسالةُ => [العنصرُ الذي يحملها، وعنصرُ حسابٍ واحد] */
    private const MESSAGES = ['052' => ['BkToCstmrAcctRpt', 'Rpt'], '053' => ['BkToCstmrStmt', 'Stmt'], '054' => ['BkToCstmrDbtCdtNtfctn', 'Ntfctn']];

    /** إصداراتُ الثلاث التي تسمّي الأشياءَ نفسَها في الأماكن نفسِها */
    private const VERSIONS = ['02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12', '13'];

    private const BALANCES = [
        'OPBD' => ['opening', 'booked'], 'PRCD' => ['opening', 'booked'], 'CLBD' => ['closing', 'booked'], 'ITBD' => ['interim', 'booked'], 'CLAV' => ['closing', 'available'], 'ITAV' => ['interim', 'available'],
        'OPAV' => ['opening', 'available'],
    ];

    private const MOST_PARTS = 50;

    /** @return Generator<int, array<string, mixed>> */
    public function rows(string $path): Generator
    {
        $plain = self::withoutItsDeclaration($path);
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            // `LIBXML_NONET` لا يجلب شيئاً، وبلا علمَي الإبدال والتعريف لا يُجرى إبدالٌ ولا يُحمَّل تعريف. ويُقرأ ممّا في
            // الذاكرة: ملفٌّ ثانٍ منه كان ليقف مكشوفاً بجانب الأوّل
            if ($plain === '' || ! $reader->XML($plain, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_BIGLINES)) throw new FileRefused(FileRefused::BROKEN);

            yield from $this->message($reader);

            foreach (libxml_get_errors() as $error) throw new FileRefused(in_array($error->code, [5, 73, 77], true) ? FileRefused::CUT_OFF : FileRefused::BROKEN, $error->line);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function message(XMLReader $reader): Generator
    {
        $ceiling = new Ceiling;
        [$at, $names, $account, $line, $pages] = [[], ['', ''], self::nobody(false), 0, []];
        $goesOn = self::next($reader);

        while ($goesOn) {
            $ceiling->step($line ?: null);
            if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF) throw new FileRefused(FileRefused::ENTITIES);
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                $goesOn = self::next($reader);

                continue;
            }
            if ($reader->depth > Ceiling::DEEPEST) throw new FileRefused(FileRefused::TOO_DEEP);

            $at = [...array_slice($at, 0, $reader->depth), $reader->localName];
            if ($reader->depth === 0) {
                if ($at !== ['Document'] || preg_match('/^urn:iso:std:iso:20022:tech:xsd:camt\.(05[234])\.001\.(\d\d)$/', $reader->namespaceURI, $said) !== 1 || ! in_array($said[2], self::VERSIONS, true)) throw new FileRefused(FileRefused::NOT_KNOWN);
                $names = self::MESSAGES[$said[1]];
            }

            $isOfOne = count($at) >= 3 && $at[1] === $names[0] && $at[2] === $names[1];
            // رسالةٌ من صفحات: أيُّ كشوفها انقطع بها يقوله رصيداه
            if (array_slice($at, 1) === [$names[0], 'GrpHdr', 'MsgPgntn'] && ($one = @$reader->expand()) instanceof DOMElement) $pages = array_map(static fn (int|bool|null $told): int|bool|null => $told === false ? null : $told, self::pages($one));

            if ($isOfOne && count($at) === 3) {
                $account = [...self::nobody($names === self::MESSAGES['054']), ...$pages];
            } elseif ($isOfOne && count($at) === 4) {
                $one = @$reader->expand();
                // بدايتُه هنا ونهايتُه ليست، أو هي شيءٌ آخر. وأيُّهما يُسأل عنه في الآخر
                if (! $one instanceof DOMElement) return libxml_get_errors() === [] ? throw new FileRefused(FileRefused::CUT_OFF, $line ?: null) : null;
                $line = $one->getLineNo();

                match ($at[3]) {
                    'Id' => $account['statement'] = trim($one->textContent),
                    'StmtPgntn', 'RptPgntn', 'NtfctnPgntn' => $account = [...$account, ...self::pages($one)],
                    'CreDtTm' => $account['made_at'] = self::moment(trim($one->textContent)),
                    'FrToDt' => [$account['from'], $account['to']] = [self::day(self::text($one, 'FrDtTm') ?? self::text($one, 'FrDt')), self::day(self::text($one, 'ToDtTm') ?? self::text($one, 'ToDt'))],
                    default => null,
                };
                if ($at[3] === 'Acct') {
                    $account['number'] = self::text($one, 'Id', 'IBAN') ?? self::text($one, 'Id', 'Othr', 'Id');
                    $account['currency'] = self::text($one, 'Ccy');

                    yield $line => $account;
                } elseif ($at[3] === 'Bal') {
                    yield $line => $this->balance($one);
                } elseif ($at[3] === 'Ntry') {
                    $ceiling->row($line);

                    yield $line => $this->entry($one);
                }
                unset($one);
                $goesOn = self::next($reader, true);

                continue;
            }

            $goesOn = self::next($reader);
        }
    }

    /** @return array<string, mixed> */
    private static function nobody(bool $isANotice): array
    {
        return ['what' => Said::ACCOUNT, 'number' => null, 'is_card' => false, 'currency' => null, 'statement' => null, 'from' => null, 'to' => null, 'made_at' => null, 'is_first' => true, 'is_whole' => true, 'page' => null, 'is_notice' => $isANotice];
    }

    /** @return array{page: ?int, is_first: bool, is_whole: bool} أيُّ ورقةٍ هذه، وهل بعدها أخرى */
    private static function pages(DOMElement $one): array
    {
        $page = self::text($one, 'PgNb');
        $page = $page !== null && preg_match('/^\d{1,9}$/D', $page) === 1 ? (int) $page : null;

        return ['page' => $page, 'is_first' => $page === null || $page <= 1, 'is_whole' => self::text($one, 'LastPgInd') !== 'false'];
    }

    /** ما عيبُ الملفّ يُسأل عنه في الآخر، وتحذيرُ المكتبة لا يقول أكثر */
    private static function next(XMLReader $reader, bool $past = false): bool
    {
        return $past ? @$reader->next() : @$reader->read();
    }

    /** الملفُّ بلا سطره الأوّل: يقول بأيِّ حروفٍ كُتب قبل أن يُعاد بحروفنا */
    private static function withoutItsDeclaration(string $path): string
    {
        $text = (string) file_get_contents($path);
        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $text) === 1) throw new FileRefused(FileRefused::ENTITIES);

        return (string) preg_replace('/^\s*<\?xml[^>]*\?>/', '', CharacterSet::decode($text, CharacterSet::UTF_8), 1);
    }

    /** @return array<string, mixed> */
    private function balance(DOMElement $one): array
    {
        [$when, $kind] = self::BALANCES[self::text($one, 'Tp', 'CdOrPrtry', 'Cd')] ?? [null, null];
        if ($when === null) return ['what' => Said::LEFT, 'why' => 'another_balance'];

        [$amount, $currency] = self::money($one);
        $said = self::text($one, 'Dt', 'DtTm') ?? self::text($one, 'Dt', 'Dt');
        $on = self::day($said);

        return match (true) {
            $amount === null => Said::refused('amount', 'not_an_amount'),
            $on === null => Said::refused('on', 'not_a_day'),
            default => ['what' => Said::BALANCE, 'when' => $when, 'kind' => $kind, 'amount' => $amount, 'currency' => $currency, 'on' => $on, 'at' => self::moment((string) $said), 'is_inside' => self::text($one, 'Tp', 'SubTp', 'Cd') === 'INTM']
                + (($at = self::instant($said)) === null ? [] : ['placed' => ['on' => $at]]),
        };
    }

    /** @return array<string, mixed> */
    private function entry(DOMElement $one): array
    {
        [$amount, $currency] = self::money($one);
        $state = self::text($one, 'Sts', 'Cd') ?? self::text($one, 'Sts');
        [$said, $told] = [self::text($one, 'ValDt', 'DtTm') ?? self::text($one, 'ValDt', 'Dt'), self::text($one, 'BookgDt', 'DtTm') ?? self::text($one, 'BookgDt', 'Dt')];
        $value = self::day($said);
        $booked = self::day($told) ?? $value;
        $placed = array_filter(['booked_on' => self::instant(self::day($told) === null ? $said : $told), 'value_on' => self::instant($said)]);

        if ($state === 'INFO') return ['what' => Said::LEFT, 'why' => 'only_for_information'];
        if ($amount === null) return Said::refused('amount', 'not_an_amount');
        if ($currency === null) return Said::refused('currency', 'currency_unknown');
        if ($booked === null) return Said::refused('booked_on', 'not_a_day');
        if (! in_array($state, ['BOOK', 'PDNG', 'FUTR'], true)) return Said::refused('state', 'word_not_known');

        $payments = array_merge(...array_map(static fn (DOMElement $details): array => self::all($details, 'TxDtls'), self::all($one, 'NtryDtls')));
        $only = count($payments) === 1 ? $payments[0] : null;
        $isOut = str_starts_with($amount, '-');
        [$parts, $fit] = $only !== null ? [[], null] : $this->parts($payments, $amount, $currency, $isOut);
        $first = self::all($one, 'NtryDtls')[0] ?? null;
        $batch = $first === null ? null : (self::text($first, 'Btch', 'MsgId') ?? self::text($first, 'Btch', 'PmtInfId'));
        $money = $only ?? $one;
        $elsewhere = self::all($money, 'AmtDtls', 'InstdAmt', 'Amt')[0] ?? self::all($one, 'AmtDtls', 'InstdAmt', 'Amt')[0] ?? null;
        $elsewhere = $elsewhere !== null && $elsewhere->getAttribute('Ccy') !== $currency ? $elsewhere : null;
        $charges = self::text($one, 'Chrgs', 'TtlChrgsAndTaxAmt');

        return [
            'what' => Said::ENTRY, 'state' => $state === 'BOOK' ? 'booked' : 'pending', 'booked_on' => $booked, 'value_on' => $value, 'amount' => $amount, 'currency' => $currency,
            'kind' => self::kind($one, $only),
            'number' => Said::reference(self::text($one, 'AcctSvcrRef') ?? ($only === null ? null : self::text($only, 'Refs', 'AcctSvcrRef'))),
            'reference' => ($only === null ? null : self::referenceOf($only)) ?? Said::reference($batch),
            'about' => Said::about([$only === null ? null : self::wordsOf($only), self::text($one, 'AddtlNtryInf'), ...array_map(static fn (array $part): ?string => $part['about'] ?? $part['reference'], $parts)]),
            'other_side' => $only === null ? null : self::otherSide($only, $isOut),
            'fee' => $charges === null ? null : Said::amount($charges),
            'original_amount' => $elsewhere === null ? null : Said::amount(trim($elsewhere->textContent)), 'original_currency' => $elsewhere?->getAttribute('Ccy') ?: null,
            'rate' => $elsewhere === null ? null : Said::amount((string) (self::text($money, 'AmtDtls', 'InstdAmt', 'CcyXchg', 'XchgRate') ?? self::text($money, 'AmtDtls', 'TxAmt', 'CcyXchg', 'XchgRate')
                ?? self::text($one, 'AmtDtls', 'TxAmt', 'CcyXchg', 'XchgRate')), places: 12),
            'is_reversal' => in_array(self::text($one, 'RvslInd'), ['true', '1'], true), 'instead_of' => null, 'takes_back' => false, 'parts' => $parts, 'parts_fit' => $fit,
        ] + ($placed === [] ? [] : ['placed' => $placed]);
    }

    /**
     * دفعاتُ قيدٍ يقف عن كثير، وهل تبلغ مبلغَه.
     *
     * @param  list<DOMElement>  $payments
     * @return array{list<array{amount: ?string, currency: ?string, reference: ?string, about: ?string}>, ?bool} null حيث لا يقول واحدٌ منها مبلغاً
     */
    private function parts(array $payments, string $amount, string $currency, bool $isOut): array
    {
        [$sum, $isTold, $parts] = [BigDecimal::zero(), $payments !== [], []];

        foreach ($payments as $payment) {
            [$one, $in] = self::money($payment);
            if ($one === null) {
                $told = self::all($payment, 'AmtDtls', 'TxAmt', 'Amt')[0] ?? null;
                [$one, $in] = $told === null ? [null, null] : [Said::amount(trim($told->textContent)), $told->getAttribute('Ccy') ?: null];
                if ($one !== null && $isOut) $one = Said::minus($one);
            }
            $isTold = $isTold && $one !== null && $in === $currency;
            if ($isTold) $sum = $sum->plus((string) $one);
            if (count($parts) < self::MOST_PARTS) $parts[] = ['amount' => $one, 'currency' => $in, 'reference' => self::referenceOf($payment), 'about' => self::wordsOf($payment)];
        }

        return [$parts, $isTold ? $sum->isEqualTo($amount) : null];
    }

    private static function referenceOf(DOMElement $payment): ?string
    {
        return Said::reference(self::text($payment, 'Refs', 'EndToEndId')) ?? Said::reference(self::text($payment, 'RmtInf', 'Strd', 'CdtrRefInf', 'Ref'))
            ?? Said::reference(self::text($payment, 'Refs', 'TxId')) ?? Said::reference(self::text($payment, 'Refs', 'InstrId'));
    }

    private static function wordsOf(DOMElement $payment): ?string
    {
        return Said::about([...array_map(static fn (DOMElement $said): string => $said->textContent, self::all($payment, 'RmtInf', 'Ustrd')), self::text($payment, 'AddtlTxInf')]);
    }

    /** من في الطرف الآخر: حسابُه حيث يُسمّى، وإلا اسمُه */
    private static function otherSide(DOMElement $payment, bool $isOut): ?string
    {
        $who = $isOut ? 'Cdtr' : 'Dbtr';

        return self::text($payment, 'RltdPties', $who . 'Acct', 'Id', 'IBAN') ?? self::text($payment, 'RltdPties', $who . 'Acct', 'Id', 'Othr', 'Id')
            ?? self::text($payment, 'RltdPties', $who, 'Pty', 'Nm') ?? self::text($payment, 'RltdPties', $who, 'Nm');
    }

    private static function kind(DOMElement $one, ?DOMElement $only): string
    {
        $codeOf = static fn (DOMElement $of): string => implode('/', array_map(strval(...), [self::text($of, 'BkTxCd', 'Domn', 'Cd'), self::text($of, 'BkTxCd', 'Domn', 'Fmly', 'Cd'), self::text($of, 'BkTxCd', 'Domn', 'Fmly', 'SubFmlyCd')]));
        $code = $codeOf($one);
        if ($code === '//' && $only !== null) $code = $codeOf($only);

        return match (true) {
            preg_match('#/(?:CHRG|COMM|FEES|COME)$#', $code) === 1 => 'fee',
            str_ends_with($code, '/INTR') => 'interest',
            str_ends_with($code, '/TAXE') => 'tax',
            str_starts_with($code, 'FORX/') => 'exchange',
            preg_match('#^PMNT/(?:CCRD|MCRD)/#', $code) === 1 => 'card',
            str_starts_with($code, 'PMNT/CNTR/') => 'cash',
            preg_match('#^PMNT/(?:RCDT|ICDT|RDDT|IDDT|RRCT|IRCT)/#', $code) === 1 => 'transfer',
            $code === '//' => 'unknown',
            default => 'other',
        };
    }

    /** @return array{?string, ?string} بإشارته، ومعه عملتُه */
    private static function money(DOMElement $one): array
    {
        $told = self::all($one, 'Amt')[0] ?? null;
        $amount = $told === null ? null : Said::amount(trim($told->textContent));
        $way = self::text($one, 'CdtDbtInd');
        // لا يضع البنكُ إشارة: إلى أين ذهب المالُ كلمةٌ وحدها
        if ($told === null || $amount === null || str_starts_with($amount, '-') || ! in_array($way, ['CRDT', 'DBIT'], true)) return [null, null];

        return [$way === 'DBIT' ? Said::minus($amount) : $amount, $told->getAttribute('Ccy') ?: null];
    }

    private static function text(DOMElement $one, string ...$path): ?string
    {
        $found = self::all($one, ...$path)[0] ?? null;
        $said = $found === null ? '' : trim($found->textContent);

        return $said === '' ? null : $said;
    }

    /** @return list<DOMElement> ما يقف في آخر طريقٍ من الأسماء */
    private static function all(DOMElement $one, string ...$path): array
    {
        $here = [$one];
        foreach ($path as $name) {
            $below = [];
            foreach ($here as $element) {
                for ($child = $element->firstChild; $child !== null; $child = $child->nextSibling) if ($child instanceof DOMElement && $child->localName === $name) $below[] = $child;
            }
            $here = $below;
        }

        return $here;
    }

    /** لحظةٌ قيلت منطقتُها بجانبها، فلا يُعرف يومُها إلا بمنطقة المصدر. ومنتصفُ الليل يومٌ وحدَه */
    private static function instant(?string $said): ?string
    {
        return $said !== null && preg_match('/^\d{4}-\d\d-\d\dT(?!00:00:00)\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $said) === 1 ? $said : null;
    }

    /** اليومُ كما كتبه البنكُ أيّاً كانت المنطقةُ بعده. وأيّامُ الحركات تُوضع بمنطقة المصدر ({@see Statements}) */
    private static function day(?string $said): ?string
    {
        return $said === null ? null : Said::day(str_replace('-', '', substr($said, 0, 10)));
    }

    private static function moment(string $said): ?string
    {
        return preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(Z|[+-]\d\d:\d\d)?$/D', $said) === 1 ? $said : null;
    }
}
