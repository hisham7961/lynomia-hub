<?php

namespace App\Support\Ai\Gateway;

use App\Support\Ai\Ask\AskFailures;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Gateway/Breaker.php
 *
 * بوّابةٌ ساقطة تأخذ من كلِّ سائلٍ مهلتَه كاملةً ليعرف ما عرفه الذي قبله. فبعد أربعة إخفاقات اتصال في 120 ثانية
 * يُرَدّ النداءُ فوراً، وبعد 60 ثانية يمرّ نداءٌ واحد يجرّبها. الأصلُ يقرأ العدّ من الكاش ثم يكتبه، ويمرّ بعد المهلة كلُّ من
 * سأل. وهنا العدُّ تحت قفل صفّه، والتجربةُ حجزٌ مشروط لا يناله إلا واحد.
 *
 * وهو فوق تهدئة المزوّد (`AiRouting`) لا بدلها: تلك لمزوّدٍ ساقطٍ خلف بوّابةٍ تردّ، وهذا للبوّابة نفسها.
 */
final class AiBreaker
{
    public const FAILURES = 4;

    /** بالثواني */
    public const WINDOW = 120;

    public const COOLDOWN = 60;

    /** فعلا التدقيق */
    public const OPENED = 'توقّف الإرسال إلى بوّابة الذكاء';

    public const CLOSED = 'عادت بوّابة الذكاء';

    private const TABLE = 'ai_breakers';

    /**
     * أيمرّ هذا النداء؟ و`trial` لمن حُجزت له التجربة وحدَه، يعيده إلى `heard` أو `release`.
     *
     * @return array{pass: bool, trial: ?string}
     */
    public static function enter(): array
    {
        $row = self::row();
        if ($row === null || $row->opened_at === null) return ['pass' => true, 'trial' => null];
        if (self::nextOf($row)->isFuture()) return ['pass' => false, 'trial' => null];

        $mine = (string) Str::uuid();
        $won = DB::table(self::TABLE)->where('id', $row->id)->where('opened_at', $row->opened_at)
            ->where(fn ($q) => $q->whereNull('trial_at')->orWhere('trial_at', '<=', now()->subSeconds(self::lease())))
            ->update(['trial' => $mine, 'trial_at' => now(), 'updated_at' => now()]) === 1;

        return ['pass' => $won, 'trial' => $won ? $mine : null];
    }

    /** ردّت البوّابة (ولو بخطأ)، أو لم يُتّصل بها، أو لا نعرف. @param array<string, mixed> $res ردُّ `AiChat` */
    public static function answered(array $res): ?bool
    {
        if ($res['ok'] ?? false) return true;
        $status = $res['status'] ?? null;
        // لا رمز: انقطع النقل، أو لم يخرج النداءُ أصلاً لأنّ البوّابة غيرُ مهيّأة أو وجهتَها مرفوضة
        if ($status === null) return ($res['cause'] ?? null) === 'transient' ? false : null;

        // خطأُ البوّابة نفسِها أو من يقف أمامها. وعطلُ مزوّدٍ خلفها يصل بوسمها، فهي حيّة
        return ! ($status >= 500 && ($res['failure'] ?? null) === AskFailures::GATEWAY_FAILURE);
    }

    /**
     * أهي البوّابةُ يقيناً لا المزوّدُ خلفها؟ مهلةُ الجواب لا تقول من أبطأ منهما، فتُحسب على الاثنين كما كانت.
     *
     * @param  array<string, mixed>  $res
     */
    public static function itself(array $res): bool
    {
        return self::answered($res) === false && ! (($res['status'] ?? null) === null && ($res['sent'] ?? true) && ($res['failure'] ?? null) === AskFailures::TIMEOUT);
    }

    /**
     * ما عاد به النداء: `true` ردّت، و`false` لم يُتّصل بها، و`null` لا دليل.
     * والنداءُ وقع ودفترُه ينتظر تسويتَه، فعطلٌ في هذا العدّ يُبلَّغ ولا يُسقطها.
     */
    public static function heard(?bool $answered, ?string $trial = null): void
    {
        if (! self::ready()) return;
        rescue(fn () => match ($answered) {
            true => self::alive(),
            false => self::failed($trial),
            null => self::release($trial),
        });
    }

    /** تجربةٌ حُجزت ولم يخرج نداؤها: تُعاد لمن بعدها */
    public static function release(?string $trial): void
    {
        if ($trial !== null) DB::table(self::TABLE)->where('id', AiGateway::fingerprint())->where('trial', $trial)->update(['trial' => null, 'trial_at' => null]);
    }

    /** متى تُجرَّب ثانيةً؟ و`null`: الإرسالُ غيرُ متوقّف */
    public static function nextAt(): ?CarbonImmutable
    {
        $row = self::row();

        return $row === null || $row->opened_at === null ? null : self::nextOf($row);
    }

    /** لماذا توقّف؟ لمن يدير البوّابة */
    public static function cause(): string
    {
        return 'لم تردّ ' . self::FAILURES . ' مرّات في ' . Counted::of(self::WINDOW, 'second') . '.';
    }

    /** ومتى تعود؟ لمن ينتظر الجواب */
    public static function said(): string
    {
        $row = self::row();
        if ($row === null || $row->opened_at === null) return 'عادت الآن، فأعِد المحاولة.';
        if (self::tried($row) !== null) return 'نجرّبها الآن بنداءٍ واحد، فأعِد المحاولة بعد قليل.';
        $left = (int) ceil(now()->diffInSeconds(self::nextOf($row)));

        return $left > 0 ? 'نجرّبها ثانيةً بعد ' . Counted::of($left, 'second') . '.' : 'أعِد المحاولة الآن.';
    }

    // ── الداخل ──

    /** بصمةُ الإعداد مفتاحُ الصفّ: تغييرُ العنوان أو المفتاح بوّابةٌ أخرى تبدأ سليمة */
    private static function row(): ?object
    {
        return self::ready() ? DB::table(self::TABLE)->where('id', AiGateway::fingerprint())->first() : null;
    }

    private static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    private static function nextOf(object $row): CarbonImmutable
    {
        return self::tried($row) ?? CarbonImmutable::parse($row->opened_at)->addSeconds(self::COOLDOWN);
    }

    /** تجربةٌ جارية؟ ومتى ينتهي حجزُها */
    private static function tried(object $row): ?CarbonImmutable
    {
        $until = $row->trial_at === null ? null : CarbonImmutable::parse($row->trial_at)->addSeconds(self::lease());

        return $until !== null && $until->isFuture() ? $until : null;
    }

    /** حجزُ التجربة لا ينتهي قبل أن تنتهي مهلتُها هي، فلا يجرّب اثنان. وعمليةٌ ماتت لا تحبسه بعدها */
    private static function lease(): int
    {
        $t = AiGateway::timeouts();

        return max(self::COOLDOWN, $t['connect'] + $t['read'] + 5);
    }

    private static function failed(?string $trial): void
    {
        $id = AiGateway::fingerprint();
        if ($trial !== null) {
            DB::table(self::TABLE)->where('id', $id)->where('trial', $trial)->update(['opened_at' => now(), 'trial' => null, 'trial_at' => null, 'updated_at' => now()]);

            return;
        }

        DB::table(self::TABLE)->insertOrIgnore(['id' => $id, 'failed_at' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $opened = DB::transaction(function () use ($id): bool {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            // نداءٌ خرج قبل التوقّف وأخفق بعده لا يمدّ المهلة
            if ($row === null || $row->opened_at !== null) return false;
            $now = now()->getTimestamp();
            $at = array_values(array_filter((array) json_decode((string) $row->failed_at, true), fn ($t) => (int) $t >= $now - self::WINDOW));
            $at[] = $now;
            $open = count($at) >= self::FAILURES;
            DB::table(self::TABLE)->where('id', $id)->update(['failed_at' => json_encode($open ? [] : $at), 'opened_at' => $open ? now() : null,
                'trial' => null, 'trial_at' => null, 'updated_at' => now()]);

            return $open;
        }, 3);
        if ($opened) hub_audit(self::OPENED, null, null, null, ['after' => ['failures' => self::FAILURES, 'window' => self::WINDOW, 'retry_in' => self::COOLDOWN]]);
    }

    private static function alive(): void
    {
        $row = self::row();
        if ($row === null || ($row->opened_at === null && json_decode((string) $row->failed_at, true) === [])) return;

        $q = DB::table(self::TABLE)->where('id', $row->id);
        if ($row->opened_at === null) {
            $q->whereNull('opened_at')->update(['failed_at' => '[]', 'updated_at' => now()]);
        } elseif ($q->where('opened_at', $row->opened_at)->update(['failed_at' => '[]', 'opened_at' => null, 'trial' => null, 'trial_at' => null, 'updated_at' => now()]) === 1) {
            hub_audit(self::CLOSED, null, null, null, ['after' => ['stopped_at' => (string) $row->opened_at]]);
        }
    }
}
