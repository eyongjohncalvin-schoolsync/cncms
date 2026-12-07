import { useCallback, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { fetchBillCancellations, requestBillCancellation } from '../../src/api/billCancellations';
import { isNetworkError, extractErrorMessage } from '../../src/api/client';
import { getSyncState, subscribeSyncState } from '../../src/sync/syncStore';
import { Card } from '../../src/components/ui/Card';
import { Badge, type BadgeTone } from '../../src/components/ui/Badge';
import { Button } from '../../src/components/ui/Button';
import { EmptyState } from '../../src/components/ui/EmptyState';
import { TextInput } from '../../src/components/ui/TextInput';
import { colors } from '../../src/theme/colors';
import { fontSize, radius, spacing } from '../../src/theme/tokens';
import { formatFcfa } from '../../src/utils/format';
import type { BillCancellationStatusApi, CustomerBillCancellationsApi } from '../../src/types/api';

type Phase = 'loading' | 'offline' | 'error' | 'ready';
type CancelType = 'full' | 'partial';

const STATUS: Record<BillCancellationStatusApi, { label: string; tone: BadgeTone }> = {
    pending_approval: { label: 'Awaiting approval', tone: 'pending' },
    pending_second_approval: { label: 'Awaiting second approval', tone: 'pending' },
    approved: { label: 'Cancelled', tone: 'verified' },
    rejected: { label: 'Rejected', tone: 'rejected' },
};

function monthLabel(period: string): string {
    const [year, month] = period.split('-').map(Number);

    return new Date(year, month - 1, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
}

function nextPeriod(period: string): string {
    const [year, month] = period.split('-').map(Number);
    const date = new Date(year, month, 1);

    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

/**
 * A customer's bill cancellations on the phone (owner, 2026-12-07): every
 * request with its status, and "Cancel a bill" for a bill sent by mistake —
 * the whole bill of one or more months ("bill them again from …"), or part
 * of one month. Someone else approves it from their inbox; above the arrears
 * threshold a second approver too. Same service, policy and checks as the
 * web. Online only, never queued.
 */
export default function BillCancellationsScreen() {
    const { uuid } = useLocalSearchParams<{ uuid: string }>();

    const [phase, setPhase] = useState<Phase>('loading');
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [data, setData] = useState<CustomerBillCancellationsApi | null>(null);
    const [formOpen, setFormOpen] = useState(false);
    const [type, setType] = useState<CancelType>('full');
    const [from, setFrom] = useState<string | null>(null);
    const [to, setTo] = useState<string | null>(null);
    const [amount, setAmount] = useState('');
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

        fetchBillCancellations(uuid)
            .then((response) => {
                setData(response);
                phaseRef.current = 'ready';
                setPhase('ready');
            })
            .catch((error) => {
                if (isNetworkError(error)) {
                    phaseRef.current = 'offline';
                    setPhase('offline');
                } else {
                    setErrorMessage(extractErrorMessage(error, "Couldn't load the bill cancellations."));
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

    const months = data?.months ?? [];
    const lastMonth = type === 'partial' ? from : to;

    /** What the request takes off: the months' charges, or the amount typed. */
    const total = useMemo(() => {
        if (from === null) {
            return 0;
        }

        if (type === 'partial') {
            return Number(amount) || 0;
        }

        return months.filter((month) => month.period >= from && to !== null && month.period <= to).reduce((sum, month) => sum + Number(month.charge), 0);
    }, [months, from, to, type, amount]);

    const fromCharge = Number(months.find((month) => month.period === from)?.charge ?? 0);
    const needsSecond = data !== null && total > Number(data.second_approval_above);

    function resetForm() {
        setFormOpen(false);
        setType('full');
        setFrom(null);
        setTo(null);
        setAmount('');
        setReason('');
    }

    function pickFrom(period: string) {
        setFrom(period);

        if (to === null || to < period) {
            setTo(period);
        }
    }

    function submit() {
        if (!uuid || from === null) {
            Alert.alert('Month needed', 'Choose the month whose bill is cancelled.');
            return;
        }

        if (type === 'partial' && (total <= 0 || total > fromCharge)) {
            Alert.alert('Amount needed', `Say how much of the bill to cancel (at most ${formatFcfa(fromCharge)}).`);
            return;
        }

        if (total <= 0) {
            Alert.alert('Nothing to cancel', 'These months charge nothing.');
            return;
        }

        if (reason.trim() === '') {
            Alert.alert('Reason needed', 'Say why this bill is cancelled.');
            return;
        }

        const summary =
            type === 'full'
                ? `The whole bill of ${monthLabel(from)}${to !== null && to !== from ? ` to ${monthLabel(to)}` : ''} (${formatFcfa(total)}) is cancelled; the customer is billed again from ${monthLabel(nextPeriod(to ?? from))}.`
                : `${formatFcfa(total)} is taken off the ${monthLabel(from)} bill.`;

        Alert.alert('Ask to cancel this bill?', `${summary} Someone else must approve it${needsSecond ? ', and a second approver too' : ''}.`, [
            { text: 'Back', style: 'cancel' },
            {
                text: 'Ask for approval',
                onPress: () => {
                    setSaving(true);
                    requestBillCancellation(uuid, {
                        type,
                        from_period: from,
                        ...(type === 'full' ? { to_period: to ?? from } : { amount: total }),
                        reason: reason.trim(),
                    })
                        .then((response) => {
                            setData(response.data);
                            resetForm();
                            Alert.alert('Asked', response.message);
                        })
                        .catch((error) => Alert.alert("Couldn't ask", extractErrorMessage(error, 'Please try again.')))
                        .finally(() => setSaving(false));
                },
            },
        ]);
    }

    const title = 'Bill cancellations';

    if (phase === 'loading') {
        return (
            <View style={styles.center}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <ActivityIndicator size="large" color={colors.textPrimary} />
            </View>
        );
    }

    if (phase === 'offline' || phase === 'error' || data === null) {
        return (
            <View style={styles.flex}>
                <Stack.Screen options={{ title, headerShown: true }} />
                <EmptyState
                    title={phase === 'offline' ? 'Requires an internet connection' : "Couldn't load the bill cancellations"}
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

            {data.can_request && !formOpen ? (
                <Button title="Cancel a bill" variant="dangerOutline" onPress={() => setFormOpen(true)} />
            ) : null}

            {formOpen ? (
                <Card style={styles.card}>
                    <Text style={styles.cardTitle}>Cancel a bill sent by mistake</Text>
                    <View style={styles.segment}>
                        {(['full', 'partial'] as const).map((option) => (
                            <Pressable
                                key={option}
                                accessibilityRole="radio"
                                accessibilityState={{ checked: type === option }}
                                onPress={() => setType(option)}
                                style={[styles.segmentItem, type === option && styles.segmentItemOn]}
                            >
                                <Text style={[styles.segmentText, type === option && styles.segmentTextOn]}>{option === 'full' ? 'Whole bill' : 'Part of one month'}</Text>
                            </Pressable>
                        ))}
                    </View>

                    <Text style={styles.label}>{type === 'full' ? 'Cancel from' : 'Month'}</Text>
                    <View style={styles.chips}>
                        {months.map((month) => (
                            <Pressable
                                key={month.period}
                                accessibilityRole="radio"
                                accessibilityState={{ checked: from === month.period }}
                                onPress={() => pickFrom(month.period)}
                                style={[styles.chip, from === month.period && styles.chipOn]}
                            >
                                <Text style={[styles.chipText, from === month.period && styles.chipTextOn]}>{monthLabel(month.period)}</Text>
                                <Text style={[styles.chipCharge, from === month.period && styles.chipTextOn]}>{formatFcfa(Number(month.charge))}</Text>
                            </Pressable>
                        ))}
                    </View>

                    {type === 'full' && from !== null ? (
                        <>
                            <Text style={styles.label}>Up to and including</Text>
                            <View style={styles.chips}>
                                {months
                                    .filter((month) => month.period >= from)
                                    .map((month) => (
                                        <Pressable
                                            key={month.period}
                                            accessibilityRole="radio"
                                            accessibilityState={{ checked: to === month.period }}
                                            onPress={() => setTo(month.period)}
                                            style={[styles.chip, to === month.period && styles.chipOn]}
                                        >
                                            <Text style={[styles.chipText, to === month.period && styles.chipTextOn]}>{monthLabel(month.period)}</Text>
                                        </Pressable>
                                    ))}
                            </View>
                            {lastMonth !== null ? <Text style={styles.note}>Billed again from {monthLabel(nextPeriod(lastMonth))}.</Text> : null}
                        </>
                    ) : null}

                    {type === 'partial' && from !== null ? (
                        <TextInput
                            label={`Amount to take off (at most ${formatFcfa(fromCharge)})`}
                            value={amount}
                            onChangeText={(value) => setAmount(value.replace(/[^0-9]/g, ''))}
                            keyboardType="number-pad"
                        />
                    ) : null}

                    <TextInput label="Why is it cancelled?" value={reason} onChangeText={setReason} multiline placeholder="e.g. Told at registration the bill starts in January" />

                    {from !== null && total > 0 ? (
                        <View style={styles.totalBox}>
                            <Text style={styles.totalLabel}>Cancelled</Text>
                            <Text style={styles.total}>{formatFcfa(total)}</Text>
                        </View>
                    ) : null}
                    {needsSecond ? (
                        <Text style={styles.note}>Above {formatFcfa(Number(data.second_approval_above))}: a second approver must approve it too.</Text>
                    ) : null}

                    <Button title={saving ? 'Asking…' : 'Ask for approval'} variant="danger" loading={saving} disabled={saving} onPress={submit} />
                    <Button title="Back" variant="ghost" onPress={resetForm} disabled={saving} />
                </Card>
            ) : null}

            {data.cancellations.length === 0 ? (
                <EmptyState title="No bill cancelled" subtitle="A bill sent by mistake can be cancelled here, then approved by someone else." />
            ) : (
                data.cancellations.map((cancellation) => (
                    <Card key={cancellation.uuid} style={styles.card}>
                        <View style={styles.cardTop}>
                            <Text style={styles.cardTitle}>{cancellation.months_label}</Text>
                            <Badge label={STATUS[cancellation.status].label} tone={STATUS[cancellation.status].tone} />
                        </View>
                        <Text style={styles.period}>
                            {cancellation.full ? 'Whole bill' : 'Part of the bill'} · {formatFcfa(Number(cancellation.total))}
                        </Text>
                        {cancellation.full && cancellation.billed_from && cancellation.status !== 'rejected' ? (
                            <Text style={styles.meta}>Billed again from {monthLabel(cancellation.billed_from)}</Text>
                        ) : null}
                        <Text style={styles.meta}>
                            {cancellation.requested_by_name ? `Asked by ${cancellation.requested_by_name}` : 'Asked'}: {cancellation.reason}
                        </Text>
                        {cancellation.approved_by_name ? (
                            <Text style={styles.meta}>
                                Approved by {cancellation.approved_by_name}
                                {cancellation.second_approved_by_name ? ` and ${cancellation.second_approved_by_name}` : ''}
                            </Text>
                        ) : null}
                        {cancellation.status === 'rejected' ? (
                            <Text style={styles.meta}>
                                Rejected{cancellation.rejected_by_name ? ` by ${cancellation.rejected_by_name}` : ''}
                                {cancellation.rejection_reason ? `: ${cancellation.rejection_reason}` : ''}
                            </Text>
                        ) : null}
                        {cancellation.can_decide ? <Text style={styles.note}>Waiting for you — decide it from your inbox.</Text> : null}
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
    card: { gap: spacing.sm },
    cardTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.sm, flexWrap: 'wrap' },
    cardTitle: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary, flexShrink: 1 },
    period: { fontSize: fontSize.sm, color: colors.textPrimary },
    meta: { fontSize: fontSize.xs, color: colors.textSecondary },
    note: { fontSize: fontSize.xs, color: colors.textSecondary, fontStyle: 'italic' },
    label: { fontSize: fontSize.sm, fontWeight: '600', color: colors.textPrimary },
    segment: { flexDirection: 'row', gap: spacing.sm },
    segmentItem: { flex: 1, paddingVertical: spacing.sm, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, alignItems: 'center' },
    segmentItemOn: { backgroundColor: colors.textPrimary, borderColor: colors.textPrimary },
    segmentText: { fontSize: fontSize.sm, fontWeight: '700', color: colors.textPrimary },
    segmentTextOn: { color: colors.background },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    chip: { paddingVertical: spacing.xs, paddingHorizontal: spacing.md, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, minHeight: 40, justifyContent: 'center' },
    chipOn: { backgroundColor: colors.textPrimary, borderColor: colors.textPrimary },
    chipText: { fontSize: fontSize.sm, fontWeight: '600', color: colors.textPrimary },
    chipCharge: { fontSize: fontSize.xs, color: colors.textSecondary },
    chipTextOn: { color: colors.background },
    totalBox: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
    totalLabel: { fontSize: fontSize.sm, color: colors.textSecondary },
    total: { fontSize: fontSize.lg, fontWeight: '800', color: colors.danger },
});
