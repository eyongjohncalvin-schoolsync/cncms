import { Head, Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { SelectInput } from '@/components/ui/SelectInput';
import { TextInput } from '@/components/ui/TextInput';
import { Card } from '@/components/ui/Card';
import { StatCard } from '@/components/ui/StatCard';
import { Table, TableHead, TableBody, Th, Td } from '@/components/ui/Table';
import { Pagination } from '@/components/ui/Pagination';
import { EmptyState } from '@/components/ui/EmptyState';
import { LoadingSpinner } from '@/components/ui/LoadingSpinner';
import type { MissingPhoneCustomer, MissingPhoneZoneCount, PaginatedResponse } from '@/types';

interface CustomersMissingPhoneProps {
    filters: { zone_uuid: string | null; search: string | null };
    summary: { missing: number; total: number };
    zoneCounts: MissingPhoneZoneCount[];
    customers: PaginatedResponse<MissingPhoneCustomer>;
    zones: { uuid: string; name: string }[];
    canEdit: boolean;
}

/**
 * "Missing phone number" (owner, 2026-11-28): active customers with no
 * usable WhatsApp number, so agents collect numbers as they visit and more
 * bills go out on WhatsApp instead of paper. A number shown here is on file
 * but not usable (too short, a landline, a typo) — it needs correcting.
 */
export default function CustomersMissingPhone({ filters, summary, zoneCounts, customers, zones, canEdit }: CustomersMissingPhoneProps) {
    const [loading, setLoading] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');

    function visit(changes: Partial<{ zone_uuid: string | null; search: string | null }>) {
        const params = { zone_uuid: filters.zone_uuid, search: filters.search, ...changes };

        router.get(
            '/customers/missing-phone',
            Object.fromEntries(Object.entries(params).filter(([, value]) => value !== null && value !== '')),
            {
                preserveState: true,
                replace: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    }

    function submitSearch(event: FormEvent) {
        event.preventDefault();
        visit({ search: search.trim() || null });
    }

    const withNumber = summary.total - summary.missing;
    const percentReachable = summary.total > 0 ? Math.round((withNumber / summary.total) * 100) : 0;

    return (
        <AppLayout title="Missing Phone Number">
            <Head title="Missing Phone Number" />

            <div className="animate-fade-up mb-6">
                <h1 className="font-display text-2xl font-bold tracking-tight text-slate-900">Customers missing a phone number</h1>
                <p className="mt-1 text-sm text-slate-500">
                    Active customers with no WhatsApp number we can use. Every number collected is one less bill to print — their
                    bills go out from &quot;To send&quot; instead.
                </p>
            </div>

            <div className="animate-fade-up mb-6 grid gap-4 sm:grid-cols-2">
                <StatCard label="Missing a number" value={summary.missing.toLocaleString()} hint={`of ${summary.total.toLocaleString()} active customers`} tone="red" />
                <StatCard
                    label="Reachable on WhatsApp"
                    value={`${percentReachable}%`}
                    hint={`${withNumber.toLocaleString()} customers with a usable number`}
                    tone="green"
                />
            </div>

            {zoneCounts.length > 1 && !filters.zone_uuid && (
                <div className="animate-fade-up mb-4 flex flex-wrap gap-2">
                    {zoneCounts.map((zone) => (
                        <button
                            key={zone.zone_uuid ?? 'none'}
                            type="button"
                            disabled={!zone.zone_uuid}
                            onClick={() => zone.zone_uuid && visit({ zone_uuid: zone.zone_uuid })}
                            className="rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50"
                        >
                            {zone.zone_name}: <span className="font-semibold text-red-700">{zone.missing}</span>
                            <span className="text-slate-400"> / {zone.total}</span>
                        </button>
                    ))}
                </div>
            )}

            <div className="animate-fade-up mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                <div className="flex flex-wrap items-end gap-3">
                    <SelectInput
                        id="zone"
                        label="Zone"
                        value={filters.zone_uuid ?? ''}
                        onChange={(e) => visit({ zone_uuid: e.target.value || null })}
                        className="rounded-lg bg-white"
                    >
                        <option value="">All zones</option>
                        {zones.map((zone) => (
                            <option key={zone.uuid} value={zone.uuid}>
                                {zone.name}
                            </option>
                        ))}
                    </SelectInput>
                    <form onSubmit={submitSearch} className="flex items-end gap-2">
                        <TextInput
                            id="search"
                            label="Search"
                            placeholder="Name, account code or location"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="rounded-lg bg-white"
                        />
                    </form>
                    {loading && <LoadingSpinner className="mb-2 text-slate-400" />}
                </div>
            </div>

            {customers.data.length === 0 ? (
                <EmptyState title="Every customer has a number" description="Every active customer in view has a usable WhatsApp number." />
            ) : (
                <Card className="animate-fade-up p-0">
                    <Table>
                        <TableHead>
                            <Th>Customer</Th>
                            <Th>Account</Th>
                            <Th>Zone</Th>
                            <Th>Location</Th>
                            <Th>Number on file</Th>
                            {canEdit && <Th></Th>}
                        </TableHead>
                        <TableBody>
                            {customers.data.map((customer) => (
                                <tr key={customer.uuid} className="transition-colors hover:bg-slate-50">
                                    <Td>
                                        <Link href={`/customers/${customer.uuid}`} className="font-medium text-blue-700 hover:underline">
                                            {customer.name}
                                        </Link>
                                    </Td>
                                    <Td>{customer.account_code}</Td>
                                    <Td>{customer.zone_name ?? '—'}</Td>
                                    <Td>{customer.location ?? '—'}</Td>
                                    <Td>
                                        {customer.phone ? (
                                            <span className="text-amber-700" title="On file, but not a usable WhatsApp number">
                                                {customer.phone} (not usable)
                                            </span>
                                        ) : (
                                            <span className="text-slate-400">None</span>
                                        )}
                                    </Td>
                                    {canEdit && (
                                        <Td>
                                            <Link href={`/customers/${customer.uuid}/edit`} className="text-sm font-semibold text-blue-700 hover:underline">
                                                Add number
                                            </Link>
                                        </Td>
                                    )}
                                </tr>
                            ))}
                        </TableBody>
                    </Table>
                    <div className="px-4">
                        <Pagination links={customers.links} />
                    </div>
                </Card>
            )}
        </AppLayout>
    );
}
