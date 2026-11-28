import { apiClient } from './client';
import type { CancelFreeMonthsResponse, FreeMonthGrantApi } from '../types/api';

/**
 * GET /api/v1/customers/{uuid}/free-months — every free-month request of a
 * customer with what the caller may do on each
 * (App\Http\Controllers\Api\FreeMonthGrantController::index()). Online only.
 */
export async function fetchFreeMonths(customerUuid: string): Promise<FreeMonthGrantApi[]> {
    const { data } = await apiClient.get<{ data: FreeMonthGrantApi[] }>(`/customers/${customerUuid}/free-months`);

    return data.data;
}

/**
 * POST /api/v1/free-months/{uuid}/cancel — free months given by mistake
 * (owner, 2026-11-28): nothing free from the current month on, the bill
 * comes back. Same service and policy as the web. Online only, never queued.
 */
export async function cancelFreeMonths(grantUuid: string, reason: string): Promise<CancelFreeMonthsResponse> {
    const { data } = await apiClient.post<CancelFreeMonthsResponse>(`/free-months/${grantUuid}/cancel`, { reason });

    return data;
}
