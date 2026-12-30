<?php

namespace App\Http\Middleware;

use App\Support\Security\Scanning\FileScans;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Http/Middleware/ScanUploads.php
 *
 * كلُّ ملفٍّ في الطلب يُفحص قبل أن يقرأه متحكّم. بعد المصادقة، فلا يشغل غريبٌ الفاحصَ، وبعد جمع الملف المقطَّع.
 */
class ScanUploads
{
    /** قطعةٌ من ملفٍّ لا يُقال فيها شيء: يُفحص الملفُّ حين يُجمع */
    private const PARTS = ['upload.chunk', 'mobile.files.upload_chunk'];

    public function handle(Request $request, Closure $next)
    {
        if (FileScans::on() && ! $request->routeIs(...self::PARTS)) {
            foreach (Arr::dot($request->allFiles()) as $field => $file) FileScans::atTheDoor($file, (string) $field);
        }

        return $next($request);
    }
}
