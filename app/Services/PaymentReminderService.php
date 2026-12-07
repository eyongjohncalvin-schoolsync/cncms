<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Support\CameroonPhone;
use App\Support\PaymentReceiptLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Payment reminders from "Not paid yet" (owner, 2026-12-07): a friendly
 * WhatsApp message to a customer who has not paid, or paid only part of, a
 * month's bill — what is left, the "pay before" date, the MoMo number and
 * the office. Sent by hand through a wa.me link (Twilio deferred); each one
 * sent is a `messages` row so the page shows who was reminded, when, by whom.
 */
final class PaymentReminderService
{
    public const string TYPE = 'payment_reminder';

    /**
     * @param  string  $month  the bill month, 'Y-m'
     * @param  string  $owed  what is still owed on that bill
     * @param  string  $paid  what was already paid towards it
     * @param  bool  $hasBill  a bill was generated for $month (so it can be linked)
     */
    public function compose(Customer $customer, string $month, string $owed, string $paid = '0.00', bool $hasBill = true): string
    {
        $company = Company::forBranch($customer->branch_id);
        $monthLabel = Carbon::createFromFormat('!Y-m', $month)->format('F Y');
        $deadline = Company::paymentDeadlineLabel($month);
        $deadlinePassed = Carbon::now()->greaterThan(
            Carbon::createFromFormat('!Y-m', $month)->day(Company::paymentDeadlineDay())->endOfDay()
        );

        $lines = ["Hello {$customer->name}, this is ".($company?->name ?? 'your cable provider').'.'];

        if (bccomp($paid, '0', 2) > 0) {
            $lines[] = 'Thank you for the '.$this->money($paid)." FCFA you paid towards your {$monthLabel} bill.";
            $lines[] = 'A friendly reminder: '.$this->money($owed).' FCFA is still left to pay'
                .($deadlinePassed ? " (it was due on {$deadline})." : ", due by {$deadline}.");
        } else {
            $lines[] = "A friendly reminder that your {$monthLabel} bill of ".$this->money($owed).' FCFA'
                .($deadlinePassed ? " was due on {$deadline}." : " is due by {$deadline}.");
        }

        if ($deadlinePassed) {
            $lines[] = 'Please pay as soon as you can so your service continues without interruption.';
        }

        if ($company?->momo_number) {
            $lines[] = 'Pay by MoMo: '.$company->momo_number.($company->momo_name ? " ({$company->momo_name})" : '');
        }

        $office = collect([$company?->head_office, $company?->location])->filter()->implode(', ');
        $lines[] = ($company?->momo_number ? 'Or pay in cash at our office' : 'You can pay at our office')
            .($office !== '' ? " ({$office})" : '').' and get a receipt.';

        if ($hasBill) {
            $lines[] = 'See your bill: '.PaymentReceiptLink::bill($customer, $month);
        }

        $lines[] = 'If you have already paid, thank you, and please ignore this message.';

        if ($company?->phone) {
            $lines[] = "Questions? Call {$company->phone}.";
        }

        $lines[] = 'Thank you for staying connected!';

        return implode("\n", $lines);
    }

    /** wa.me link pre-filled with $message, or null when the customer has no usable WhatsApp number. */
    public function whatsappLink(Customer $customer, string $message): ?string
    {
        $phone = CameroonPhone::forWhatsapp($customer->phone);

        return $phone !== null ? "https://wa.me/{$phone}?text=".rawurlencode($message) : null;
    }

    public function record(Customer $customer, string $month, string $content, User $sentBy): Message
    {
        return Message::create([
            'customer_id' => $customer->id,
            'content' => $content,
            'channel' => 'whatsapp',
            'status' => 'link_opened',
            'type' => self::TYPE,
            'period' => $month,
            'sent_by' => $sentBy->id,
        ]);
    }

    /**
     * The last reminder about $month's bill per customer.
     *
     * @param  list<int>  $customerIds
     * @return Collection<int, array{at: string, by: string|null}>
     */
    public function lastReminders(array $customerIds, string $month): Collection
    {
        if ($customerIds === []) {
            return collect();
        }

        $messages = Message::query()
            ->where('type', self::TYPE)
            ->where('period', $month)
            ->whereIn('customer_id', $customerIds)
            ->orderBy('created_at')
            ->get(['customer_id', 'sent_by', 'created_at'])
            ->keyBy('customer_id');

        $names = User::query()->whereIn('id', $messages->pluck('sent_by')->filter()->unique()->values())->pluck('name', 'id');

        return $messages->map(fn (Message $message): array => [
            'at' => $message->created_at->toIso8601String(),
            'by' => $names->get($message->sent_by),
        ]);
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 0, '.', ',');
    }
}
