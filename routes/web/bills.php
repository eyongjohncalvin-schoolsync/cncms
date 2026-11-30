<?php

declare(strict_types=1);

use App\Http\Controllers\BillBatchController;
use App\Http\Controllers\BlankBillController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Asynchronous (queued) bill generation
|--------------------------------------------------------------------------
|
| Owner's 2026-08-30 ask — see App\Services\BillBatchService. Replaces the
| synchronous GET /manuscripts/bills that rendered every bill inside the web
| request. The batch LIST + status is folded into the Manuscripts index
| props (ManuscriptController::index()'s `billBatches`), so there is no list
| route here — only "start a run" and "download one artifact".
|
| generate/cancel/destroy layer 'throttle:exports' (10/min/user) on top of
| the group-level 'throttle:web'. download does NOT: it only streams a
| PDF/ZIP the queue already rendered, and a run yields one file per zone
| plus bulk + ZIP — clicking through them tripped the 10/min ceiling (429).
|
*/
Route::post('manuscripts/bills/generate', [BillBatchController::class, 'generate'])
    ->name('manuscripts.bills.generate')
    ->middleware('throttle:exports');

// {billBatch} / {billBatchFile} route-model-bind by uuid (#[RouteKey('uuid')]).
Route::get('manuscripts/bills/batches/{billBatch}/files/{billBatchFile}', [BillBatchController::class, 'download'])
    ->name('manuscripts.bills.download');

// Cancel an in-flight run; clear (delete) a run's artifacts to regenerate.
Route::post('manuscripts/bills/batches/{billBatch}/cancel', [BillBatchController::class, 'cancel'])
    ->name('manuscripts.bills.cancel')
    ->middleware('throttle:exports');

Route::delete('manuscripts/bills/batches/{billBatch}', [BillBatchController::class, 'destroy'])
    ->name('manuscripts.bills.destroy')
    ->middleware('throttle:exports');

// Blank bills for customers not yet in the system (owner, 2026-11-30) —
// App\Http\Controllers\BlankBillController. store renders the PDF inline
// (no queue), so it carries the export throttle; {blankBillPrint} binds by uuid.
Route::get('manuscripts/bills/blank', [BlankBillController::class, 'index'])
    ->name('manuscripts.bills.blank.index');

Route::post('manuscripts/bills/blank', [BlankBillController::class, 'store'])
    ->name('manuscripts.bills.blank.store')
    ->middleware('throttle:exports');

Route::get('manuscripts/bills/blank/{blankBillPrint}', [BlankBillController::class, 'show'])
    ->name('manuscripts.bills.blank.show');
