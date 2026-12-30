<?php

use App\Http\Controllers\Web\ConnectFilesController;
use Illuminate\Support\Facades\Route;

/*
 * كشوفُ البنوك والجداولُ التي يحضرها شخصٌ إلى مصدر. الحارسُ `Keepers` (المفتاحُ `connect` على وحدة `apis`)، والأسطرُ لمن يقوله
 * `WhoSees`. والعدّادُ باسمه: قطعُ الرفع لا تأخذ من نصيبه.
 *
 * الأصل: premier-dash bcbd06372 backend/routes/api.php (enterprise/companies/{entity}/files)
 */
Route::controller(ConnectFilesController::class)->prefix('sources/files')->name('sources.files.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('template', 'template')->middleware('throttle:60,1,source-files-template')->name('template');
    Route::post('/', 'bring')->middleware('throttle:30,1,source-files-bring')->name('bring');
    Route::post('sources', 'openSource')->middleware('throttle:20,1,source-files')->name('sources.open');
    Route::delete('shapes/{shape}', 'endShape')->whereNumber('shape')->middleware('throttle:60,1,source-files')->name('shapes.end');
    Route::get('{file}', 'show')->whereNumber('file')->name('show');
    Route::delete('{file}', 'destroy')->whereNumber('file')->middleware('throttle:60,1,source-files')->name('destroy');
    foreach (['look', 'shape', 'take', 'undo'] as $act) Route::post('{file}/' . $act, $act)->whereNumber('file')->middleware('throttle:60,1,source-files')->name($act);
});
