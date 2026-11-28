import { useCallback, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useFocusEffect, useRouter } from 'expo-router';
import { fetchMissingPhoneCustomers } from '../src/api/missingPhone';
import { isNetworkError, extractErrorMessage } from '../src/api/client';
import { useAuth } from '../src/auth/AuthContext';
import { getSyncState, subscribeSyncState } from '../src/sync/syncStore';
import { Card } from '../src/components/ui/Card';
import { EmptyState } from '../src/components/ui/EmptyState';
import { TextInput } from '../src/components/ui/TextInput';
import { colors } from '../src/theme/colors';
import { fontSize, spacing } from '../src/theme/tokens';
import type { MissingPhoneCustomerApi, MissingPhoneResponse } from '../src/types/api';

type Phase = 'loading' | 'offline' | 'error' | 'ready';

/**
 * Missing phone number (owner, 2026-11-28) — active customers with no
 * WhatsApp number the system can use, so agents collect numbers on their
 * rounds and more bills go out on WhatsApp instead of paper. The same list
 * as the web page, from GET /api/v1/customers/missing-phone; a role limited
 * to its zones gets only those (the server decides). Tap a customer to add
 * the number (or open them, without customers.update).
 *
 * Online-only like app/unpaid.tsx. Reloads on focus, so a number just added
 * drops off the list on return.
 */
export default function MissingPhoneScreen() {
    const router = useRouter();
    const { can } = useAuth();
    const canEdit = can('customers.update');

    const [phase, setPhase] = useState<Phase>('loading');
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [result, setResult] = useState<MissingPhoneResponse | null>(null);
    const [zone, setZone] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const phaseRef = useRef<Phase>('loading');

    const load = useCallback(() => {
        if (!getSyncState().isOnline) {
            phaseRef.current = 'offline';
            setPhase('offline');
            return;
        }

        if (phaseRef.current !== 'ready') {
            phaseRef.current = 'loading';
            setPhase('loading');
        }
        setErrorMessage(null);

        fetchMissingPhoneCustomers()
            .then((response) => {
                setResult(response);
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
            load();

            return subscribeSyncState(() => {
                if (phaseRef.current === 'offline' && getSyncState().isOnline) {
                    load();
                }
            });
        }, [load]),
    );

    const rows = useMemo(() => {
        const needle = search.trim().toLowerCase();

        return (result?.customers ?? []).filter(
            (row) =>
                (zone === null || row.zone_uuid === zone) &&
                (needle === '' || `${row.name} ${row.account_code} ${row.location ?? ''}`.toLowerCase().includes(needle)),
        );
    }, [result, zone, search]);

    function renderItem({ item }: { item: MissingPhoneCustomerApi }) {
        return (
            <Card
                onPress={() => router.push(canEdit ? `/customer-edit/${item.uuid}` : `/(tabs)/customers/${item.uuid}`)}
                style={styles.row}
            >
                <View style={styles.rowTop}>
                    <Text style={styles.name} numberOfLines={1}>
                        {item.name}
                    </Text>
                    {canEdit ? <Text style={styles.action}>Add number ›</Text> : null}
                </View>
                <Text style={styles.meta}>
                    {item.account_code}
                    {item.zone_name ? ` · ${item.zone_name}` : ''}
                    {item.location ? ` · ${item.location}` : ''}
                </Text>
                <Text style={item.phone ? styles.badNumber : styles.meta}>
                    {item.phone ? `${item.phone} — not a usable WhatsApp number` : 'No number on file'}
                </Text>
            </Card>
        );
    }

    const title = 'Missing phone number';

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
                    onAction={load}
                />
            </View>
        );
    }

    if (phase === 'error' || result === null) {
        return (
            <View style={styles.flex}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <EmptyState title="Couldn't load this list" subtitle={errorMessage ?? undefined} actionLabel="Try again" onAction={load} />
            </View>
        );
    }

    const reachable = result.summary.total - result.summary.missing;
    const percent = result.summary.total > 0 ? Math.round((reachable / result.summary.total) * 100) : 0;

    return (
        <View style={styles.flex}>
            <Stack.Screen options={{ title, headerShown: true }} />
            <View style={styles.header}>
                <Text style={styles.headerTitle}>
                    {result.summary.missing} of {result.summary.total} customers have no number
                </Text>
                <Text style={styles.headerSubtitle}>
                    {percent}% can get their bill on WhatsApp. Every number you collect is one less bill to print.
                </Text>
                {result.zones.length > 1 ? (
                    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips}>
                        <Pressable onPress={() => setZone(null)} style={[styles.chip, zone === null && styles.chipActive]}>
                            <Text style={[styles.chipText, zone === null && styles.chipTextActive]}>All ({result.summary.missing})</Text>
                        </Pressable>
                        {result.zones.map((item) => (
                            <Pressable
                                key={item.zone_uuid ?? 'none'}
                                onPress={() => setZone(item.zone_uuid)}
                                style={[styles.chip, zone === item.zone_uuid && styles.chipActive]}
                            >
                                <Text style={[styles.chipText, zone === item.zone_uuid && styles.chipTextActive]}>
                                    {item.zone_name} ({item.missing})
                                </Text>
                            </Pressable>
                        ))}
                    </ScrollView>
                ) : null}
                <TextInput placeholder="Search name, account or location" value={search} onChangeText={setSearch} autoCorrect={false} />
            </View>

            {rows.length === 0 ? (
                <EmptyState
                    title="Every customer has a number"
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
    headerTitle: { fontSize: fontSize.lg, fontWeight: '800', color: colors.textPrimary },
    headerSubtitle: { fontSize: fontSize.sm, color: colors.textSecondary },
    chips: { gap: spacing.sm },
    chip: { paddingVertical: spacing.xs, paddingHorizontal: spacing.md, borderRadius: 16, borderWidth: 1, borderColor: colors.border },
    chipActive: { backgroundColor: colors.textPrimary, borderColor: colors.textPrimary },
    chipText: { fontSize: fontSize.xs, fontWeight: '700', color: colors.textPrimary },
    chipTextActive: { color: colors.background },
    listContent: { padding: spacing.lg, paddingTop: 0, gap: spacing.sm },
    row: { gap: spacing.xs },
    rowTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.sm },
    name: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary, flexShrink: 1 },
    action: { fontSize: fontSize.sm, fontWeight: '700', color: colors.accent.home },
    meta: { fontSize: fontSize.xs, color: colors.textSecondary },
    badNumber: { fontSize: fontSize.xs, color: colors.danger, fontWeight: '600' },
});
