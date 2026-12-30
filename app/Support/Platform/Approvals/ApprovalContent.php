<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\Attachment;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Approvals/ApprovalDigest.php وSupport/CanonicalJson.php
 *
 * **بصمةُ ما يُعتمد.** تُختم عند التقديم، ويعود بها الحاسمُ مع قراره، فلا يُحسم غيرُ ما قرأه.
 * وهي اثنتان: بصمةُ المحتوى ومرفقاتِه (فاتورةٌ بدل فاتورةٍ محتوىً آخر)، وبصمةُ ما تعرضه صفحةُ الطلب كلُّها،
 * وفيها نسخةُ السجل الذي سيتغيّر.
 *
 * والمخزونةُ لا تخرج من الخادم: من عرف المحتوى إلا حقلاً محجوباً عنه يجرّب قيمَه حتى تطابقها. وما يُرسل `sent`.
 */
final class ApprovalContent
{
    /** ما يُعدّ محتوى. من يُسند إليه الطلبُ وسلسلتُه وحالتُه ليست منه: نقلُه لمعتمِدٍ آخر لا يغيّر ما يُعتمد */
    public const COLUMNS = ['title', 'type', 'amount', 'currency', 'reason', 'details', 'att_id', 'due',
        'project_id', 'app_id', 'company_id', 'custom', 'mod', 'record_id', 'op', 'payload', 'meta'];

    /** @return array<string,mixed> */
    public static function of(Approval $a): array
    {
        $out = [];
        foreach (['title', 'type', 'currency', 'reason', 'details', 'att_id', 'project_id', 'app_id', 'company_id', 'mod', 'record_id', 'op'] as $c) {
            $v = $a->getAttribute($c);
            $out[$c] = $v === null || $v === '' ? null : (string) $v;      // والفراغُ والغيابُ واحد
        }
        $out['amount'] = $a->amount === null ? null : (string) $a->amount;   // بمنازل العمود: 1500 و1500.000 سواء
        $out['due'] = $a->due?->format('Y-m-d');
        $out['custom'] = self::asStored($a->custom) ?: null;
        $out['payload'] = self::asStored($a->payload);
        $out['ver'] = data_get($a->meta, 'ver');
        $out['files'] = self::files($a);

        return $out;
    }

    /** مرفقاتُ الطلب: معرّفُ كلٍّ وبصمةُ ملفِّه @return list<array{string,string}> */
    private static function files(Approval $a): array
    {
        if ($a->getKey() === null) return [];

        return Attachment::query()->where('module', 'approvals')->where('record_id', (string) $a->getKey())->orderBy('id')
            ->get(['id', 'checksum'])->map(fn (Attachment $f) => [(string) $f->id, (string) $f->checksum])->all();
    }

    /** بصمةُ المحتوى ومرفقاتِه — ما يُختم على الطلب، ولا يُرسل */
    public static function digest(Approval $a): string
    {
        return self::hash(self::of($a));
    }

    /** بصمةُ ما تعرضه صفحةُ الطلب: المحتوى ومرفقاتُه ونسخةُ السجل الهدف — كما تُرسل */
    public static function shown(Approval $a, ?Model $target = null): string
    {
        return self::sent(self::hash(['content' => self::of($a), 'target' => ($target ?? self::target($a))?->getAttribute('version')]));
    }

    /** البصمةُ كما تُرسل وتعود مع القرار: بمفتاح الخادم، فلا يُجرَّب عليها شيء */
    public static function sent(string $digest): string
    {
        return hash_hmac('sha256', 'approval.seen|' . $digest, (string) config('app.key'));
    }

    /** أهذه بصمةُ الطلب كما هو الآن؟ — تُقبل أيٌّ من البصمتين: كلٌّ تقول ما عُرض في موضعها */
    public static function matches(Approval $a, string $seen): bool
    {
        return hash_equals(self::sent(self::digest($a)), $seen) || hash_equals(self::shown($a), $seen);
    }

    /** السجلُّ الذي تقع عليه العملية — وإن كان في السلة */
    public static function target(Approval $a): ?Model
    {
        $def = $a->mod && $a->record_id ? hub_mod((string) $a->mod) : null;
        $class = $def ? '\\App\\Models\\' . $def['model'] : null;

        return $class && class_exists($class) ? $class::withTrashed()->find($a->record_id) : null;
    }

    /** نصٌّ قانونيٌّ واحدٌ للمحتوى الواحد: مفاتيحُ الكائن مرتَّبة (MySQL 8 يعيد ترتيبها عند التخزين) والقائمةُ على ترتيبها */
    public static function hash(array $content): string
    {
        return hash('sha256', json_encode(self::sorted($content),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private static function sorted(mixed $v): mixed
    {
        if (! is_array($v)) return $v;
        if (! array_is_list($v)) ksort($v, SORT_STRING);

        return array_map(self::sorted(...), $v);
    }

    /** القيمةُ كما تعود من عمود JSON — فبصمةُ التقديم هي بصمةُ القراءة على المحرّكين */
    private static function asStored(mixed $v): mixed
    {
        return $v === null ? null : json_decode((string) json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }
}
