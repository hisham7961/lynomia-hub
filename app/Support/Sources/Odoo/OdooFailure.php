<?php

namespace App\Support\Sources\Odoo;

use App\Support\Platform\Redactor;

/**
 * عطلُ قراءةٍ من أودو **بنوعه** — كي لا يصير الرفضُ أو الانقطاعُ «صفراً» عند أيِّ قارئ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/Exceptions/* و Support/OdooErrorDiagnostics.php (مجموعةً في صنفٍ واحد)،
 * وطمسُ الاثنتين وثلاثين خانةً ستّ عشريّة من backend/app/Domain/Support/Redactor.php
 */
final class OdooFailure extends \RuntimeException
{
    public const CONFIG = 'config';                 // بياناتُ الاتصال ناقصةٌ أو مفتاحٌ لا يُفكّ
    public const TRANSPORT = 'transport';           // لا استجابة أو خادمٌ متعثّر — عابر
    public const AUTH = 'auth';
    public const PERMISSION = 'permission';
    public const COMPANY_SCOPE = 'company_scope';   // شركةٌ ليست من شركات مستخدم القراءة
    public const MISSING_MODEL = 'missing_model';   // التطبيقُ غيرُ مثبّت في تلك القاعدة
    public const INVALID_FIELD = 'invalid_field';
    public const NOT_ODOO = 'not_odoo';             // أجاب شيءٌ غيرُ أودو (وسيطٌ أو صفحةُ صيانة)
    public const REJECTED = 'rejected';
    public const FORBIDDEN = 'forbidden_method';    // حارسُ القراءة فقط

    public function __construct(public readonly string $kind, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** يخصّ الاتصالَ كلَّه لا النموذجَ وحده: لا جدوى من سؤال بقيّة النماذج */
    public function stopsTheConnection(): bool
    {
        return in_array($this->kind, [self::CONFIG, self::TRANSPORT, self::AUTH], true);
    }

    /** ما يخصّ الاتصالَ نفسَه لا نموذجاً فيه: يُكتب عطلاً على صفّه */
    public function isOfTheConnection(): bool
    {
        return $this->stopsTheConnection() || $this->kind === self::NOT_ODOO;
    }

    /** خطأُ أودو (كائنُ `error` في الردّ) مصنَّفاً، ورسالتُه منقّاةٌ من القيم ومن مفتاح الاتصال */
    public static function fromReply(array $error, #[\SensitiveParameter] string $key): self
    {
        $data = is_array($error['data'] ?? null) ? $error['data'] : [];

        return self::said((string) ($data['name'] ?? ''), (string) ($data['message'] ?? $error['message'] ?? 'خطأ غير معروف'), $key);
    }

    /**
     * ردُّ JSON-2 حين لا تكون الحالةُ ٢٠٠: جسمُه خطأُ أودو نفسُه (`name` و`message`)، والحالةُ من نوع الخطأ.
     * فـ٥٠٠ بجسمٍ من أودو رفضٌ لا انقطاع، وإعادتُه تعيد الردَّ نفسَه. وأودو يسمّي الخطأَ بصنفه في بايثون
     * (`odoo.exceptions.UserError`)، فما ليس فيه هذا الاسمُ أجاب عنه وسيطٌ لا أودو، ولو كان JSON فيه `message`.
     *
     * ولا يُنقل من الجسم `debug` ولا `arguments` ولا `context`: فيها قيمُ السجلات.
     */
    public static function fromJson2(int $status, mixed $body, #[\SensitiveParameter] string $key): self
    {
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : $body;
        $name = is_array($error) && is_string($error['name'] ?? null) ? $error['name'] : '';
        $raw = preg_match('/^[a-z_]\w*(\.[a-z_]\w*)+$/iD', $name) === 1 && is_string($error['message'] ?? null) ? $error['message'] : null;

        if (in_array($status, [429, 502, 503, 504], true) || $status >= 500 && $raw === null) {
            return new self(self::TRANSPORT, 'خادم أودو متعثّر (HTTP ' . $status . ') — أُوقفت بقيّة النداءات في هذه الدورة');
        }
        if ($status === 401) {
            return new self(self::AUTH, 'رفض أودو المفتاح — تحقق من اسم القاعدة، ومن أن المفتاح لهذه القاعدة ولم ينتهِ');
        }
        if ($raw === null) {
            return new self(self::NOT_ODOO, $status === 404
                ? 'لا يعرف الخادمُ واجهةَ JSON-2 (404) — هي لأودو 19 وما بعده، وجرّب JSON-RPC إن كان أقدم'
                : 'أجاب الرابطُ بلا نتيجة (HTTP ' . $status . ') — تحقق من الرابط واسم القاعدة');
        }
        $said = self::said($name, $raw, $key);

        return $status === 403 && $said->kind === self::REJECTED ? new self(self::PERMISSION, $said->getMessage()) : $said;
    }

    private static function said(string $name, string $raw, #[\SensitiveParameter] string $key): self
    {
        // «AccessDenied» عند أودو رفضُ المفتاح أو المستخدم، و«AccessError» نقصُ صلاحيةٍ على نموذج
        if (str_ends_with($name, 'AccessDenied')) {
            return new self(self::AUTH, 'رفض أودو المستخدمَ أو المفتاح — ربما أُبطل المفتاحُ أو انتهى');
        }
        $kind = match (true) {
            preg_match('/unauthorized or invalid compan|allowed_company_ids/i', $raw) === 1 => self::COMPANY_SCOPE,
            preg_match('/access ?(denied|error)|not allowed to access/i', $raw) === 1, str_contains($name, 'AccessError') => self::PERMISSION,
            preg_match('/(^|: )(the )?(object|model)\b.*(doesn.t|does not) exist/i', $raw) === 1, $name === 'builtins.KeyError' && preg_match("/^'[a-z_.]+'$/", trim($raw)) === 1 => self::MISSING_MODEL,
            preg_match('/^invalid field/i', trim($raw)) === 1 => self::INVALID_FIELD,
            default => self::REJECTED,
        };

        return new self($kind, 'أودو رفض الطلب: ' . self::sanitise($raw, $key));
    }

    /** نصٌّ من الخادم بلا مفتاح الاتصال: خادمٌ يردّد ما أُرسل إليه يكتبه في سجلّ الاستيراد ويعرضه على من لا يملك الاتصال */
    public static function withoutKey(string $text, #[\SensitiveParameter] string $key): string
    {
        $key = trim($key);
        // ومفتاحٌ من ثلاث خاناتٍ لا يولّده أودو، وطمسُه يطمس الكلامَ نفسَه
        if (strlen($key) > 3) $text = str_ireplace([$key, rawurlencode($key), e($key), substr((string) json_encode($key), 1, -1)], Redactor::MASK, $text);

        return (string) preg_replace('/[a-f0-9]{32,}/i', Redactor::MASK, $text);
    }

    /** السطرُ الأول وحده، ولا يبقى بين الاقتباس إلا ما يشبه اسمَ حقلٍ أو نموذج: القيمُ بياناتُ عمل. والمفتاحُ يُطمس قبل ما قد يقطعه */
    private static function sanitise(string $message, #[\SensitiveParameter] string $key): string
    {
        $message = trim(strtok(self::withoutKey($message, $key), "\n") ?: '');
        $message = (string) preg_replace_callback("/'([^']*)'|\"([^\"]*)\"/", static function (array $m): string {
            $inner = ($m[2] ?? '') !== '' ? $m[2] : $m[1];

            return preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)*$/', $inner) === 1 ? "'{$inner}'" : "'…'";
        }, $message);
        $message = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '…', $message);
        $message = (string) preg_replace('/\+?\d[\d\s\-]{7,}\d/', '…', $message);

        return mb_substr(Redactor::text($message), 0, 300);
    }
}
