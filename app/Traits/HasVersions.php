<?php

namespace App\Traits;

use App\Models\RecordVersion;
use App\Support\Platform\Modules\VersionRestore;
use Illuminate\Support\Facades\Auth;

/** إصدارات السجلات: رقم يتصاعد تلقائياً + لقطة كاملة لكل حفظ، تُستعاد عبر {@see VersionRestore} */
trait HasVersions
{
    protected static function bootHasVersions(): void
    {
        // v2.118: كانت arrow fn تُرجع قيمة التعيين (1) — وأحداث creating «موقِفة»:
        // أول ردٍّ غير null يقطع السلسلة، فكل مستمع creating يُسجَّل بعد هذا الـtrait
        // كان يُخرَس بصمت. مغلقة ببدنٍ صريح تُرجع null فلا توقف أحداً بعدها.
        static::creating(function ($m) {
            $m->version = $m->version ?? 1;
        });

        // نزيد الرقم فقط عند تغيّر فعلي — الحفظ بلا تغيير لا ينشئ نسخة جديدة
        static::updating(function ($m) {
            if ($m->isDirty()) {
                VersionRestore::complete($m);
                $m->version = ((int) $m->version) + 1;
            }
        });

        static::saved(function ($m) {
            $version = (int) ($m->version ?? 1);

            // حارس ضد التكرار: الحفظ بلا تغيير يُطلق saved دون زيادة الرقم
            $exists = RecordVersion::where('module', static::MODULE)
                ->where('record_id', $m->getKey())
                ->where('version', $version)
                ->exists();
            if ($exists) {
                return;
            }

            /*
             * **بين الفحص والإدراج نافذة**: كاتبٌ آخر يسبقنا فيها فيقع خرقُ قيد
             * التفرّد `(module, record_id, version)` — و`create()` يرمي، فيسقط
             * **الحفظُ كلُّه** بخطأ ٥٠٠ على مستخدمٍ لم يفعل شيئاً خاطئاً. اللقطةُ
             * سجلٌّ تاريخيّ لا يُكرَّر: من سبق كتبها، ويكفي. `insertOrIgnore`
             * يجعل الإدراج مُحتمِلاً للتزاحم بدل أن يعاقب الخاسر.
             */
            \Illuminate\Support\Facades\DB::table('record_versions')->insertOrIgnore([
                'module'     => static::MODULE,
                'record_id'  => $m->getKey(),
                'version'    => $version,
                'snapshot'   => json_encode(VersionRestore::snapshot($m), JSON_UNESCAPED_UNICODE),
                'changed_by' => Auth::id(),
                'created_at' => now(),
            ]);
        });
    }

    public function versions()
    {
        return RecordVersion::where('module', static::MODULE)
            ->where('record_id', $this->getKey())
            ->orderByDesc('version');
    }
}
