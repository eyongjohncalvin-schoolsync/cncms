import { useCallback, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, FlatList, Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import { Stack, useFocusEffect, useRouter } from 'expo-router';
import { fetchUnpaidCustomers } from '../src/api/unpaid';
import { isNetworkError, extractErrorMessage } from '../src/api/client';
import { getSyncState, subscribeSyncState } from '../src/sync/syncStore';
import { Card } from '../src/components/ui/Card';
import { EmptyState } from '../src/components/ui/EmptyState';
import { TextInput } from '../src/components/ui/TextInput';
import { colors } from '../src/theme/colors';
import { fontSize, spacing } from '../src/theme/tokens';
import { formatFcfa } from '../src/utils/format';
import type { UnpaidCustomerApi, UnpaidCustomersResponse } from '../src/types/api';

type Phase = 'loading' | 'offline' | 'error' | 'ready';
type Tab = 'unpaid' | 'pending';

function monthLabel(month: string): string {
    const [year, monthNumber] = month.split('-').map(Number);

    return new Date(year, monthNumber - 1, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
}

function shiftMonth(month: string, by: number): string {
    const [year, monthNumber] = month.split('-').map(Number);
    const date = new Date(year, monthNumber - 1 + by, 1);

    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

/**
 * Not paid yet (owner, 2026-11-28) — who has not paid a month's bill,
 * live, without waiting for the next manuscript. The same list as the web
 * page, from GET /api/v1/payments/unpaid: nothing paid since that month's
 * bills went out, no prepaid months, no credit covering it. Customers whose
 * payment is recorded but not verified yet are on their own tab. A role
 * limited to its zones sees only those (the server decides).
 *
 * Online-only like app/disconnections.tsx: computed live on the server,
 * retried automatically once the phone is back online.
 */
export default function UnpaidScreen() {
    const router = useRouter();

    const [phase, setPhase] = useState<Phase>('loading');
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [result, setResult] = useState<UnpaidCustomersResponse | null>(null);
    const [month, setMonth] = useState<string | undefined>(undefined);
    const [tab, setTab] = useState<Tab>('unpaid');
    const [search, setSearch] = useState('');
    const phaseRef = useRef<Phase>('loading');

    const load = useCallback((wanted?: string) => {
        if (!getSyncState().isOnline) {
            phaseRef.current = 'offline';
            setPhase('offline');
            return;
        }

        phaseRef.current = 'loading';
        setPhase('loading');
        setErrorMessage(null);

        fetchUnpaidCustomers(wanted)
            .then((response) => {
                setResult(response);
                setMonth(response.month);
                phaseRef.current = 'ready';
                setPhase('ready');
            })
            .catch((error) => {
                if (isNetworkError(error)) {
                    phaseRef.current = 'offline';
                    setPhase('offline');
                } else {
                    setErrorMessage(extractErrorMessage(error, "Couldn't load the list."));
                    phaseRef.current = 'error';
                    setPhase('error');
                }
            });
    }, []);

    useFocusEffect(
        useCallback(() => {
            load(month);

            return subscribeSyncState(() => {
                if (phaseRef.current === 'offline' && getSyncState().isOnline) {
                    load(month);
                }
            });
            // eslint-disable-next-line react-hooks/exhaustive-deps
        }, [load]),
    );

    const rows = useMemo(() => {
        const list = result ? result[tab] : [];
        const needle = search.trim().toLowerCase();

        if (needle === '') {
            return list;
        }

        return list.filter((row) => `${row.name} ${row.phone ?? ''} ${row.account_code}`.toLowerCase().includes(needle));
    }, [result, tab, search]);

    function renderItem({ item }: { item: UnpaidCustomerApi }) {
        const amount = tab === 'pending' ? Number(item.pending_amount ?? 0) : Number(item.amount_due ?? item.bill);

        return (
            <Card onPress={() => router.push(`/(tabs)/customers/${item.uuid}`)} style={styles.row}>
                <View style={styles.rowTop}>
                    <Text style={styles.name} numberOfLines={1}>
                        {item.name}
                    </Text>
                    <Text style={tab === 'pending' ? styles.amountPending : styles.amount}>{formatFcfa(amount)}</Text>
                </View>
                <Text style={styles.meta}>
                    {item.account_code}
                    {item.zone_name ? ` · ${item.zone_name}` : ''}
                </Text>
                {item.phone ? (
                    <Pressable onPress={() => void Linking.openURL(`tel:${item.phone}`)} hitSlop={8}>
                        <Text style={styles.phone}>{item.phone}</Text>
                    </Pressable>
                ) : null}
                <Text style={styles.meta}>
                    {tab === 'pending'
                        ? 'Recorded, waiting for verification'
                        : `Last paid: ${item.last_payment_date ?? 'never'}`}
                </Text>
            </Card>
        );
    }

    const title = 'Not paid yet';

    if (phase === 'loading') {
        return (
            <View style={styles.center}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <ActivityIndicator size="large" color={colors.danger} />
            </View>
        );
    }

    if (phase === 'offline') {
        return (
            <View style={styles.flex}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <EmptyState
                    title="Requires an internet connection"
                    subtitle="This list is worked out live on the server. Connect and this screen will pick up automatically."
                    actionLabel="Try again"
                    onAction={() => load(month)}
                />
            </View>
        );
    }

    if (phase === 'error' || result === null) {
        return (
            <View style={styles.flex}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <EmptyState title="Couldn't load this list" subtitle={errorMessage ?? undefined} actionLabel="Try again" onAction={() => load(month)} />
            </View>
        );
    }

    const canGoForward = result.month < result.current_month;

    return (
        <View style={styles.flex}>
            <Stack.Screen options={{ title, headerShown: true }} />
            <View style={styles.header}>
                <View style={styles.monthRow}>
                    <Pressable onPress={() => load(shiftMonth(result.month, -1))} hitSlop={12}>
                        <Text style={styles.chevron}>‹</Text>
                    </Pressable>
                    <Text style={styles.headerTitle}>{monthLabel(result.month)} bill</Text>
                    <Pressable onPress={() => canGoForward && load(shiftMonth(result.month, 1))} hitSlop={12} disabled={!canGoForward}>
                        <Text style={[styles.chevron, !canGoForward && styles.chevronDisabled]}>›</Text>
                    </Pressable>
                </View>
                <Text style={styles.headerSubtitle}>
                    Paid nothing since the {monthLabel(result.month)} bills went out, with no prepaid months or credit covering it.
                </Text>
                <View style={styles.tabs}>
                    <Pressable onPress={() => setTab('unpaid')} style={[styles.tab, tab === 'unpaid' && styles.tabActive]}>
                        <Text style={[styles.tabText, tab === 'unpaid' && styles.tabTextActive]}>Not paid ({result.summary.unpaid_count})</Text>
                    </Pressable>
                    <Pressable onPress={() => setTab('pending')} style={[styles.tab, tab === 'pending' && styles.tabActive]}>
                        <Text style={[styles.tabText, tab === 'pending' && styles.tabTextActive]}>Waiting verification ({result.summary.pending_count})</Text>
                    </Pressable>
                </View>
                <TextInput placeholder="Search name, phone or account" value={search} onChangeText={setSearch} autoCorrect={false} />
            </View>

            {rows.length === 0 ? (
                <EmptyState
                    title={tab === 'unpaid' ? 'Everyone has paid' : 'Nothing waiting for verification'}
                    subtitle={search.trim() !== '' ? 'No customer matches your search.' : undefined}
                />
            ) : (
                <FlatList data={rows} keyExtractor={(row) => row.uuid} renderItem={renderItem} contentContainerStyle={styles.listContent} />
            )}
        </View>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1, backgroundColor: colors.background },
    center: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.background },
    header: { padding: spacing.lg, paddingBottom: spacing.md, gap: spacing.sm },
    monthRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
    chevron: { fontSize: fontSize.xl, fontWeight: '800', color: colors.textPrimary, paddingHorizontal: spacing.sm },
    chevronDisabled: { color: colors.textSecondary, opacity: 0.4 },
    headerTitle: { fontSize: fontSize.lg, fontWeight: '800', color: colors.textPrimary },
    headerSubtitle: { fontSize: fontSize.sm, color: colors.textSecondary },
    tabs: { flexDirection: 'row', gap: spacing.sm },
    tab: { flex: 1, paddingVertical: spacing.sm, borderRadius: 8, borderWidth: 1, borderColor: colors.border, alignItems: 'center' },
    tabActive: { backgroundColor: colors.textPrimary, borderColor: colors.textPrimary },
    tabText: { fontSize: fontSize.xs, fontWeight: '700', color: colors.textPrimary },
    tabTextActive: { color: colors.background },
    listContent: { padding: spacing.lg, paddingTop: 0, gap: spacing.sm },
    row: { gap: spacing.xs },
    rowTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.sm },
    name: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary, flexShrink: 1 },
    amount: { fontSize: fontSize.md, fontWeight: '800', color: colors.danger },
    amountPending: { fontSize: fontSize.md, fontWeight: '800', color: colors.textSecondary },
    meta: { fontSize: fontSize.xs, color: colors.textSecondary },
    phone: { fontSize: fontSize.sm, color: colors.accent.home, fontWeight: '600' },
});
