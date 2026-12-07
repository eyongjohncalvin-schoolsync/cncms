<?php

declare(strict_types=1);

use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\PaymentReminderController;
use App\Http\Controllers\PaymentReversalRequestController;
use App\Http\Controllers\UnpaidCustomersController;
use Illuminate\Support\Facades\Route;

Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
// Collectors' requests for the office to reverse a payment (owner, 2026-10-28).
Route::get('payments/reversal-requests', [PaymentReversalRequestController::class, 'index'])->name('payments.reversal-requests');
Route::get('payments/create', [PaymentController::class, 'create'])->name('payments.create');
// "Not paid yet" — who has not paid this month's bill, before the next manuscript (owner, 2026-11-28).
Route::get('payments/unpaid', [UnpaidCustomersController::class, 'index'])->name('payments.unpaid');
// A friendly WhatsApp payment reminder from "Not paid yet" (owner, 2026-12-07).
Route::post('payments/unpaid/{customer}/remind', [PaymentReminderController::class, 'store'])->name('payments.unpaid.remind');
Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
Route::get('payments/{payment}/edit', [PaymentController::class, 'edit'])->name('payments.edit');

// Money writes — refused while a landlord impersonates (E9,
// docs/plans/expenditures-and-spending-controls.md).
Route::middleware('not-impersonating:money')->group(function () {
    Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
    Route::post('payments/bulk', [PaymentController::class, 'storeBulk'])->name('payments.bulk-store');
    Route::post('payments/bulk-verify', [PaymentController::class, 'bulkVerify'])->name('payments.bulk-verify');
    Route::put('payments/{payment}', [PaymentController::class, 'update'])->name('payments.update');
    Route::delete('payments/{payment}', [PaymentController::class, 'destroy'])->name('payments.destroy');
    Route::post('payments/{payment}/verify', [PaymentController::class, 'verify'])->name('payments.verify');
    Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])->name('payments.reverse');
    Route::post('payments/{payment}/not-duplicate', [PaymentController::class, 'clearDuplicate'])->name('payments.not-duplicate');
    Route::post('payments/{payment}/reversal-request', [PaymentReversalRequestController::class, 'store'])->name('payments.reversal-request');
    Route::post('reversal-requests/{reversalRequest}/decline', [PaymentReversalRequestController::class, 'decline'])->name('reversal-requests.decline');
    Route::post('payments/{payment}/receipt', [PaymentController::class, 'uploadReceipt'])->name('payments.receipt');
    Route::post('payments/{payment}/receipt/issue', [PaymentReceiptController::class, 'issue'])->name('payments.receipt.issue');
});

// Business-issued receipt (Wave 2 of payment-receipts-and-whatsapp.md). The
// receipt DATA rides on payments.show's payload; these are just the PDF
// download and the delivery actions. The signed PUBLIC PDF link is
// deliberately elsewhere — routes/web/payment-receipts-public.php, outside
// this auth/tenant.web group.
Route::get('payment-receipts/{receipt}/pdf', [PaymentReceiptController::class, 'downloadPdf'])->name('payment-receipts.pdf');
// Wave 3 — manual "Send via WhatsApp": records the send to sent_log and
// flashes back a wa.me link the browser opens itself. Gated on payments.view
// inside the controller (a staff member sending a receipt they can see).
Route::post('payments/{payment}/receipt/send-whatsapp', [PaymentReceiptController::class, 'sendWhatsapp'])->name('payments.receipt.send-whatsapp');
Route::post('payments/{payment}/receipt/send-email', [PaymentReceiptController::class, 'sendEmail'])->name('payments.receipt.send-email');
