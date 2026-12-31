<?php

namespace App\Support\Access;

use App\Models\User;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * **من يدخل هذا الحساب؟** صاحبُه، ومن وضع كلمةَ مروره، ومن كتب بريدَه فيصله رابطُ «نسيت كلمة المرور»، ومن يدخل
 * حسابَ هذين. عليه يبني `TwoPeople`: حسابان يدخلهما شخصٌ واحدٌ ليسا شخصين.
 *
 * ويُكتب هنا وحدَه، عند حفظ الحساب من أيِّ باب. ويزول حين يختار صاحبُه كلمتَه **من داخل حسابه**. أمّا كلمةٌ اختيرت
 * من الرابط فتزيل أثرَ من وضع التي قبلها، ولا تزيل أثرَ من كتب البريدَ الذي وصله الرابط.
 *
 * والبريدُ المكتوبُ عند فتح الحساب ليس منه: من فتح الحسابَ له إعدادُه (`approval.makers_apart`)، ويُسأل عنه دائماً في الاسترداد (`$makers`).
 */
final class AccountHands
{
    /** @var list<string> ما يُقرأ من الحساب للحكم عليه */
    private const READS = ['id', 'name', 'role_id', 'made_by', 'password_set_by', 'email_set_by', 'email_settled_at', 'password_link_by'];

    // ── الكتابة ──

    /** يُنادى عند كلِّ حفظٍ للحساب (`User::booted`) */
    public static function mark(User $u): void
    {
        $by = auth()->id() === null ? null : (string) auth()->id();
        // بلا داخلٍ (الدخولُ يعيد تجزئتَها) لا يتغيّر من يعرفها
        if ($by !== null && $u->isDirty('password') && ! $u->isDirty('password_set_by')) {
            self::write($u, $by === (string) $u->id ? self::chosen($u, inside: true) : ['password_set_by' => $by, 'password_link_by' => null]);
        }
        if ($u->exists && self::moved($u)) self::write($u, ['email_set_by' => $by === (string) $u->id ? null : $by, 'email_settled_at' => null]);
    }

    /**
     * كلمةٌ اختارها صاحبُ الحساب (`User::choosePassword`): من داخله، أو من رابطٍ وصل بريدَه
     *
     * @return array<string, mixed>
     */
    public static function chosen(User $u, bool $inside): array
    {
        return self::kept(['password_set_by' => null, 'password_link_by' => $inside ? null : $u->email_set_by]
            + ($inside && $u->email_set_by !== null ? ['email_settled_at' => now()] : []));
    }

    /** تغيّر العنوانُ نفسُه؟ حرفٌ كبيرٌ أو فراغٌ لا ينقل البريدَ إلى صندوقٍ آخر */
    private static function moved(User $u): bool
    {
        $plain = fn ($mail) => mb_strtolower(trim((string) $mail));

        return $u->isDirty('email') && ! $u->isDirty('email_set_by') && $plain($u->email) !== $plain($u->getOriginal('email'));
    }

    /** @param array<string, mixed> $x */
    private static function write(User $u, array $x): void
    {
        $u->forceFill(self::kept($x));
    }

    /** ما له عمودٌ في القاعدة: يصل الكودُ قبل هجرته */
    private static function kept(array $x): array
    {
        return array_filter($x, fn (string $col) => hub_has_col('users', $col), ARRAY_FILTER_USE_KEY);
    }

    // ── القراءة ──

    /**
     * الحساباتُ ومن يدخلها ومن يدخل حساباتِ هؤلاء. استعلامٌ لكلِّ درجةٍ لا لكلِّ حساب، ومن القاعدة لا من النسخة التي
     * في اليد: قد بدّلها قبل قليل.
     *
     * @param  list<string>  $ids
     * @param  bool  $makers  ومن فتح حساباتهم
     * @return array<string, User>
     */
    public static function people(array $ids, bool $makers = false): array
    {
        [$known, $cols] = [[], array_values(array_filter(self::READS, fn (string $c) => hub_has_col('users', $c)))];
        while (($ask = array_values(array_diff(array_unique($ids), array_keys($known)))) !== []) {
            $known += array_fill_keys($ask, null);
            $ids = [];
            foreach (User::query()->withoutGlobalScope(SoftDeletingScope::class)->with('role:id,is_owner')->findMany($ask, $cols) as $u) {
                $known[(string) $u->id] = $u;
                array_push($ids, ...self::others($u), ...$makers && $u->made_by !== null ? [(string) $u->made_by] : []);
            }
        }

        return array_filter($known);
    }

    /**
     * كلُّ من يدخل هذا الحساب، صاحبُه أوّلُهم
     *
     * @param  array<string, User>  $people  من `people`
     * @param  bool  $makers  ويُعدّ معهم من فتحه، إلا مالكَ النظام: فتح أكثرَ الحسابات فلا يجمع بينها
     * @return list<string>
     */
    public static function of(string $id, array $people, bool $makers = false): array
    {
        $in = [$id];
        for ($i = 0; $i < count($in); $i++) {
            if (($u = $people[$in[$i]] ?? null) === null) continue;
            $by = $makers && $u->made_by !== null && ! ($people[$u->made_by] ?? null)?->role?->is_owner ? [(string) $u->made_by] : [];
            array_push($in, ...array_diff(array_unique([...self::others($u), ...$by]), $in));
        }

        return $in;
    }

    /** من كتب بريدَ هذا الحساب فقد يكون دخله به؟ @return list<string> */
    public static function byMail(User $u): array
    {
        $open = $u->email_settled_at === null ? $u->email_set_by : null;

        return array_values(array_unique(array_diff(array_filter([$u->password_link_by, $open]), [(string) $u->id])));
    }

    /** غيرُ صاحبه ممّن يدخله مباشرةً @return list<string> */
    private static function others(User $u): array
    {
        return array_values(array_unique(array_diff(array_filter([$u->password_set_by, ...self::byMail($u)]), [(string) $u->id])));
    }
}
