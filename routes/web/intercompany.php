<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — اتفاقاتُ الشركات بينها
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن في موضعه. البابُ `App\Support\Group\Arrangements`.
*/

use App\Http\Controllers\Web\IntercompanyController;
use Illuminate\Support\Facades\Route;

    Route::prefix('intercompany')->name('intercompany.')->group(function () {
        Route::get('/', [IntercompanyController::class, 'index'])->name('index');
        Route::post('/', [IntercompanyController::class, 'store'])->middleware('throttle:30,1,groups')->name('store');
        Route::post('contacts', [IntercompanyController::class, 'contact'])->middleware('throttle:60,1,groups')->name('contact');
        Route::post('{id}', [IntercompanyController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('act');
    });
