<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Customer;
use App\Models\PaymentReceipt;
use Illuminate\Support\Facades\URL;

/**
 * Builds the signed, public, unauthenticated URL to a receipt's PDF — the
 * link that goes into a WhatsApp message (Wave 3 of
 * docs/plans/payment-receipts-and-whatsapp.md) and that the mobile app opens
 * in the device browser (Wave 2), neither of which can present a session
 * cookie or a Sanctum token.
 *
 * TENANT RESOLUTION — the route (payment-receipts/{receiptUuid}/pdf/shared)
 * lives OUTSIDE the ['auth', 'tenant.web'] group, so ResolveTenantWeb never
 * runs and there is no authenticated user to resolve a tenant from. The
 * tenant key is therefore carried IN the signed URL as the `tenant` query
 * param and re-initialised by PaymentReceiptController::sharedPdf(). Because
 * `tenant` is part of the signed payload, Laravel's `signed` middleware
 * rejects any request that tampers with it (or with the receipt uuid, or the
 * expiry) — the signature covers the whole URL.
 *
 * ~7-day expiry: long enough for a customer to open a WhatsApp link days
 * after it was sent, short enough that a leaked link doesn't live forever.
 * A voided receipt's link stops resolving regardless of expiry (the
 * controller 404s a void receipt).
 */
final class PaymentReceiptLink
{
    public const int EXPIRY_DAYS = 7;

    /**
     * The link printed as a QR code on every receipt: a public page that
     * says whether this receipt is genuine and still valid (or void).
     * Signed but NEVER expiring — a paper receipt is kept for years — and
     * it reveals nothing beyond what is printed on the receipt itself.
     */
    public static function verify(PaymentReceipt $receipt): string
    {
        return URL::signedRoute('payment-receipts.verify', [
            'receiptUuid' => $receipt->uuid,
            'tenant' => (string) (tenant()?->getTenantKey() ?? ''),
        ]);
    }

    /**
     * The short check link printed as the QR on receipts from cash controls
     * onwards (docs/plans/cash-controls.md): /r/{tenant}/{number}?c={code}.
     * Unsigned on purpose — a phone in the field builds the same link
     * offline, and the security code itself is what proves the receipt
     * genuine (App\Http\Controllers\ReceiptCheckController). Short enough to
     * scan off a 58 mm roll and to type by hand.
     */
    public static function check(PaymentReceipt $receipt): string
    {
        return self::checkFor($receipt->receipt_number, $receipt->security_code);
    }

    public static function checkFor(string $receiptNumber, ?string $securityCode = null): string
    {
        $url = route('receipts.check', [
            'tenant' => (string) (tenant()?->getTenantKey() ?? ''),
            'number' => $receiptNumber,
        ]);

        return $securityCode ? $url.'?c='.$securityCode : $url;
    }

    /**
     * @param  ?string  $format  a PaymentReceiptService::FORMATS value; null = the A6 sheet
     */
    public static function shared(PaymentReceipt $receipt, ?string $format = null): string
    {
        return URL::temporarySignedRoute(
            'payment-receipts.pdf.shared',
            now()->addDays(self::EXPIRY_DAYS),
            array_filter([
                'receiptUuid' => $receipt->uuid,
                'tenant' => (string) (tenant()?->getTenantKey() ?? ''),
                'format' => $format,
            ], fn (?string $value): bool => $value !== null),
        );
    }

    /** A bill link stays open through the month it is for and a while after. */
    public const int BILL_EXPIRY_DAYS = 45;

    /**
     * Signed, public link to $customer's bill for $period — the same PDF
     * staff print — sent inside the WhatsApp bill message.
     */
    public static function bill(Customer $customer, string $period): string
    {
        return URL::temporarySignedRoute(
            'customers.bill.shared',
            now()->addDays(self::BILL_EXPIRY_DAYS),
            [
                'customerUuid' => $customer->uuid,
                'tenant' => (string) (tenant()?->getTenantKey() ?? ''),
                'period' => $period,
            ],
        );
    }

    /**
     * Signed, public, ~7-day link to a customer's statement of account for
     * $from..$to — what the mobile app opens in the device browser.
     */
    public static function statement(Customer $customer, string $from, string $to): string
    {
        return URL::temporarySignedRoute(
            'customers.statement.shared',
            now()->addDays(self::EXPIRY_DAYS),
            [
                'customerUuid' => $customer->uuid,
                'tenant' => (string) (tenant()?->getTenantKey() ?? ''),
                'from' => $from,
                'to' => $to,
            ],
        );
    }
}
