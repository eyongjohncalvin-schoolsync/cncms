import { useCallback, useEffect, useState } from 'react';
import { Alert, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useFocusEffect } from 'expo-router';
import { Button } from '../src/components/ui/Button';
import { Card } from '../src/components/ui/Card';
import { Badge, type BadgeTone } from '../src/components/ui/Badge';
import { EmptyState } from '../src/components/ui/EmptyState';
import { markAllNotificationsRead, markNotificationsRead } from '../src/api/sync';
import { getRecentNotifications, markAllReadLocally, markReadConfirmed, markReadLocally } from '../src/db/notifications';
import { refreshNotificationsState, subscribeNotificationsState } from '../src/notifications/notificationStore';
import { formatRelativeTime } from '../src/utils/format';
import { colors } from '../src/theme/colors';
import { fontSize, spacing } from '../src/theme/tokens';
import type { LocalNotification, NotificationSeverity } from '../src/types/db';

/**
 * "Notifications" — reached one tap from Home (in-app-notifications.md
 * section 6 / complaint-desk.md section 7's "keep it proportionate" note:
 * this app has no header bell like web, and doesn't need full dropdown
 * parity — a simple list is enough for v1). Reflects whatever pull() last
 * cached locally. The emergency tier gets
 * its own dedicated full-screen interrupt + persistent banner treatment
 * (app/emergency.tsx, src/components/ui/EmergencyBanner.tsx) — this screen
 * is for the routine feed only, so an emergency item shown here is purely
 * informational/historical, never the primary way an agent learns about
 * one. Opening it marks what it shows read (2026-11-02).
 */
const SEVERITY_TONE: Record<NotificationSeverity, BadgeTone> = {
    info: 'neutral',
    warning: 'offline',
    urgent: 'error',
    emergency: 'error',
};

const SEVERITY_ACCENT: Record<NotificationSeverity, string> = {
    info: colors.border,
    warning: colors.status.offlineDot,
    urgent: colors.status.errorDot,
    emergency: colors.status.errorDot,
};

export default function NotificationsScreen() {
    const [items, setItems] = useState<LocalNotification[]>([]);
    const [loaded, setLoaded] = useState(false);

    const refresh = useCallback(() => {
        void getRecentNotifications().then((rows) => {
            setItems(rows);
            setLoaded(true);
        });
    }, []);

    // What was unread when the screen opened keeps its "New" badge for this
    // visit; it is marked read at once so it doesn't come back (2026-11-02).
    const [freshUuids, setFreshUuids] = useState<Set<string>>(new Set());

    useFocusEffect(
        useCallback(() => {
            void getRecentNotifications().then(async (rows) => {
                const unread = rows.filter((row) => !row.read_at).map((row) => row.uuid);

                setItems(rows);
                setLoaded(true);
                setFreshUuids(new Set(unread));

                if (unread.length === 0) {
                    return;
                }

                await markReadLocally(unread);
                await refreshNotificationsState();

                try {
                    await markNotificationsRead(unread);
                    await markReadConfirmed(unread);
                } catch {
                    // Offline: the next sync tells the server.
                }
            });
        }, []),
    );

    // Live-refresh whenever notificationStore republishes — SyncManager
    // calls refreshNotificationsState() after every successful pull (see
    // that store's own doc comment), so an agent sitting on this exact
    // screen when a scheduled sync lands sees the new item appear on its
    // own, rather than staring at a feed that looks stale until they leave
    // and come back to this tab.
    useEffect(() => subscribeNotificationsState(refresh), [refresh]);

    // Everything, on the website too — not only what this phone holds
    // (owner, 2026-11-30: notifications kept coming back).
    const [markingAll, setMarkingAll] = useState(false);
    async function markAllRead() {
        setMarkingAll(true);
        try {
            await markAllNotificationsRead();
            await markAllReadLocally();
            await refreshNotificationsState();
            refresh();
        } catch {
            Alert.alert('Not marked', 'You need to be online to mark everything read. Try again when connected.');
        } finally {
            setMarkingAll(false);
        }
    }

    return (
        <ScrollView style={styles.flex} contentContainerStyle={styles.content}>
            {loaded && items.length > 0 ? (
                <Button title="Mark all read" variant="secondary" onPress={() => void markAllRead()} loading={markingAll} style={styles.markAll} />
            ) : null}
            {!loaded ? (
                <Text style={styles.emptyHint}>Loading…</Text>
            ) : items.length === 0 ? (
                <EmptyState
                    title="Nothing yet"
                    subtitle="Notifications relevant to you will show up here after your next sync."
                />
            ) : (
                items.map((item) => (
                    <Card key={item.uuid} accentColor={SEVERITY_ACCENT[item.severity]} style={styles.itemCard}>
                        <View style={styles.itemHeaderRow}>
                            <Text style={styles.itemTitle} numberOfLines={2}>
                                {item.title}
                            </Text>
                            {!item.read_at || freshUuids.has(item.uuid) ? <Badge label="New" tone={SEVERITY_TONE[item.severity]} /> : null}
                        </View>
                        <Text style={styles.itemBody}>{item.body}</Text>
                        <Text style={styles.itemMeta}>{formatRelativeTime(item.created_at)}</Text>
                    </Card>
                ))
            )}
        </ScrollView>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1, backgroundColor: colors.background },
    content: { padding: spacing.lg, gap: spacing.sm, paddingBottom: spacing.xxl },
    emptyHint: { fontSize: fontSize.sm, color: colors.textSecondary },
    markAll: { alignSelf: 'flex-end' },
    itemCard: { gap: spacing.xs },
    itemHeaderRow: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: spacing.sm },
    itemTitle: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary, flexShrink: 1 },
    itemBody: { fontSize: fontSize.sm, color: colors.textSecondary },
    itemMeta: { fontSize: fontSize.xs, color: colors.textSecondary },
});
