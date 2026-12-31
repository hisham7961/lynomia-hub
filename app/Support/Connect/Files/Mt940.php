<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Contracts\ReadsAFile;
use App\Support\Connect\Files\Bank\Said;
use DateTimeImmutable;
use Generator;

/**
 * SWIFT MT940: كشفُ حسابٍ، حقلاً حقلاً ومعه ما على الأسطر التي بعده.
 *
 * للحركة يومُ قيمتها، ويومُ قيدها حيث يكتبه البنكُ وحدَه؛ وسنتُه هي التي تجعله بجانب الأوّل. و`RC` يعكس دائناً فيُخرج مالاً،
 * و`RD` عكسُه. وفي المبلغ فاصلةٌ قبل كسره ولا شيءَ في غيرها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Mt940.php
 */
final class Mt940 implements ReadsAFile
{
    private const KINDS = [
        'TRF' => 'transfer', 'STO' => 'transfer', 'DDT' => 'transfer', 'DCR' => 'transfer', 'BOE' => 'transfer', 'CLR' => 'transfer', 'SAL' => 'transfer', 'CHG' => 'fee', 'COM' => 'fee', 'BRF' => 'fee',
        'INT' => 'interest', 'DIV' => 'interest', 'FEX' => 'exchange', 'CSH' => 'cash', 'CDT' => 'cash', 'TAX' => 'tax', 'VAT' => 'tax', 'CRD' => 'card', 'POS' => 'card', 'CHK' => 'other', 'ECK' => 'other', 'TCK' => 'other',
        'MSC' => 'unknown', 'RTI' => 'unknown',
    ];

    /** @return Generator<int, array<string, mixed>> */
    public function rows(string $path): Generator
    {
        $ceiling = new Ceiling;
        [$account, $entry, $hasEnded] = [null, null, true];

        foreach ($this->fields($path) as $line => [$tag, $said]) {
            // ما يقف بعد الحركة منها، ولا يقول إنّها انتهت إلا الحقلُ التالي
            if ($entry !== null && $tag !== '86') {
                yield $entry[0] => $this->entry($entry[1], null, (string) ($account['currency'] ?? ''));
                $entry = null;
            }

            switch ($tag) {
                case '20':
                    if (! $hasEnded) throw new FileRefused(FileRefused::CUT_OFF, $line);
                    $account = ['what' => Said::ACCOUNT, 'number' => null, 'is_card' => false, 'currency' => null, 'statement' => null, 'from' => null, 'to' => null, 'made_at' => null, 'is_first' => true, 'is_whole' => true];
                    $hasEnded = false;

                    break;

                case '25':
                case '25P':
                    if ($account === null) throw new FileRefused(FileRefused::BROKEN, $line);
                    $account['number'] = trim(strtok($said, "\n") ?: '') ?: null;

                    break;

                case '28':
                case '28C':
                    if ($account === null) throw new FileRefused(FileRefused::BROKEN, $line);
                    $account['statement'] = trim($said) ?: null;
                    $account['page'] = preg_match('~/(\d{1,9})$~D', trim($said), $its) === 1 ? (int) $its[1] : null;

                    break;

                case '60F':
                case '60M':
                    // `M` في رصيديه تقول إنّ ورقةً من الكشف نفسِه قبل هذه أو بعدها
                    $balance = [...$this->balance($said, 'opening', 'booked'), 'is_inside' => $tag === '60M'];
                    if ($balance['what'] === Said::REFUSED || $account === null) throw new FileRefused(FileRefused::BROKEN, $line);

                    // الرصيدُ السابقُ رصيدُ يومٍ قبله، واليومُ الأوّلُ تقوله الحركات
                    $account['currency'] = $balance['currency'];

                    yield $line => $account;
                    yield $line => $balance;

                    break;

                case '61':
                    if (($account['currency'] ?? null) === null) throw new FileRefused(FileRefused::BROKEN, $line);
                    $ceiling->row($line);
                    $entry = [$line, $said];

                    break;

                case '86':
                    if ($entry !== null) {
                        yield $entry[0] => $this->entry($entry[1], $said, (string) ($account['currency'] ?? ''));
                        $entry = null;
                    }

                    break;

                case '62F':
                case '62M':
                    $hasEnded = true;

                    yield $line => [...$this->balance($said, 'closing', 'booked'), 'is_inside' => $tag === '62M'];

                    break;

                case '64':
                    yield $line => $this->balance($said, 'closing', 'available');

                    break;
            }
        }

        // الرصيدُ في الآخر تطلبه الصيغة. وبلاه لا يُعرف ما ينقص
        if ($entry !== null || ! $hasEnded) throw new FileRefused(FileRefused::CUT_OFF, $entry[0] ?? null);
    }

    /** @return Generator<int, array{string, string}> كلُّ حقلٍ وما على أسطره */
    private function fields(string $path): Generator
    {
        $file = fopen($path, 'rb') ?: throw new FileRefused(FileRefused::BROKEN);
        [$field, $hasBegun] = [null, false];

        try {
            $ceiling = new Ceiling;
            for ($line = 1; ($read = fgets($file, Ceiling::LONGEST_CELL)) !== false; $line++) {
                $ceiling->step($line);
                // ظرفُ الرسالة. نصُّها يبدأ بعد `{4:` وينتهي بشرطة
                $read = (string) preg_replace('/^(?:\{[1235]:(?:[^{}]|\{[^{}]*\})*\})*\{4:\s*/', '', rtrim($read, "\r\n"));

                if (preg_match('/^-\}?(?:\{5:.*\})?\s*$/', $read) === 1 || preg_match('/^\{[1235]:/', $read) === 1) {
                    if ($field !== null) yield $field[0] => [$field[1], $field[2]];
                    $field = null;
                } elseif (preg_match('/^:(\d{2}[A-Z]?):(.*)$/s', $read, $begins) === 1) {
                    if ($field !== null) yield $field[0] => [$field[1], $field[2]];
                    [$field, $hasBegun] = [[$line, $begins[1], $begins[2]], true];
                } elseif ($field !== null && $read !== '') {
                    $field[2] .= "\n" . $read;
                    if (strlen($field[2]) > Ceiling::LONGEST_CELL) throw new FileRefused(FileRefused::CELL_TOO_LONG, $line);
                } elseif ($hasBegun && trim($read) !== '') {
                    throw new FileRefused(FileRefused::BROKEN, $line);
                }
            }
            if ($field !== null) yield $field[0] => [$field[1], $field[2]];
        } finally {
            fclose($file);
        }
    }

    /** @return array<string, mixed> */
    private function balance(string $said, string $when, string $kind): array
    {
        if (preg_match('/^([CD])(\d{6})([A-Z]{3})(\d{1,15},\d{0,6})$/D', trim($said), $told) !== 1) return Said::refused('amount', 'not_an_amount');
        $on = self::day($told[2]);
        $amount = Said::amount($told[4], ',');

        return $on === null || $amount === null ? Said::refused('on', 'not_a_day') : [
            'what' => Said::BALANCE, 'when' => $when, 'kind' => $kind, 'amount' => $told[1] === 'D' ? Said::minus($amount) : $amount, 'currency' => $told[3], 'on' => $on, 'at' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function entry(string $said, ?string $about, string $currency): array
    {
        [$first, $second] = [...explode("\n", $said, 2), ''];

        // يومُ القيمة، ويومُ القيد، والعلامة، وحرفُ العملة، والمبلغ، والنوع، ومرجعُ صاحب الحساب، ومرجعُ البنك
        if (preg_match('/^(\d{6})(\d{4})?(RC|RD|EC|ED|C|D)([A-Z])?(\d{1,15}(?:,\d{0,6})?)([SNF])([A-Z0-9]{3})(.*)$/D', rtrim($first), $told) !== 1) return Said::refused('entry', 'not_an_entry');

        $value = self::day($told[1]);
        $booked = $value === null || $told[2] === '' ? $value : self::dayNextTo($value, $told[2]);
        $amount = str_contains($told[5], ',') ? Said::amount($told[5], ',') : null;
        if ($booked === null) return Said::refused('booked_on', 'not_a_day');
        if ($amount === null) return Said::refused('amount', 'not_an_amount');

        [$theirs, $bank] = [...explode('//', $told[8], 2), ''];
        ['about' => $told86, 'side' => $side, 'reference' => $named] = $this->details((string) $about);

        return [
            'what' => Said::ENTRY,
            // `EC` و`ED` متوقّعتان ولم تقعا بعد
            'state' => $told[3][0] === 'E' ? 'pending' : 'booked', 'booked_on' => $booked, 'value_on' => $value,
            'amount' => in_array($told[3], ['D', 'RC', 'ED'], true) ? Said::minus($amount) : $amount, 'currency' => $currency,
            'kind' => self::KINDS[$told[7]] ?? ($told[6] === 'S' ? 'transfer' : 'unknown'),
            'number' => Said::reference($bank), 'reference' => $named ?? Said::reference($theirs), 'about' => Said::about([$second, $told86]), 'other_side' => $side,
            'fee' => null, 'original_amount' => null, 'original_currency' => null, 'rate' => null,
            'is_reversal' => $told[3][0] === 'R', 'instead_of' => null, 'takes_back' => false, 'parts' => [], 'parts_fit' => null,
        ];
    }

    /**
     * ما يكتبه بنكٌ عن حركة: أسطرٌ حرّة، أو أجزاءٌ مرقّمة (`?20…`)، أو كلماتٌ بين شرطتين (`/REMI/…`).
     *
     * @return array{about: ?string, side: ?string, reference: ?string}
     */
    private function details(string $said): array
    {
        $whole = str_replace("\n", '', $said);

        if (preg_match('/^\d{3}\?|^\?\d{2}/', $whole) === 1) {
            preg_match_all('/\?(\d{2})([^?]*)/', $whole, $parts, PREG_SET_ORDER);
            [$words, $side] = ['', []];
            foreach ($parts as [, $number, $text]) {
                if (in_array($number, ['31', '32', '33'], true)) $side[$number] = $text;
                elseif ($number === '00' || ($number >= '20' && $number <= '29') || ($number >= '60' && $number <= '63')) $words .= $text;
            }
            $name = trim(($side['32'] ?? '') . ($side['33'] ?? ''));

            return [
                'about' => Said::about([$words, $name]), 'side' => ($side['31'] ?? '') ?: ($name ?: null),
                'reference' => preg_match('/EREF\+(.+?)(?:(?:KREF|MREF|CRED|DEBT|SVWZ|ABWA|IBAN|BIC)\+|$)/', $words, $named) === 1 ? Said::reference($named[1]) : null,
            ];
        }

        return [
            'about' => Said::about([str_replace("\n", ' ', $said)]),
            'side' => preg_match('#/(?:IBAN|ACCW|NAME)/([^/]+)#', $whole, $named) === 1 ? trim($named[1]) : null,
            'reference' => preg_match('#/EREF/([^/]+)#', $whole, $named) === 1 ? Said::reference($named[1]) : null,
        ];
    }

    /** السنةُ برقمين. ولا كشفَ من هذه أقدمُ من الصيغة */
    private static function day(string $digits): ?string
    {
        return Said::day(((int) substr($digits, 0, 2) >= 80 ? '19' : '20') . $digits);
    }

    /** شهرٌ ويومٌ في السنة التي تجعلهما بجانب الآخر: قيمةُ 2 يناير تُقيَّد في 30 ديسمبر من السنة التي قبلها */
    private static function dayNextTo(string $day, string $monthAndDay): ?string
    {
        $near = null;
        foreach ([0, -1, 1] as $years) {
            $tried = Said::day(((int) substr($day, 0, 4) + $years) . $monthAndDay);
            if ($tried === null) continue;
            $apart = (int) (new DateTimeImmutable($day))->diff(new DateTimeImmutable($tried))->days;
            if ($near === null || $apart < $near[0]) $near = [$apart, $tried];
        }

        return $near[1] ?? null;
    }
}
