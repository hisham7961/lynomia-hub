<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — صفحاتُ المستشار من خارج المنشأة
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php. لا يبلغها غيرُ حساب مستشار، ولا يبلغ هو غيرَها (`PortalGuard`).
| كلُّ قراءةٍ فيها من `App\Support\Law\Advisers\AdviserRoom`.
*/

use App\Http\Controllers\Web\AdviserController;
use Illuminate\Support\Facades\Route;

    Route::prefix('adviser')->name('adviser.')->group(function () {
        Route::get('/', [AdviserController::class, 'home'])->name('home');
        Route::get('{id}', [AdviserController::class, 'show'])->whereUuid('id')->name('show');
        Route::get('{id}/papers/{share}', [AdviserController::class, 'read'])->whereUuid(['id', 'share'])->middleware('throttle:60,1,adviser')->name('paper');
        Route::get('{id}/papers/{share}/download', [AdviserController::class, 'download'])->whereUuid(['id', 'share'])->middleware('throttle:60,1,adviser')->name('download');
        Route::post('{id}/questions/{question}', [AdviserController::class, 'answer'])->whereUuid(['id', 'question'])->middleware('throttle:30,1,adviser-write')->name('answer');
        Route::post('{id}/opinion', [AdviserController::class, 'opinion'])->whereUuid('id')->middleware('throttle:10,1,adviser-write')->name('opinion');
    });
