import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { useAuth } from '../../src/auth/AuthContext';
import { Card } from '../../src/components/ui/Card';
import { colors } from '../../src/theme/colors';
import { fontSize, spacing } from '../../src/theme/tokens';

interface MoreLink {
    title: string;
    subtitle: string;
    href: string;
    accentColor?: string;
    /** Shown only to a role holding it (owner, 2026-11-02). */
    permission?: string;
}

interface MoreSection {
    title: string;
    links: MoreLink[];
}

/**
 * "More" — the 5th tab, added 2026-08-27 alongside 7 new screens (Settings,
 * Reports, Resources, Zones, Agent Profile, Disconnections, Complaints)
 * built in parallel this session. mobile-app-react-native.md §4 previously
 * settled on 4 tabs specifically to keep Log a Complaint from getting its
 * own dedicated tab for a single feature ("not a 5th tab" — complaint-desk.md
 * §7) — that reasoning doesn't extend to a genuine grab-bag of 7+ secondary
 * destinations. A single "More" tab is the standard resolution once an app
 * grows past what 4 top-level destinations can hold (the same shape MTN
 * MoMo/most mobile-money apps use), and it's a real UX improvement on its
 * own: Notifications and Sync Status previously had no consistent home —
 * only ad-hoc Card links buried on Home — they're consolidated here too.
 *
 * Deliberately a plain list, not a grid — every entry needs a subtitle to
 * be legible on first use (these are secondary/infrequent destinations,
 * unlike Home's icon-only tab bar), and a list keeps the 48dp touch-target
 * floor trivial to guarantee via Card's own row padding.
 */
export default function MoreScreen() {
    const router = useRouter();
    const { can } = useAuth();

    // Wave 3 (docs/plans/mobile-manager-app.md): whoever assigns gets the
    // whole desk, a technician their own jobs.
    const desk: MoreLink[] = can('complaints.assign')
        ? [{ title: 'Complaint desk', subtitle: 'Assign technicians, follow every open complaint', href: '/complaint-desk', accentColor: colors.accent.complaint }]
        : can('complaints.take_jobs')
          ? [{ title: 'My jobs', subtitle: 'Complaints given to you to fix', href: '/complaint-desk', accentColor: colors.accent.complaint }]
          : [];

    // Wave 4: the cashier's till and the manager's cash book.
    const cash: MoreLink[] = can('cash.receive') || can('cash.view')
        ? [{ title: 'Cash', subtitle: 'Receive handovers, close the day, shortages and cash alerts', href: '/cash', accentColor: colors.accent.payment }]
        : [];

    // Wave 5: the day at a glance, and the people.
    const office: MoreLink[] = [
        ...(can('cash.view') ? [{ title: 'Today', subtitle: 'Collections, the month so far, zones, and whether the money adds up', href: '/today', accentColor: colors.accent.history }] : []),
        ...(can('users.view') ? [{ title: 'Staff', subtitle: 'Change a role, deactivate someone, lift a sign-in block', href: '/staff', accentColor: colors.accent.customers }] : []),
    ];

    const sections: MoreSection[] = [
        {
            title: 'Field tools',
            links: [
                ...office,
                ...cash,
                ...desk,
                {
                    title: 'Hand over cash',
                    subtitle: 'Today’s collections — count your cash and give it to the cashier',
                    href: '/hand-over',
                    permission: 'cash.remit',
                    accentColor: colors.accent.payment,
                },
                {
                    title: 'Not paid yet',
                    subtitle: 'Who hasn’t paid this month’s bill — live, before the next manuscript',
                    href: '/unpaid',
                    permission: 'payments.view_unpaid',
                    accentColor: colors.danger,
                },
                {
                    title: 'Missing phone number',
                    subtitle: 'Customers we can’t send bills to on WhatsApp — collect their numbers',
                    href: '/missing-phone',
                    permission: 'customers.view',
                    accentColor: colors.accent.customers,
                },
                {
                    title: 'Disconnections',
                    subtitle: 'Customers flagged for non-payment in your zone',
                    href: '/disconnections',
                    permission: 'customers.eligibility_board',
                    accentColor: colors.danger,
                },
                {
                    title: 'Manuscript',
                    subtitle: 'Your zone’s billing register for the current period',
                    href: '/manuscript',
                    permission: 'manuscripts.view',
                    accentColor: colors.accent.payment,
                },
                {
                    title: 'Zones',
                    subtitle: 'Your zone, and a lookup of every other zone',
                    href: '/zones',
                    permission: 'zones.view',
                    accentColor: colors.accent.customers,
                },
                {
                    title: 'Complaints',
                    subtitle: 'Complaints you’ve submitted and their status',
                    href: '/complaints',
                    permission: 'complaints.view',
                    accentColor: colors.accent.complaint,
                },
                {
                    title: 'Resources',
                    subtitle: 'Your bon requests',
                    href: '/resources',
                    permission: 'vouchers.request',
                    accentColor: colors.accent.expense,
                },
                {
                    title: 'Reports',
                    subtitle: 'Your collection totals and zone snapshot',
                    href: '/reports',
                    permission: 'reports.view',
                    accentColor: colors.accent.history,
                },
            ],
        },
        {
            title: 'Account',
            links: [
                {
                    title: 'My Profile',
                    subtitle: 'Your own agent record',
                    href: '/agent-profile',
                },
                {
                    title: 'Settings',
                    subtitle: 'Profile, app version, sign out',
                    href: '/settings',
                },
                {
                    title: 'Notifications',
                    subtitle: 'Complaint updates and staff broadcasts',
                    href: '/notifications',
                },
                {
                    title: 'Alerts',
                    subtitle: 'Quiet hours: alerts without sound at night',
                    href: '/alert-settings',
                },
                {
                    title: 'App lock',
                    subtitle: 'A PIN or your fingerprint to open the app',
                    href: '/app-lock',
                },
                {
                    title: 'Sync Status',
                    subtitle: 'Pending uploads and last sync time',
                    href: '/sync-status',
                },
            ],
        },
    ];

    return (
        <ScrollView style={styles.flex} contentContainerStyle={styles.content}>
            <Text style={styles.heading}>More</Text>

            {sections.map((section) => (
                <View key={section.title} style={styles.section}>
                    <Text style={styles.sectionTitle}>{section.title}</Text>
                    {section.links.filter((link) => !link.permission || can(link.permission)).map((link) => (
                        <Card key={link.href} onPress={() => router.push(link.href as never)} accentColor={link.accentColor}>
                            <Text style={styles.linkTitle}>{link.title}</Text>
                            <Text style={styles.linkSubtitle}>{link.subtitle}</Text>
                        </Card>
                    ))}
                </View>
            ))}
        </ScrollView>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1, backgroundColor: colors.background },
    content: { padding: spacing.lg, gap: spacing.lg, paddingBottom: spacing.xxl },
    heading: { fontSize: fontSize.xl, fontWeight: '800', color: colors.textPrimary },
    section: { gap: spacing.sm },
    sectionTitle: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary },
    linkTitle: { fontSize: fontSize.md, fontWeight: '700', color: colors.textPrimary },
    linkSubtitle: { fontSize: fontSize.sm, color: colors.textSecondary, marginTop: 2 },
});
