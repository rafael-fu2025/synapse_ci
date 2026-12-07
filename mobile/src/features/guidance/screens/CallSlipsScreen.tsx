import React, { useState } from 'react';
import { RefreshControl, StyleSheet, Text, View } from 'react-native';
import { useNavigation, useRoute, type RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { CalendarClock, Ticket, UserCheck } from 'lucide-react-native';
import { Screen } from '../../../components/Screen';
import { PageHeader } from '../../../components/PageHeader';
import { Action } from '../../../components/Action';
import { EmptyState } from '../../../components/EmptyState';
import { Skeleton } from '../../../components/Skeleton';
import { StatusPill } from '../../../components/StatusPill';
import { loadingState } from '../../../lib/loadingState';
import { formatDate, formatTime } from '../../../lib/format';
import { Theme, font, memoizeStyles, palette, statusTone, type } from '../../../theme/tokens';
import { useTheme } from '../../../theme/ThemeProvider';
import { useAuth } from '../../../store/auth';
import type { GuidanceCallSlip, StudentReferralSummary } from '../../../api/endpoints/guidance';
import type { RootStackParamList } from '../../../navigation/types';
import { useAcknowledgeCallSlip, useGuidanceDashboard } from '../hooks';

type Nav = NativeStackNavigationProp<RootStackParamList, 'CallSlips'>;
type Route = RouteProp<RootStackParamList, 'CallSlips'>;

function formatPurpose(slip: GuidanceCallSlip): string {
  if (slip.purpose === 'others' && slip.purpose_other) {
    return slip.purpose_other;
  }
  return slip.purpose
    .split('_')
    .map(part => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ');
}

function slipTone(status: string): 'warning' | 'info' | 'success' | 'neutral' {
  switch (status) {
    case 'pending': return 'warning';
    case 'acknowledged': return 'info';
    case 'attended': return 'success';
    default: return 'neutral';
  }
}

function referralStatusLabel(status: string): string {
  switch (status) {
    case 'submitted': return 'Submitted — awaiting office review';
    case 'acknowledged': return 'Acknowledged — preparing next step';
    case 'under_review': return 'Under review by receiving office';
    case 'converted_to_case': return 'Active follow-up — watch Call Slips or Appointments';
    case 'declined': return 'Not scheduled — contact office if needed';
    case 'closed': return 'Closed';
    default: return status;
  }
}

function referralTone(status: string): 'warning' | 'info' | 'success' | 'neutral' {
  switch (status) {
    case 'converted_to_case': return 'success';
    case 'acknowledged':
    case 'under_review': return 'info';
    case 'submitted': return 'warning';
    default: return 'neutral';
  }
}

export function CallSlipsScreen() {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const navigation = useNavigation<Nav>();
  const route = useRoute<Route>();
  const highlightId = route.params?.highlightId;
  const { user } = useAuth();
  const isStudent = user?.role === 'student';

  const query = useGuidanceDashboard(isStudent);
  const acknowledge = useAcknowledgeCallSlip();
  const [ackErrorId, setAckErrorId] = useState<number | null>(null);

  const state = loadingState(query);
  const callSlips = query.data?.data?.call_slips ?? [];
  const referrals = query.data?.data?.referrals ?? [];
  const pendingCount = callSlips.filter(slip => slip.attendance_status === 'pending').length;

  return (
    <Screen
      refreshControl={
        <RefreshControl
          refreshing={query.isRefetching}
          onRefresh={() => { query.refetch().catch(() => undefined); }}
          tintColor={theme.brandText}
        />
      }>
      <PageHeader
        title="Guidance Call Slips"
        subtitle={
          pendingCount > 0
            ? `${pendingCount} awaiting acknowledgment`
            : 'Official Guidance invitations & care coordination'
        }
        onBack={navigation.goBack}
      />

      {!isStudent ? (
        <EmptyState
          icon={<Ticket size={30} color={theme.brandIcon} />}
          title="Student Guidance Call Slips"
          body="Guidance Call Slips are issued to student accounts. Check your portal on the web for departmental tools."
        />
      ) : state === 'loading' ? (
        <Skeleton label="Loading call slips…" variant="list" />
      ) : query.isError ? (
        <View style={styles.feedback}>
          <Text accessibilityRole="alert" style={styles.feedbackText}>
            Could not load your Guidance Call Slips right now.
          </Text>
          <Action variant="secondary" onPress={() => { query.refetch().catch(() => undefined); }} loading={query.isFetching}>
            Retry
          </Action>
        </View>
      ) : (
        <>
          {referrals.length > 0 ? (
            <View style={styles.section}>
              <Text style={styles.sectionTitle}>Care coordination updates</Text>
              <Text style={styles.sectionCaption}>
                Neutral status only — the receiving office contacts you via Call Slip or Appointment.
              </Text>
              {referrals.map((ref: StudentReferralSummary) => (
                <View key={ref.id} style={styles.card}>
                  <View style={styles.cardTop}>
                    <Text style={styles.cardCode}>{ref.referral_code}</Text>
                    <StatusPill tone={referralTone(ref.status)}>
                      {ref.target_module === 'clinic' ? 'Clinic' : 'Guidance'}
                    </StatusPill>
                  </View>
                  <Text style={styles.cardMeta}>{referralStatusLabel(ref.status)}</Text>
                  <Text style={styles.cardSub}>Submitted {formatDate(ref.created_at)}</Text>
                </View>
              ))}
            </View>
          ) : null}

          <View style={styles.section}>
            <Text style={styles.sectionTitle}>Call slips</Text>
            {callSlips.length === 0 ? (
              <EmptyState
                icon={<Ticket size={30} color={theme.brandIcon} />}
                title="No active Call Slips"
                body="When Guidance & Counseling issues an official Call Slip for you, it will appear here so you can acknowledge receipt right from your phone."
              />
            ) : (
              callSlips.map((slip) => {
                const isPending = slip.attendance_status === 'pending';
                const isHighlighted = highlightId === slip.id;
                const isSaving = acknowledge.isPending && acknowledge.variables === slip.id;
                const scheduleIso = `${slip.call_date} ${slip.call_time}`;
                return (
                  <View
                    key={slip.id}
                    testID={`call-slip-${slip.id}`}
                    style={[styles.card, isHighlighted && styles.cardHighlight]}>
                    <View style={styles.cardTop}>
                      <Text style={styles.cardCode}>{slip.call_slip_number}</Text>
                      <StatusPill tone={slipTone(slip.attendance_status)}>
                        {slip.attendance_status.charAt(0).toUpperCase() + slip.attendance_status.slice(1)}
                      </StatusPill>
                    </View>
                    <Text style={styles.cardTitle}>{formatPurpose(slip)}</Text>
                    <View style={styles.metaRow}>
                      <CalendarClock size={14} color={theme.ink500} />
                      <Text style={styles.cardMeta}>
                        {formatDate(scheduleIso)} · {formatTime(scheduleIso)}
                      </Text>
                    </View>
                    <View style={styles.metaRow}>
                      <UserCheck size={14} color={theme.ink500} />
                      <Text style={styles.cardSub}>Issued by {slip.counselor_name || 'Guidance Office'}</Text>
                    </View>
                    {ackErrorId === slip.id ? (
                      <Text accessibilityRole="alert" style={styles.errorText}>
                        Could not acknowledge this call slip. Please try again.
                      </Text>
                    ) : null}
                    {isPending ? (
                      <View style={styles.cardAction}>
                        <Action
                          loading={isSaving}
                          disabled={acknowledge.isPending}
                          onPress={() => {
                            setAckErrorId(null);
                            acknowledge.mutate(slip.id, {
                              onError: () => setAckErrorId(slip.id),
                            });
                          }}>
                          Acknowledge receipt
                        </Action>
                      </View>
                    ) : slip.acknowledged_at ? (
                      <Text style={styles.ackNote}>
                        Acknowledged {formatDate(slip.acknowledged_at)}
                      </Text>
                    ) : null}
                  </View>
                );
              })
            )}
          </View>
        </>
      )}
    </Screen>
  );
}

function createStyles(theme: Theme) {
  return StyleSheet.create({
    section: { marginBottom: 18, gap: 10 },
    sectionTitle: { ...type.cardTitle, color: theme.ink900 },
    sectionCaption: { fontSize: 11, color: theme.ink500, fontFamily: font.body, marginTop: -6 },
    card: {
      backgroundColor: theme.surface,
      borderRadius: 14,
      borderWidth: 1,
      borderColor: theme.line,
      padding: 14,
      gap: 6,
    },
    cardHighlight: {
      borderColor: theme.brand,
      borderWidth: 1.5,
    },
    cardTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
    cardCode: { fontSize: 11, fontWeight: '700', fontFamily: font.body, color: theme.brandText },
    cardTitle: { fontSize: 14, fontWeight: '700', fontFamily: font.body, color: theme.ink900 },
    metaRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
    cardMeta: { fontSize: 12, fontFamily: font.body, color: theme.ink700 },
    cardSub: { fontSize: 11, fontFamily: font.body, color: theme.ink500 },
    cardAction: { marginTop: 6 },
    ackNote: { fontSize: 11, fontFamily: font.body, color: statusTone.success.fg, marginTop: 2 },
    errorText: { fontSize: 11, fontFamily: font.body, color: palette.red700 },
    feedback: { gap: 10, paddingVertical: 16 },
    feedbackText: { color: theme.ink700, fontFamily: font.body, fontSize: 12 },
  });
}

const makeStyles = memoizeStyles(createStyles);
