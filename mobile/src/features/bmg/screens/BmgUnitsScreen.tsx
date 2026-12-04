import React, { useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { ChevronRight, Clock, Cog, Cpu, Package, RefreshCw, Wifi, WifiOff } from 'lucide-react-native';
import type { BmgDevice, BmgUnitSummary } from '../../../api/endpoints/bmg';
import { Action } from '../../../components/Action';
import { EmptyState } from '../../../components/EmptyState';
import { IconAction } from '../../../components/IconAction';
import { PageHeader } from '../../../components/PageHeader';
import { Screen } from '../../../components/Screen';
import { Skeleton } from '../../../components/Skeleton';
import { StatusPill } from '../../../components/StatusPill';
import { loadingState } from '../../../lib/loadingState';
import type { BmgStackParamList } from '../../../navigation/types';
import { useTheme } from '../../../theme/ThemeProvider';
import { font, memoizeStyles, type StatusTone, type Theme, type } from '../../../theme/tokens';
import { useWorkspace } from '../../workspace/WorkspaceContext';
import { WorkspaceHeaderActions } from '../../workspace/WorkspaceHeaderActions';
import { bmgErrorMessage, useBmgUnits } from '../hooks';

type Navigation = NativeStackNavigationProp<BmgStackParamList, 'BmgUnits'>;

export function unitStatusTone(status: string): StatusTone {
  if (status === 'active') { return 'success'; }
  if (status === 'maintenance') { return 'warning'; }
  return 'neutral';
}

export function unitStatusLabel(status: string): string {
  if (status === 'active') { return 'Active'; }
  if (status === 'maintenance') { return 'Maintenance'; }
  if (status === 'offline') { return 'Offline'; }
  return status;
}

export function formatHeartbeatAge(device: BmgDevice | null): string {
  if (!device) { return 'No controller bound'; }
  if (device.seconds_since_seen === null) { return 'Never seen'; }
  const seconds = device.seconds_since_seen;
  if (seconds < 10) { return 'Online · just now'; }
  if (seconds < 60) { return `${device.is_online ? 'Online' : 'Stale'} · ${seconds}s ago`; }
  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) { return `${device.is_online ? 'Online' : 'Offline'} · ${minutes}m ago`; }
  const hours = Math.floor(minutes / 60);
  if (hours < 24) { return `Offline · ${hours}h ago`; }
  const days = Math.floor(hours / 24);
  return `Offline · ${days}d ago`;
}

export function BmgUnitsScreen() {
  const { activeUnit } = useWorkspace();
  const navigation = useNavigation<Navigation>();
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const query = useBmgUnits();
  const [refreshing, setRefreshing] = useState(false);

  const state = loadingState(query);
  const units = query.data?.data ?? [];
  const stats = query.data?.meta.stats;

  async function handleRefresh() {
    if (refreshing || query.eligible === false) { return; }
    setRefreshing(true);
    try { await query.refetch({ cancelRefetch: false }); }
    finally { setRefreshing(false); }
  }

  const header = (
    <PageHeader
      edgeToEdge
      title="BMG Operations"
      subtitle={activeUnit?.label ?? 'BMG Facilities'}
      action={
        <WorkspaceHeaderActions root>
          <IconAction
            label="Refresh drums"
            onPress={() => { handleRefresh().catch(() => undefined); }}
            icon={<RefreshCw size={18} color={theme.brandIcon} />}
          />
        </WorkspaceHeaderActions>
      }
    />
  );

  return (
    <Screen header={header} bodyStyle={styles.screen}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl refreshing={refreshing} onRefresh={() => { handleRefresh().catch(() => undefined); }} tintColor={theme.brandIcon} />
        }>
        {state === 'loading' ? (
          <Skeleton label="Loading BMG drums" variant="list" rows={3} />
        ) : query.isError && units.length === 0 ? (
          <EmptyState
            icon={<Cog size={30} color={theme.brandIcon} />}
            title="Unable to load BMG drums"
            body={bmgErrorMessage(query.error, 'Check your network connection and try again.')}
            action={<Action full onPress={() => { handleRefresh().catch(() => undefined); }}>Retry</Action>}
          />
        ) : (
          <>
            {query.isError ? (
              <View style={styles.errorBanner} accessibilityRole="alert">
                <Text style={styles.errorBannerText}>{bmgErrorMessage(query.error)}</Text>
              </View>
            ) : null}

            {stats ? (
              <View style={styles.summaryCard}>
                <Text style={styles.eyebrow}>FLEET STATUS</Text>
                <View style={styles.metrics}>
                  <View style={styles.metric}>
                    <Text style={[styles.metricValue, stats.online > 0 ? styles.metricOnline : styles.metricDefault]}>
                      {stats.online}/{stats.bound}
                    </Text>
                    <Text style={styles.metricLabel}>Online ESP32</Text>
                  </View>
                  <View style={[styles.metric, styles.metricDivider]}>
                    <Text style={[styles.metricValue, styles.metricDefault]}>{stats.active}</Text>
                    <Text style={styles.metricLabel}>Active drums</Text>
                  </View>
                  <View style={[styles.metric, styles.metricDivider]}>
                    <Text style={[styles.metricValue, styles.metricBrand]}>{stats.active_batches}</Text>
                    <Text style={styles.metricLabel}>Open batches</Text>
                  </View>
                </View>
              </View>
            ) : null}

            {units.length === 0 ? (
              <EmptyState
                icon={<Cog size={30} color={theme.brandIcon} />}
                title="No BMG drums configured"
                body="Create a drum unit in the web Facilities dashboard to manage its rotations and batches here."
              />
            ) : (
              <View style={styles.list}>
                {units.map(item => (
                  <UnitCard
                    key={item.unit.id}
                    item={item}
                    onPress={() => navigation.navigate('BmgUnitDetail', { id: item.unit.id })}
                  />
                ))}
              </View>
            )}
          </>
        )}
      </ScrollView>
    </Screen>
  );
}

function UnitCard({ item, onPress }: { item: BmgUnitSummary; onPress: () => void }) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const { unit, schedule, device, active_batch: activeBatch } = item;
  const online = device?.is_online === true;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${unit.name}, ${unitStatusLabel(unit.status)}, ${formatHeartbeatAge(device)}`}
      onPress={onPress}
      testID={`bmg-unit-card-${unit.id}`}
      style={({ pressed }) => [styles.card, pressed && styles.pressed]}>
      <View style={styles.cardHeader}>
        <View style={styles.cardTitles}>
          <Text style={styles.unitCode}>{unit.unit_code}</Text>
          <Text style={styles.unitName}>{unit.name}</Text>
        </View>
        <View style={styles.cardHeaderRight}>
          <StatusPill tone={unitStatusTone(unit.status)}>{unitStatusLabel(unit.status)}</StatusPill>
          <ChevronRight size={18} color={theme.ink400} />
        </View>
      </View>

      <View style={styles.metaList}>
        <View style={styles.metaRow}>
          {online ? <Wifi size={14} color="#176259" /> : <WifiOff size={14} color={theme.ink500} />}
          <Text style={[styles.metaText, online && styles.onlineText]}>{formatHeartbeatAge(device)}</Text>
          {device?.firmware_version ? (
            <View style={styles.fwChip}>
              <Cpu size={11} color={theme.ink500} />
              <Text style={styles.fwText}>{device.firmware_version}</Text>
            </View>
          ) : null}
        </View>

        <View style={styles.metaRow}>
          <Clock size={14} color={theme.ink500} />
          <Text style={styles.metaText}>
            {schedule.enabled && schedule.times.length > 0
              ? `Auto: ${schedule.times.join(', ')} · ${schedule.rotations} rot`
              : 'Automated schedule paused'}
          </Text>
        </View>

        <View style={styles.metaRow}>
          <Package size={14} color={activeBatch ? theme.brandIcon : theme.ink500} />
          <Text style={[styles.metaText, activeBatch ? styles.batchActiveText : null]}>
            {activeBatch
              ? `Active batch · ${activeBatch.total_input_weight_kg} kg (${activeBatch.batch_code})`
              : `No active batch · Capacity ${unit.drum_capacity_kg} kg`}
          </Text>
        </View>
      </View>
    </Pressable>
  );
}

const makeStyles = memoizeStyles((theme: Theme) => StyleSheet.create({
  screen: { paddingHorizontal: 18, paddingTop: 16, paddingBottom: 0 },
  content: { flexGrow: 1, paddingBottom: 36, gap: 14 },
  skeletons: { gap: 12 },
  errorBanner: { padding: 12, borderRadius: 12, borderWidth: 1, borderColor: '#a33b3b', backgroundColor: theme.mode === 'dark' ? '#2c1818' : '#fdf2f2' },
  errorBannerText: { ...type.body, color: theme.mode === 'dark' ? '#f4a7a7' : '#a33b3b' },
  summaryCard: { padding: 16, borderRadius: 18, backgroundColor: theme.surface, borderWidth: 1, borderColor: theme.mode === 'dark' ? '#303030' : theme.line },
  eyebrow: { fontFamily: font.body, fontSize: 9, fontWeight: '800', letterSpacing: 1.3, color: theme.ink500 },
  metrics: { flexDirection: 'row', marginTop: 12 },
  metric: { flex: 1, minWidth: 0, gap: 4 },
  metricDivider: { paddingLeft: 14, borderLeftWidth: 1, borderLeftColor: theme.mode === 'dark' ? '#303030' : theme.line },
  metricValue: { fontFamily: font.display, fontSize: 22, fontWeight: '700', fontVariant: ['tabular-nums'] },
  metricOnline: { color: theme.mode === 'dark' ? '#7dd4c8' : '#176259' },
  metricDefault: { color: theme.ink900 },
  metricBrand: { color: theme.brandText },
  metricLabel: { fontFamily: font.body, fontSize: 11, fontWeight: '600', color: theme.ink500 },
  list: { gap: 12 },
  card: { padding: 16, borderRadius: 18, borderWidth: 1, borderColor: theme.mode === 'dark' ? '#303030' : theme.line, backgroundColor: theme.surface, gap: 12 },
  pressed: { opacity: 0.78 },
  cardHeader: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: 10 },
  cardTitles: { flex: 1, minWidth: 0 },
  cardHeaderRight: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  unitCode: { fontFamily: font.body, fontSize: 10, fontWeight: '800', letterSpacing: 0.8, color: theme.ink500 },
  unitName: { fontFamily: font.display, fontSize: 16, fontWeight: '700', color: theme.ink900, marginTop: 2 },
  metaList: { gap: 8, paddingTop: 10, borderTopWidth: 1, borderTopColor: theme.mode === 'dark' ? '#303030' : theme.line },
  metaRow: { flexDirection: 'row', alignItems: 'center', gap: 8, flexWrap: 'wrap' },
  metaText: { flex: 1, minWidth: 0, fontFamily: font.body, fontSize: 12, color: theme.ink700 },
  onlineText: { color: theme.mode === 'dark' ? '#7dd4c8' : '#176259', fontWeight: '600' },
  batchActiveText: { color: theme.brandText, fontWeight: '600' },
  fwChip: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 7, paddingVertical: 3, borderRadius: 999, backgroundColor: theme.surfaceWarm },
  fwText: { fontFamily: font.body, fontSize: 10, fontWeight: '600', color: theme.ink500 },
}));
