<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BillCancellationController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\FreeMonthGrantController;
use App\Http\Controllers\Api\MissingPhoneController;
use Illuminate\Support\Facades\Route;

// Registered ahead of the apiResource below so the literal
// 'eligible-for-disconnection' segment isn't swallowed by the
// apiResource's 'customers/{customer}' show route (which would otherwise
// try to route-model-bind a Customer with uuid
// "eligible-for-disconnection" and 404). Mirrors
// DisconnectionsController::eligibilityIndex()'s web `?eligible=1` tab —
// see CustomerController::eligibleForDisconnection()'s doc comment.
Route::get('customers/eligible-for-disconnection', [CustomerController::class, 'eligibleForDisconnection']);

// The add-customer screen's "Installation & first payment" section
// (installation phase 2) — offers and the live preview. Literal segments,
// so registered ahead of the apiResource like the route above.
Route::get('customers/installation-options', [CustomerController::class, 'installationOptions']);
// Active customers with no usable WhatsApp number (owner, 2026-11-28).
Route::get('customers/missing-phone', [MissingPhoneController::class, 'index']);
Route::post('customers/installation-preview', [CustomerController::class, 'installationPreview']);

// Named with an 'api.' prefix so these don't collide with the web
// panel's identically-shaped route names — see routes/web/customers.php.
Route::apiResource('customers', CustomerController::class)->names('api.customers');
Route::patch('customers/{customer}/disconnect', [CustomerController::class, 'disconnect']);
Route::patch('customers/{customer}/suspend', [CustomerController::class, 'suspend']);
Route::patch('customers/{customer}/reconnect', [CustomerController::class, 'reconnect']);
// Free months: the list, and cancelling months given by mistake (owner, 2026-11-28).
Route::get('customers/{customer}/free-months', [FreeMonthGrantController::class, 'index']);
Route::post('free-months/{freeMonthGrant}/cancel', [FreeMonthGrantController::class, 'cancel']);
// Bill cancellations (owner, 2026-12-07): the list and the request; decided from the inbox.
Route::get('customers/{customer}/bill-cancellations', [BillCancellationController::class, 'index']);
Route::post('customers/{customer}/bill-cancellations', [BillCancellationController::class, 'store']);
