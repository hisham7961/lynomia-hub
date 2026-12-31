<?php

namespace App\Support\Platform\Modules;

use Illuminate\Support\Carbon;

/** صفٌّ في شكل: يُسأل بالدور لا بالعمود، ويجيب null لما حُجب عن القارئ أو لم يُملأ */
class FaceRow
{
    private array $used = [];

    public function __construct(public string $module, public array $def, public $row, private array $fields,
        private array $roles, private array $labels, private ?array $st, private array $columns)
    {
        $this->used[$def['display'] ?? ''] = 1;
        if ($st) $this->used[$st['key']] = 1;
    }

    private function field(string $role): ?array
    {
        $k = $this->roles[$role] ?? null;

        return $k ? ($this->fields[$k] ?? null) : null;
    }

    /** القيمةُ الخام — والسرُّ لا يُعاد أبداً */
    public function raw(string $role, bool $mark = true)
    {
        if (! ($f = $this->field($role)) || $f['type'] === 'sec') return null;
        if ($mark) $this->used[$f['key']] = 1;
        $v = $this->row->{$f['col']} ?? null;

        return $v === '' || $v === [] ? null : $v;
    }

    public function text(string $role): ?string
    {
        $v = $this->raw($role);
        if ($v === null) return null;
        $f = $this->field($role);

        return match (true) {
            $f['type'] === 'ref' && ! empty($f['multi']) => collect(is_array($v) ? $v : (json_decode($v, true) ?: []))->map(fn ($i) => $this->labels[$f['key']][$i] ?? null)->filter()->implode('، '),
            $f['type'] === 'ref' => (string) ($this->labels[$f['key']][$v] ?? '—'),
            $f['type'] === 'bool' => $v ? 'نعم' : 'لا',
            $f['type'] === 'num' => is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 3), '0'), '.') : (string) $v,
            in_array($f['type'], ['date', 'dt'], true) => substr((string) $v, 0, 10),
            is_array($v) => implode('، ', $v),
            default => (string) $v,
        };
    }

    /** أحُجب عن القارئ حقلُ هذا الدور؟ (`status` لحالة السجلّ) */
    public function blind(string $role): bool
    {
        $k = $role === 'status' ? (hub_status_field($this->module)['key'] ?? null) : (Face::MAP[$this->module][1][$role] ?? null);

        return $k !== null && ! isset($this->fields[$k]);
    }

    /** ما يُقال حيث لا قيمة: «بلا موعد» لما لم يُملأ، و«محجوب عن دورك» لما حُجب */
    public function nil(string $role, string $say): string { return $this->blind($role) ? FieldMask::TEXT : $say; }

    public function label(string $role): string { return (string) ($this->field($role)['label'] ?? ''); }

    public function num(string $role): ?float { $v = $this->raw($role); return is_numeric($v) ? (float) $v : null; }

    public function money(string $role = 'amt'): ?string
    {
        $v = $this->num($role);

        return $v === null ? null : \App\Support\Finance\Currency::format($v, $this->row->{$this->fields['currency']['col'] ?? 'currency'} ?? setting('app.currency', 'د.ك'));
    }

    public function cur(): string
    {
        // والعملةُ المحجوبةُ لا يُكتب موضعَها عملةُ النظام: قد يكون المبلغُ بغيرها
        if (! isset($this->fields['currency']) && FieldMask::hidden($this->module, 'currency')) return 'العملة محجوبة';
        $c = isset($this->fields['currency']) ? ($this->row->{$this->fields['currency']['col']} ?? null) : null;
        if ($c) $this->used['currency'] = 1;

        return (string) ($c ?: setting('app.currency', 'د.ك'));
    }

    public function date(string $role, bool $mark = true): ?Carbon
    {
        $v = $this->raw($role, $mark);
        try { return $v ? Carbon::parse($v) : null; } catch (\Throwable) { return null; }
    }

    /** الأيامُ حتى التاريخ: سالبٌ لما مضى */
    public function days(string $role): ?int
    {
        return ($d = $this->date($role)) ? (int) round(now()->startOfDay()->diffInDays($d->copy()->startOfDay(), false)) : null;
    }

    public function left(string $role): ?string
    {
        $n = $this->days($role);

        return $n === null ? null : ($n === 0 ? 'اليوم' : ($n > 0 ? "بعد {$n} يوم" : 'منذ ' . -$n . ' يوم'));
    }

    /** ما مضى من المدة نسبةً: null إن غاب طرفٌ منها */
    public function elapsed(string $a = 'from', string $b = 'to'): ?int
    {
        [$x, $y] = [$this->date($a, false), $this->date($b, false)];
        if (! $x || ! $y || $y <= $x) return null;

        return (int) max(0, min(100, $x->diffInDays(now(), false) / $x->diffInDays($y) * 100));
    }

    public function name(): string
    {
        $k = $this->def['display'] ?? '';
        $f = $this->fields[$k] ?? null;
        if (! $f) return 'سجل';
        $v = $this->row->{$f['col']} ?? null;
        if ($v === null || $v === '') return 'بلا اسم';

        return $f['type'] === 'date' ? substr((string) $v, 0, 10) : (string) $v;
    }

    public function initials(?string $s = null): string
    {
        $w = array_values(array_filter(preg_split('/[\s\-_.]+/u', trim(preg_replace('/[^\p{L}\p{N}\s\-_.]+/u', ' ', (string) ($s ?? $this->name()))))));

        return mb_substr($w[0] ?? '؟', 0, 1) . (isset($w[1]) ? ' ' . mb_substr(preg_replace('/^ال/u', '', $w[1]), 0, 1) : '');
    }

    public function status(): ?string { $v = $this->st ? ($this->row->{$this->st['col']} ?? null) : null; return $v === '' ? null : $v; }

    public function stages(): array { return array_values((array) ($this->st['options'] ?? [])); }

    public function hue(): string { return StatusHue::of($this->status()); }

    /** لونُ قيمةٍ: من ترتيبها في خياراتها إن كان لها خيارات، وإلا من اسمها */
    public function tone(string $role): string
    {
        $v = $this->text($role);
        $i = array_search($v, (array) ($this->field($role)['options'] ?? []), true);

        return $i === false ? Face::hue($v) : Face::HUES[$i % count(Face::HUES)];
    }

    public function off(): bool { return hub_tone((string) $this->status()) === 'bad'; }

    public function done(): bool { return hub_tone((string) $this->status()) === 'ok'; }

    public function url(): string { return route('m.show', [$this->module, $this->row->id]); }

    /** أعمدةُ الجدول التي لم يرسمها الشكل ولها قيمة — تُطبع سطراً صغيراً كي لا يضيع شيء */
    public function rest(): array
    {
        return array_values(array_filter($this->columns, fn ($f) => ! isset($this->used[$f['key']])
            && ! in_array($this->row->{$f['col']} ?? null, [null, '', []], true)));
    }

    /** الموظفُ الرقميُّ الذي بيده السجلّ، حيث لا مسؤولَ من البشر */
    public function digital(): ?string { return $this->labels['_digital'][$this->row->assignee_deployment_id ?? ''] ?? null; }

    public function labels(): array { return $this->labels; }
}
