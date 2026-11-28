import { useCallback, useRef, useState } from 'react';
import { ActivityIndicator, Alert, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { cancelFreeMonths, fetchFreeMonths } from '../../src/api/freeMonths';
import { isNetworkError, extractErrorMessage } from '../../src/api/client';
import { getSyncState, subscribeSyncState } from '../../src/sync/syncStore';
import { Card } from '../../src/components/ui/Card';
import { Badge, type BadgeTone } from '../../src/components/ui/Badge';
import { Button } from '../../src/components/ui/Button';
import { EmptyState } from '../../src/components/ui/EmptyState';
import { TextInput } from '../../src/components/ui/TextInput';
import { colors } from '../../src/theme/colors';
import { fontSize, spacing } from '../../src/theme/tokens';
import type { FreeMonthGrantApi, FreeMonthGrantStatusApi } from '../../src/types/api';

type Phase = 'loading' | 'offline' | 'error' | 'ready';

const STATUS: Record<FreeMonthGrantStatusApi, { label: string; tone: BadgeTone }> = {
    awaiting_installation_payment: { label: 'Starts once installation is paid', tone: 'syncing' },
    pending_approval: { label: 'Awaiting approval', tone: 'pending' },
    approved: { label: 'Given', tone: 'verified' },
    rejected: { label: 'Rejected', tone: 'rejected' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
};

function monthLabel(period: string): string {
    const [year, month] = period.split('-').map(Number);

    return new Date(year, month - 1, 1).toLocaleDateString('en-GB', { month: 'short', year: 'numeric' });
}

/**
 * A customer's free months on the phone (owner, 2026-11-28): every request
 * with its status, and "Cancel free months" for months given by mistake —
 * nothing is free from the current month on and the bill comes back; past
 * (closed) months stay given. Same service and policy as the web; the
 * server decides who may cancel (`compensation.cancel`). Online only, never
 * queued.
 */
export default function FreeMonthsScreen() {
    const { uuid } = useLocalSearchParams<{ uuid: string }>();

    const [phase, setPhase] = useState<Phase>('loading');
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [grants, setGrants] = useState<FreeMonthGrantApi[]>([]);
    const [cancelling, setCancelling] = useState<string | null>(null);
    const [reason, setReason] = useState('');
    const [saving, setSaving] = useState(false);
    const phaseRef = useRef<Phase>('loading');

    const load = useCallback(() => {
        if (!uuid) {
            return;
        }

        if (!getSyncState().isOnline) {
            phaseRef.current = 'offline';
            setPhase('offline');
            return;
        }

        phaseRef.current = 'loading';
        setPhase('loading');

        fetchFreeMonths(uuid)
            .then((rows) => {
                setGrants(rows);
                phaseRef.current = 'ready';
                setPhase('ready');
            })
            .catch((error) => {
                if (isNetworkError(error)) {
                    phaseRef.current = 'offline';
                    setPhase('offline');
                } else {
                    setErrorMessage(extractErrorMessage(error, "Couldn't load the free months."));
                    phaseRef.current = 'error';
                    setPhase('error');
                }
            });
    }, [uuid]);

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

    function confirmCancel(grant: FreeMonthGrantApi) {
        if (reason.trim() === '') {
            Alert.alert('Reason needed', 'Say why these free months are cancelled.');
            return;
        }

        Alert.alert(
            'Cancel free months?',
            'Nothing will be free from this month on and the bill will be charged again. Months already past stay given.',
            [
                { text: 'Keep them', style: 'cancel' },
                {
                    text: 'Cancel free months',
                    style: 'destructive',
                    onPress: () => {
                        setSaving(true);
                        cancelFreeMonths(grant.uuid, reason.trim())
                            .then((response) => {
                                setGrants(response.data);
                                setCancelling(null);
                                setReason('');
                                Alert.alert('Done', response.message);
                            })
                            .catch((error) => Alert.alert("Couldn't cancel", extractErrorMessage(error, 'Please try again.')))
                            .finally(() => setSaving(false));
                    },
                },
            ],
        );
    }

    const title = 'Free months';

    if (phase === 'loading') {
        return (
            <View style={styles.center}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <ActivityIndicator size="large" color={colors.textPrimary} />
            </View>
        );
    }

    if (phase === 'offline' || phase === 'error') {
        return (
            <View style={styles.flex}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <EmptyState
                    title={phase === 'offline' ? 'Requires an internet connection' : "Couldn't load the free months"}
                    subtitle={phase === 'offline' ? 'Connect and this screen will pick up automatically.' : errorMessage ?? undefined}
                    actionLabel="Try again"
                    onAction={load}
                />
            </View>
        );
    }

    return (
        <ScrollView style={styles.flex} contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
            <Stack.Screen options={{ title, headerShown: true }} />
            {grants.length === 0 ? (
                <EmptyState title="No free months given" />
            ) : (
                grants.map((grant) => (
                    <Card key={grant.uuid} style={styles.card}>
                        <View style={styles.cardTop}>
                            <Text style={styles.cardTitle}>
                                {grant.service}: {grant.months} month{grant.months === 1 ? '' : 's'}
                            </Text>
                            <Badge label={STATUS[grant.status].label} tone={STATUS[grant.status].tone} />
                        </View>
                        <Text style={styles.meta}>{grant.reason_label}</Text>
                        {grant.status === 'approved' && grant.start_period && grant.end_period ? (
                            <Text style={styles.period}>
                                {monthLabel(grant.start_period)} – {monthLabel(grant.end_period)}
                            </Text>
                        ) : null}
                        <Text style={styles.meta}>
                            {grant.requested_by_name ? `Asked by ${grant.requested_by_name}` : 'Asked'}
                            {grant.decided_by_name ? `, decided by ${grant.decided_by_name}` : ''}
                            {grant.note ? ` — ${grant.note}` : ''}
                        </Text>
                        {grant.rejection_reason ? <Text style={styles.meta}>Rejected: {grant.rejection_reason}</Text> : null}
                        {grant.cancel_reason ? <Text style={styles.meta}>{grant.cancel_reason}</Text> : null}

                        {grant.can.cancel && cancelling !== grant.uuid ? (
                            <Button title="Cancel free months" variant="dangerOutline" onPress={() => setCancelling(grant.uuid)} />
                        ) : null}
                        {cancelling === grant.uuid ? (
                            <View style={styles.cancelBox}>
                                <TextInput label="Why are they cancelled?" value={reason} onChangeText={setReason} multiline />
                                <Button
                                    title={saving ? 'Cancelling…' : 'Cancel free months'}
                                    variant="danger"
                                    loading={saving}
                                    disabled={saving}
                                    onPress={() => confirmCancel(grant)}
                                />
                                <Button title="Back" variant="ghost" onPress={() => setCancelling(null)} disabled={saving} />
                            </View>
                        ) : null}
                    </Card>
                ))
            )}
        </ScrollView>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1, backgroundColor: colors.background },
    center: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.background },
    content: { padding: spacing.lg, gap: spacing.md, paddingBottom: spacing.xxl },
    card: { gap: spacing.xs },
    cardTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.sm, flexWrap: 'wrap' },
    cardTitle: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary, flexShrink: 1 },
    period: { fontSize: fontSize.sm, color: colors.textPrimary },
    meta: { fontSize: fontSize.xs, color: colors.textSecondary },
    cancelBox: { gap: spacing.sm, marginTop: spacing.sm },
});
