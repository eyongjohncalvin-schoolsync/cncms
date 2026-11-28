import { apiClient } from './client';
import type { MissingPhoneResponse } from '../types/api';

/**
 * GET /api/v1/customers/missing-phone — active customers with no usable
 * WhatsApp number (owner, 2026-11-28; App\Http\Controllers\Api\
 * MissingPhoneController), so agents collect numbers on their rounds. A
 * zone-limited role gets only its own zones. Online only.
 */
export async function fetchMissingPhoneCustomers(): Promise<MissingPhoneResponse> {
    const { data } = await apiClient.get<MissingPhoneResponse>('/customers/missing-phone');

    return data;
}
