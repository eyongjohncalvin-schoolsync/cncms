import { apiClient } from './client';
import type { CustomerBillCancellationsApi, RequestBillCancellationPayload } from '../types/api';

/**
 * GET /api/v1/customers/{uuid}/bill-cancellations — a customer's bill
 * cancellations and the open months that can be cancelled
 * (App\Http\Controllers\Api\BillCancellationController). Online only.
 */
export async function fetchBillCancellations(customerUuid: string): Promise<CustomerBillCancellationsApi> {
    const { data } = await apiClient.get<{ data: CustomerBillCancellationsApi }>(`/customers/${customerUuid}/bill-cancellations`);

    return data.data;
}

/**
 * POST /api/v1/customers/{uuid}/bill-cancellations — ask to cancel a bill
 * sent by mistake (owner, 2026-12-06): the whole bill of some months, or part
 * of one month. Someone else approves it from their inbox. Online only,
 * never queued.
 */
export async function requestBillCancellation(
    customerUuid: string,
    payload: RequestBillCancellationPayload,
): Promise<{ message: string; data: CustomerBillCancellationsApi }> {
    const { data } = await apiClient.post<{ message: string; data: CustomerBillCancellationsApi }>(`/customers/${customerUuid}/bill-cancellations`, payload);

    return data;
}
