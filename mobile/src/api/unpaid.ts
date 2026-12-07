import { apiClient } from './client';
import type { PaymentReminderResponse, UnpaidCustomersResponse } from '../types/api';

/**
 * GET /api/v1/payments/unpaid — "Not paid yet" (owner, 2026-11-28): who has
 * not paid a month's bill, live, before the next manuscript
 * (App\Http\Controllers\Api\UnpaidCustomersController). A zone-limited role
 * gets only its own zones. Online only — computed on the server each call.
 */
export async function fetchUnpaidCustomers(month?: string): Promise<UnpaidCustomersResponse> {
    const { data } = await apiClient.get<UnpaidCustomersResponse>('/payments/unpaid', { params: month ? { month } : undefined });

    return data;
}

/**
 * POST /api/v1/payments/unpaid/{uuid}/remind — records the payment reminder
 * the phone has just opened in WhatsApp (owner, 2026-12-07). The server
 * rebuilds the message itself; 422 when the customer owes nothing now.
 */
export async function recordPaymentReminder(customerUuid: string): Promise<PaymentReminderResponse> {
    const { data } = await apiClient.post<PaymentReminderResponse>(`/payments/unpaid/${customerUuid}/remind`);

    return data;
}
