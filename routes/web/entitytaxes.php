<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — ضرائبُ الكيانات كما كُتبت
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن في موضعه. البابُ `App\Support\Law\Tax\TaxDesk`.
*/

use App\Http\Controllers\Web\EntityTaxController;
use Illuminate\Support\Facades\Route;

    Route::prefix('entity-taxes')->name('entitytaxes.')->group(function () {
        Route::get('/', [EntityTaxController::class, 'index'])->name('index');
        Route::post('{id}', [EntityTaxController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('act');
    });
