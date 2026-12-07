<?php

declare(strict_types=1);

use App\Http\Controllers\BillCancellationController;
use Illuminate\Support\Facades\Route;

// Cancelling a customer's bill sent by mistake (owner, 2026-12-06).
Route::get('bill-cancellations', [BillCancellationController::class, 'index'])->name('bill-cancellations.index');
Route::post('customers/{customer}/bill-cancellations', [BillCancellationController::class, 'store'])->name('bill-cancellations.store');
Route::post('bill-cancellations/{billCancellation}/approve', [BillCancellationController::class, 'approve'])->name('bill-cancellations.approve');
Route::post('bill-cancellations/{billCancellation}/reject', [BillCancellationController::class, 'reject'])->name('bill-cancellations.reject');
