import React, { useMemo, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Switch, Text, View } from 'react-native';
import { useNavigation, useRoute, type RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { CalendarClock, CheckCircle2, Clock, Cog, Cpu, Minus, Package, Play, Plus, RefreshCw, Square, Wifi, WifiOff, X } from 'lucide-react-native';
import type { BmgBatch, BmgCommand, BmgCommandType, BmgRun } from '../../../api/endpoints/bmg';
import { Action } from '../../../components/Action';
import { BottomSheet } from '../../../components/BottomSheet';
import { ConfirmDialog } from '../../../components/ConfirmDialog';
import { EmptyState } from '../../../components/EmptyState';
import { IconAction } from '../../../components/IconAction';
import { PageHeader } from '../../../components/PageHeader';
import { Screen } from '../../../components/Screen';
import { Skeleton } from '../../../components/Skeleton';
import { StatusPill } from '../../../components/StatusPill';
import { TextField } from '../../../components/TextField';
import { loadingState } from '../../../lib/loadingState';
import type { BmgStackParamList } from '../../../navigation/types';
import { useTheme } from '../../../theme/ThemeProvider';
import { font, memoizeStyles, type StatusTone, type Theme, type } from '../../../theme/tokens';
import { useWorkspace } from '../../workspace/WorkspaceContext';
import { WorkspaceHeaderActions } from '../../workspace/WorkspaceHeaderActions';
import {
  bmgErrorMessage,
  useBmgUnit,
  useCancelBmgBatch,
  useReleaseBmgBatch,
  useSaveBmgSchedule,
  useSendBmgCommand,
  useStartBmgBatch,
} from '../hooks';
import { formatHeartbeatAge, unitStatusLabel, unitStatusTone } from './BmgUnitsScreen';

type Route = RouteProp<BmgStackParamList, 'BmgUnitDetail'>;
type Navigation = NativeStackNavigationProp<BmgStackParamList, 'BmgUnitDetail'>;
type ActivityTab = 'commands' | 'runs' | 'batches';
type ActiveSheet = 'none' | 'startBatch' | 'releaseBatch' | 'cancelBatch' | 'editSchedule';

const TIME_PATTERN = /^(?:[01]\d|2[0-3]):[0-5]\d$/;

function statusToneFor(status: string): StatusTone {
  switch (status) {
    case 'completed':
    case 'acknowledged':
    case 'released':
    case 'active':
      return 'success';
    case 'pending':
    case 'queued':
    case 'running':
    case 'processing':
    case 'awaiting_output':
    case 'curing':
    case 'maintenance':
      return 'warning';
    case 'failed':
    case 'expired':
    case 'voided':
    case 'error':
      return 'danger';
    default:
      return 'neutral';
  }
}

function manilaTimePlusMinutes(serverTime: string | undefined, addMinutes: number): string {
  const match = serverTime ? /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(serverTime) : null;
  let totalMinutes: number;
  if (match) {
    totalMinutes = Number(match[4]) * 60 + Number(match[5]) + addMinutes;
  } else {
    const now = new Date(Date.now() + addMinutes * 60_000);
    totalMinutes = now.getHours() * 60 + now.getMinutes();
  }
  const wrapped = ((totalMinutes % 1440) + 1440) % 1440;
  const hh = String(Math.floor(wrapped / 60)).padStart(2, '0');
  const mm = String(wrapped % 60).padStart(2, '0');
  return `${hh}:${mm}`;
}

export function BmgUnitDetailScreen() {
  const route = useRoute<Route>();
  const navigation = useNavigation<Navigation>();
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const workspace = useWorkspace();
  const unitId = route.params.id;

  const query = useBmgUnit(unitId);
  const commandMutation = useSendBmgCommand(unitId);
  const scheduleMutation = useSaveBmgSchedule(unitId);
  const startBatchMutation = useStartBmgBatch(unitId);
  const releaseBatchMutation = useReleaseBmgBatch();
  const cancelBatchMutation = useCancelBmgBatch();

  const [refreshing, setRefreshing] = useState(false);
  const [activityTab, setActivityTab] = useState<ActivityTab>('commands');
  const [rotations, setRotations] = useState(3);
  const [confirmCommand, setConfirmCommand] = useState<BmgCommandType | null>(null);
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);

  // Sheet state
  const [sheet, setSheet] = useState<ActiveSheet>('none');
  const [sheetError, setSheetError] = useState<string | null>(null);

  // Batch inputs
  const [inputWeight, setInputWeight] = useState('');
  const [batchNotes, setBatchNotes] = useState('');
  const [outputWeight, setOutputWeight] = useState('');
  const [cancelReason, setCancelReason] = useState('');

  // Schedule inputs
  const [schedEnabled, setSchedEnabled] = useState(false);
  const [schedTimes, setSchedTimes] = useState<string[]>([]);
  const [newTimeInput, setNewTimeInput] = useState('');
  const [schedRotations, setSchedRotations] = useState('7');
  const [schedPwm, setSchedPwm] = useState('');

  const detail = query.data?.data;
  const access = query.data?.meta.access;
  const serverTime = query.data?.meta.server_time;
  const state = loadingState(query);
  const anyPending = commandMutation.isPending || scheduleMutation.isPending
    || startBatchMutation.isPending || releaseBatchMutation.isPending || cancelBatchMutation.isPending;

  const scheduleSynced = useMemo(() => {
    if (!detail?.device) { return null; }
    if (detail.device.applied_schedule_version === null) { return false; }
    return detail.device.applied_schedule_version === detail.schedule.version;
  }, [detail]);

  async function handleRefresh() {
    if (refreshing || query.eligible === false) { return; }
    setRefreshing(true);
    try { await query.refetch({ cancelRefetch: false }); }
    finally { setRefreshing(false); }
  }

  function openSheet(next: ActiveSheet) {
    setSheetError(null);
    if (next === 'startBatch') {
      setInputWeight('');
      setBatchNotes('');
    } else if (next === 'releaseBatch') {
      setOutputWeight('');
      setBatchNotes('');
    } else if (next === 'cancelBatch') {
      setCancelReason('');
    } else if (next === 'editSchedule' && detail) {
      setSchedEnabled(detail.schedule.enabled);
      setSchedTimes([...detail.schedule.times]);
      setNewTimeInput('');
      setSchedRotations(String(detail.schedule.rotations));
      setSchedPwm(detail.schedule.pwm === null ? '' : String(detail.schedule.pwm));
    }
    setSheet(next);
  }

  function closeSheet() {
    if (anyPending) { return; }
    setSheet('none');
    setSheetError(null);
  }

  async function executeCommand(cmd: BmgCommandType) {
    if (!detail) { return; }
    setConfirmCommand(null);
    setNotice(null);
    const unlock = workspace.registerSubmission('bmg-command');
    try {
      const response = await commandMutation.mutateAsync({
        command: cmd,
        ...(cmd === 'run_now' ? { rotations } : {}),
        expected_version: detail.schedule.version,
      });
      setNotice({ tone: 'success', text: response.message });
    } catch (err) {
      setNotice({ tone: 'error', text: bmgErrorMessage(err) });
    } finally {
      unlock();
    }
  }

  async function submitStartBatch() {
    const trimmedWeight = inputWeight.trim();
    if (!/^\d{1,8}(?:\.\d{1,2})?$/.test(trimmedWeight) || Number(trimmedWeight) <= 0) {
      setSheetError('Enter a valid input weight in kg (e.g. 12.5).');
      return;
    }
    setSheetError(null);
    const unlock = workspace.registerSubmission('bmg-start-batch');
    try {
      const response = await startBatchMutation.mutateAsync({
        input_weight_kg: trimmedWeight,
        notes: batchNotes.trim() || null,
      });
      setSheet('none');
      setNotice({ tone: 'success', text: response.message });
    } catch (err) {
      setSheetError(bmgErrorMessage(err));
    } finally {
      unlock();
    }
  }

  async function submitReleaseBatch() {
    if (!detail?.active_batch) { return; }
    const trimmedOutput = outputWeight.trim();
    if (trimmedOutput !== '' && !/^\d{1,8}(?:\.\d{1,2})?$/.test(trimmedOutput)) {
      setSheetError('Enter a valid output weight in kg, or leave blank.');
      return;
    }
    setSheetError(null);
    const unlock = workspace.registerSubmission('bmg-release-batch');
    try {
      const response = await releaseBatchMutation.mutateAsync({
        batchId: detail.active_batch.id,
        payload: {
          output_weight_kg: trimmedOutput === '' ? null : trimmedOutput,
          notes: batchNotes.trim() || null,
        },
      });
      setSheet('none');
      setNotice({ tone: 'success', text: response.message });
    } catch (err) {
      setSheetError(bmgErrorMessage(err));
    } finally {
      unlock();
    }
  }

  async function submitCancelBatch() {
    if (!detail?.active_batch) { return; }
    const reason = cancelReason.trim();
    if (!reason) {
      setSheetError('Enter a cancellation reason.');
      return;
    }
    setSheetError(null);
    const unlock = workspace.registerSubmission('bmg-cancel-batch');
    try {
      const response = await cancelBatchMutation.mutateAsync({
        batchId: detail.active_batch.id,
        payload: { reason },
      });
      setSheet('none');
      setNotice({ tone: 'success', text: response.message });
    } catch (err) {
      setSheetError(bmgErrorMessage(err));
    } finally {
      unlock();
    }
  }

  function addScheduleTime(value: string) {
    const trimmed = value.trim();
    if (!TIME_PATTERN.test(trimmed)) {
      setSheetError('Enter time in 24-hour HH:MM format (e.g. 08:30 or 14:05).');
      return;
    }
    if (schedTimes.includes(trimmed)) {
      setSheetError(`${trimmed} is already in the schedule.`);
      return;
    }
    if (schedTimes.length >= 8) {
      setSheetError('You can configure up to 8 scheduled times.');
      return;
    }
    setSheetError(null);
    setSchedTimes([...schedTimes, trimmed].sort());
    setNewTimeInput('');
  }

  function removeScheduleTime(value: string) {
    setSchedTimes(prev => prev.filter(t => t !== value));
    setSheetError(null);
  }

  async function submitSchedule() {
    if (!detail) { return; }
    const parsedRotations = Number(schedRotations.trim());
    if (!Number.isInteger(parsedRotations) || parsedRotations < 1 || parsedRotations > 100) {
      setSheetError('Rotations must be a whole number between 1 and 100.');
      return;
    }
    const trimmedPwm = schedPwm.trim();
    let parsedPwm: number | null = null;
    if (trimmedPwm !== '') {
      const num = Number(trimmedPwm);
      if (!Number.isInteger(num) || num < 0 || num > 255) {
        setSheetError('PWM duty must be between 0 and 255, or left blank.');
        return;
      }
      parsedPwm = num;
    }
    if (schedEnabled && schedTimes.length === 0) {
      setSheetError('Add at least one HH:MM time before enabling the schedule.');
      return;
    }
    setSheetError(null);
    const unlock = workspace.registerSubmission('bmg-schedule');
    try {
      const response = await scheduleMutation.mutateAsync({
        enabled: schedEnabled,
        times: schedTimes,
        rotations: parsedRotations,
        pwm: parsedPwm,
        expected_version: detail.schedule.version,
      });
      setSheet('none');
      setNotice({ tone: 'success', text: response.message });
    } catch (err) {
      setSheetError(bmgErrorMessage(err));
    } finally {
      unlock();
    }
  }

  const header = (
    <PageHeader
      edgeToEdge
      title={detail?.unit.name ?? 'Drum Operations'}
      subtitle={detail ? `${detail.unit.unit_code} · Capacity ${detail.unit.drum_capacity_kg} kg` : 'BMG Facilities'}
      onBack={() => navigation.goBack()}
      action={
        <WorkspaceHeaderActions>
          <IconAction
            label="Refresh drum status"
            onPress={() => { handleRefresh().catch(() => undefined); }}
            icon={<RefreshCw size={18} color={theme.brandIcon} />}
          />
        </WorkspaceHeaderActions>
      }
    />
  );

  const canRunNow = Boolean(
    detail
    && access?.can_hardware
    && access.hardware_enabled
    && detail.unit.status === 'active'
    && detail.device !== null,
  );
  const canStop = Boolean(
    detail
    && access?.can_hardware
    && access.hardware_enabled
    && detail.device !== null,
  );

  return (
    <Screen header={header} bodyStyle={styles.screen}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl refreshing={refreshing} onRefresh={() => { handleRefresh().catch(() => undefined); }} tintColor={theme.brandIcon} />
        }>
        {state === 'loading' ? (
          <Skeleton label="Loading drum details" variant="detail" />
        ) : query.isError && !detail ? (
          <EmptyState
            icon={<Cog size={30} color={theme.brandIcon} />}
            title="Could not load drum details"
            body={bmgErrorMessage(query.error)}
            action={<Action full onPress={() => { handleRefresh().catch(() => undefined); }}>Retry</Action>}
          />
        ) : detail ? (
          <>
            {notice ? (
              <View
                accessibilityRole="alert"
                style={[styles.banner, notice.tone === 'success' ? styles.bannerSuccess : styles.bannerError]}>
                <Text style={notice.tone === 'success' ? styles.bannerSuccessText : styles.bannerErrorText}>
                  {notice.text}
                </Text>
              </View>
            ) : null}

            {/* Live Controller & Unit Status */}
            <View style={styles.card}>
              <View style={styles.cardTop}>
                <Text style={styles.sectionEyebrow}>CONTROLLER & STATUS</Text>
                <StatusPill tone={unitStatusTone(detail.unit.status)}>{unitStatusLabel(detail.unit.status)}</StatusPill>
              </View>

              <View style={styles.telemetryRow}>
                {detail.device?.is_online ? <Wifi size={16} color="#176259" /> : <WifiOff size={16} color={theme.ink500} />}
                <Text style={[styles.telemetryPrimary, detail.device?.is_online && styles.onlineText]}>
                  {formatHeartbeatAge(detail.device)}
                </Text>
              </View>

              {detail.device ? (
                <View style={styles.chipRow}>
                  <View style={styles.infoChip}>
                    <Cpu size={12} color={theme.ink500} />
                    <Text style={styles.infoChipText}>{detail.device.firmware_version ?? 'Firmware unknown'}</Text>
                  </View>
                  <View style={styles.infoChip}>
                    <CheckCircle2 size={12} color={scheduleSynced ? '#176259' : theme.ink500} />
                    <Text style={styles.infoChipText}>
                      {scheduleSynced
                        ? `Schedule synced (v${detail.schedule.version})`
                        : `Pending sync (v${detail.schedule.version}, device v${detail.device.applied_schedule_version ?? '—'})`}
                    </Text>
                  </View>
                  <View style={styles.infoChip}>
                    <Text style={styles.infoChipText}>MAC {detail.device.chip_mac}</Text>
                  </View>
                </View>
              ) : (
                <Text style={styles.helperText}>
                  No ESP32 controller is bound to this drum. Pair and flash the controller from the web workstation.
                </Text>
              )}
            </View>

            {/* Motor Controls */}
            {access?.can_hardware ? (
              <View style={styles.card}>
                <Text style={styles.sectionEyebrow}>MANUAL MOTOR CONTROLS</Text>
                <View style={styles.stepperRow}>
                  <Text style={styles.stepperLabel}>Rotations for Run Now</Text>
                  <View style={styles.stepperControls}>
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="Decrease rotations"
                      disabled={rotations <= 1 || anyPending}
                      onPress={() => setRotations(value => Math.max(1, value - 1))}
                      style={({ pressed }) => [styles.stepBtn, (rotations <= 1 || anyPending) && styles.disabled, pressed && styles.pressed]}>
                      <Minus size={16} color={theme.ink900} />
                    </Pressable>
                    <Text style={styles.stepperValue} testID="bmg-rotations-value">{rotations}</Text>
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="Increase rotations"
                      disabled={rotations >= 10 || anyPending}
                      onPress={() => setRotations(value => Math.min(10, value + 1))}
                      style={({ pressed }) => [styles.stepBtn, (rotations >= 10 || anyPending) && styles.disabled, pressed && styles.pressed]}>
                      <Plus size={16} color={theme.ink900} />
                    </Pressable>
                  </View>
                </View>

                <View style={styles.buttonRow}>
                  <Action
                    style={styles.flexAction}
                    disabled={!canRunNow || anyPending}
                    loading={commandMutation.isPending && confirmCommand === null}
                    onPress={() => setConfirmCommand('run_now')}
                    testID="bmg-run-now-button">
                    Run Now ({rotations})
                  </Action>
                  <Action
                    variant="danger"
                    style={styles.stopAction}
                    disabled={!canStop || anyPending}
                    onPress={() => setConfirmCommand('stop')}
                    testID="bmg-stop-button">
                    Stop
                  </Action>
                </View>

                {!access.hardware_enabled ? (
                  <Text style={styles.helperText}>Hardware commands are currently disabled on the server (BMG_HARDWARE_ENABLED=false).</Text>
                ) : !detail.device ? (
                  <Text style={styles.helperText}>Bind an ESP32 controller before sending motor commands.</Text>
                ) : detail.unit.status !== 'active' ? (
                  <Text style={styles.helperText}>Drum must be Active to queue Run Now commands.</Text>
                ) : (
                  <Text style={styles.helperText}>
                    Queueing a command waits for the ESP32 poll and does not confirm physical motor movement.
                  </Text>
                )}
              </View>
            ) : null}

            {/* Active Batch Card */}
            <View style={styles.card}>
              <View style={styles.cardTop}>
                <Text style={styles.sectionEyebrow}>COMPOST BATCH</Text>
                <StatusPill tone={detail.active_batch ? 'warning' : 'neutral'}>
                  {detail.active_batch ? 'In progress' : 'Idle'}
                </StatusPill>
              </View>

              {detail.active_batch ? (
                <>
                  <View style={styles.batchHeader}>
                    <Package size={16} color={theme.brandIcon} />
                    <Text style={styles.batchCode}>{detail.active_batch.batch_code}</Text>
                  </View>
                  <Text style={styles.detailLine}>Input weight: {detail.active_batch.total_input_weight_kg} kg</Text>
                  {detail.active_batch.started_at ? (
                    <Text style={styles.detailSubline}>Started: {detail.active_batch.started_at}</Text>
                  ) : null}
                  {detail.active_batch.notes ? (
                    <Text style={styles.detailSubline}>Notes: {detail.active_batch.notes}</Text>
                  ) : null}
                  {access?.can_manage ? (
                    <View style={styles.buttonRow}>
                      <Action
                        style={styles.flexAction}
                        disabled={anyPending}
                        onPress={() => openSheet('releaseBatch')}
                        testID="bmg-release-batch-button">
                        Complete Batch
                      </Action>
                      {access.can_cancel_batch ? (
                        <Action
                          variant="secondary"
                          disabled={anyPending}
                          onPress={() => openSheet('cancelBatch')}
                          testID="bmg-cancel-batch-button">
                          Cancel
                        </Action>
                      ) : null}
                    </View>
                  ) : null}
                </>
              ) : (
                <>
                  <Text style={styles.helperText}>
                    No active batch is recorded on this drum (capacity {detail.unit.drum_capacity_kg} kg).
                  </Text>
                  {access?.can_manage ? (
                    <Action
                      full
                      disabled={detail.unit.status !== 'active' || anyPending}
                      onPress={() => openSheet('startBatch')}
                      testID="bmg-start-batch-button">
                      Start New Batch
                    </Action>
                  ) : null}
                </>
              )}
            </View>

            {/* Rotation Schedule Card */}
            <View style={styles.card}>
              <View style={styles.cardTop}>
                <Text style={styles.sectionEyebrow}>AUTOMATED SCHEDULE</Text>
                <StatusPill tone={detail.schedule.enabled ? 'success' : 'neutral'}>
                  {detail.schedule.enabled ? 'Enabled' : 'Paused'}
                </StatusPill>
              </View>

              <View style={styles.chipRow}>
                {detail.schedule.times.length > 0 ? (
                  detail.schedule.times.map(slot => (
                    <View key={slot} style={styles.timeBadge}>
                      <Clock size={12} color={theme.brandText} />
                      <Text style={styles.timeBadgeText}>{slot}</Text>
                    </View>
                  ))
                ) : (
                  <Text style={styles.helperText}>No scheduled rotation times.</Text>
                )}
              </View>

              <Text style={styles.detailSubline}>
                {detail.schedule.rotations} rotations per cycle
                {detail.schedule.pwm !== null ? ` · PWM ${detail.schedule.pwm}` : ''}
                {detail.schedule.next_run_at ? ` · Next: ${detail.schedule.next_run_at}` : ''}
              </Text>

              {access?.can_configure ? (
                <Action
                  full
                  variant="secondary"
                  disabled={anyPending}
                  onPress={() => openSheet('editSchedule')}
                  testID="bmg-edit-schedule-button">
                  Edit Schedule
                </Action>
              ) : null}
            </View>

            {/* Recent Activity Tabs */}
            <View style={styles.card}>
              <Text style={styles.sectionEyebrow}>RECENT ACTIVITY</Text>
              <View style={styles.activityTabs} accessibilityRole="tablist">
                {(['commands', 'runs', 'batches'] as const).map(tab => {
                  const selected = activityTab === tab;
                  const label = tab === 'commands'
                    ? `Commands (${detail.commands.length})`
                    : tab === 'runs'
                      ? `Runs (${detail.runs.length})`
                      : `Batches (${detail.past_batches.length})`;
                  return (
                    <Pressable
                      key={tab}
                      accessibilityRole="tab"
                      accessibilityState={{ selected }}
                      onPress={() => setActivityTab(tab)}
                      style={[styles.activityTab, selected && styles.activityTabActive]}>
                      <Text style={[styles.activityTabText, selected && styles.activityTabTextActive]}>{label}</Text>
                    </Pressable>
                  );
                })}
              </View>

              {activityTab === 'commands' ? (
                <CommandsList commands={detail.commands} />
              ) : activityTab === 'runs' ? (
                <RunsList runs={detail.runs} />
              ) : (
                <PastBatchesList batches={detail.past_batches} />
              )}
            </View>
          </>
        ) : null}
      </ScrollView>

      {/* Confirm Manual Command Dialog */}
      <ConfirmDialog
        visible={confirmCommand !== null}
        title={confirmCommand === 'stop' ? 'Queue motor stop?' : `Queue ${rotations} ${rotations === 1 ? 'rotation' : 'rotations'}?`}
        message={confirmCommand === 'stop'
          ? 'This queues an immediate stop command for the controller. Verify physical motor stop on site before servicing.'
          : `This queues a manual Run Now command (${rotations} ${rotations === 1 ? 'rotation' : 'rotations'}) for ${detail?.unit.name ?? 'this drum'}. Make sure the drum area is clear.`}
        confirmLabel={confirmCommand === 'stop' ? 'Queue Stop' : 'Queue Run Now'}
        cancelLabel="Cancel"
        destructive={confirmCommand === 'stop'}
        onConfirm={() => { if (confirmCommand) { executeCommand(confirmCommand).catch(() => undefined); } }}
        onCancel={() => setConfirmCommand(null)}
      />

      {/* Start Batch Sheet */}
      <BottomSheet
        visible={sheet === 'startBatch'}
        title="Start compost batch"
        description={`Record a new batch on ${detail?.unit.name ?? 'this drum'} (max ${detail?.unit.drum_capacity_kg ?? '—'} kg).`}
        onClose={closeSheet}
        footer={
          <View style={styles.sheetFooter}>
            <Action full loading={startBatchMutation.isPending} onPress={() => { submitStartBatch().catch(() => undefined); }}>
              Start Batch
            </Action>
            <Action full variant="secondary" disabled={startBatchMutation.isPending} onPress={closeSheet}>Cancel</Action>
          </View>
        }>
        <TextField
          label="Input weight (kg)"
          placeholder="e.g. 12.50"
          keyboardType="decimal-pad"
          value={inputWeight}
          onChangeText={setInputWeight}
          error={sheetError ?? undefined}
          testID="bmg-batch-input-weight"
        />
        <TextField
          label="Notes (optional)"
          placeholder="Feedstock mix or remarks"
          value={batchNotes}
          onChangeText={setBatchNotes}
          multiline
          testID="bmg-batch-input-notes"
        />
      </BottomSheet>

      {/* Release Batch Sheet */}
      <BottomSheet
        visible={sheet === 'releaseBatch'}
        title="Complete batch"
        description={`Finish ${detail?.active_batch?.batch_code ?? 'current batch'} and optionally record output weight.`}
        onClose={closeSheet}
        footer={
          <View style={styles.sheetFooter}>
            <Action full loading={releaseBatchMutation.isPending} onPress={() => { submitReleaseBatch().catch(() => undefined); }}>
              Complete Batch
            </Action>
            <Action full variant="secondary" disabled={releaseBatchMutation.isPending} onPress={closeSheet}>Cancel</Action>
          </View>
        }>
        <TextField
          label="Output weight (kg, optional)"
          placeholder="e.g. 8.20"
          keyboardType="decimal-pad"
          value={outputWeight}
          onChangeText={setOutputWeight}
          error={sheetError ?? undefined}
          testID="bmg-batch-output-weight"
        />
        <TextField
          label="Release notes (optional)"
          placeholder="Compost yield observations"
          value={batchNotes}
          onChangeText={setBatchNotes}
          multiline
        />
      </BottomSheet>

      {/* Cancel Batch Sheet */}
      <BottomSheet
        visible={sheet === 'cancelBatch'}
        title="Cancel active batch"
        description="Voiding this batch records bookkeeping only. Check the controller separately before servicing."
        onClose={closeSheet}
        footer={
          <View style={styles.sheetFooter}>
            <Action full variant="danger" loading={cancelBatchMutation.isPending} onPress={() => { submitCancelBatch().catch(() => undefined); }}>
              Cancel Batch
            </Action>
            <Action full variant="secondary" disabled={cancelBatchMutation.isPending} onPress={closeSheet}>Keep Batch</Action>
          </View>
        }>
        <TextField
          label="Cancellation reason"
          placeholder="Why is this batch being voided?"
          value={cancelReason}
          onChangeText={setCancelReason}
          error={sheetError ?? undefined}
          multiline
          testID="bmg-batch-cancel-reason"
        />
      </BottomSheet>

      {/* Edit Schedule Sheet */}
      <BottomSheet
        visible={sheet === 'editSchedule'}
        title="Edit rotation schedule"
        description="Times use Asia/Manila 24-hour clock (HH:MM). Up to 8 daily runs."
        onClose={closeSheet}
        footer={
          <View style={styles.sheetFooter}>
            <Action full loading={scheduleMutation.isPending} onPress={() => { submitSchedule().catch(() => undefined); }}>
              Save Schedule
            </Action>
            <Action full variant="secondary" disabled={scheduleMutation.isPending} onPress={closeSheet}>Cancel</Action>
          </View>
        }>
        <View style={styles.switchRow}>
          <View style={styles.switchCopy}>
            <Text style={styles.switchLabel}>Automated schedule enabled</Text>
            <Text style={styles.switchHint}>ESP32 applies this on its next poll.</Text>
          </View>
          <Switch value={schedEnabled} onValueChange={setSchedEnabled} />
        </View>

        <View style={styles.schedSection}>
          <Text style={styles.schedLabel}>Scheduled times ({schedTimes.length}/8)</Text>
          <View style={styles.chipRow}>
            {schedTimes.map(slot => (
              <Pressable
                key={slot}
                accessibilityRole="button"
                accessibilityLabel={`Remove ${slot}`}
                onPress={() => removeScheduleTime(slot)}
                style={styles.removableChip}>
                <Text style={styles.timeBadgeText}>{slot}</Text>
                <X size={13} color={theme.brandText} />
              </Pressable>
            ))}
            {schedTimes.length === 0 ? <Text style={styles.helperText}>No times added yet.</Text> : null}
          </View>

          <View style={styles.addTimeRow}>
            <View style={styles.addTimeField}>
              <TextField
                label="Add time (HH:MM)"
                placeholder="e.g. 14:30"
                value={newTimeInput}
                onChangeText={setNewTimeInput}
                autoCapitalize="none"
                autoCorrect={false}
                maxLength={5}
                testID="bmg-schedule-time-input"
              />
            </View>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="Add time"
              onPress={() => addScheduleTime(newTimeInput)}
              style={({ pressed }) => [styles.addTimeBtn, pressed && styles.pressed]}>
              <Plus size={16} color={theme.brandText} />
              <Text style={styles.addTimeBtnText}>Add</Text>
            </Pressable>
          </View>

          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Add quick test time 2 minutes from now"
            onPress={() => addScheduleTime(manilaTimePlusMinutes(serverTime, 2))}
            style={({ pressed }) => [styles.quickChip, pressed && styles.pressed]}>
            <CalendarClock size={14} color={theme.brandText} />
            <Text style={styles.quickChipText}>
              Quick test: +2 min ({manilaTimePlusMinutes(serverTime, 2)})
            </Text>
          </Pressable>
        </View>

        <TextField
          label="Rotations per cycle (1–100)"
          placeholder="7"
          keyboardType="number-pad"
          value={schedRotations}
          onChangeText={setSchedRotations}
          testID="bmg-schedule-rotations-input"
        />
        <TextField
          label="PWM duty (0–255, optional)"
          placeholder="Leave blank for controller default"
          keyboardType="number-pad"
          value={schedPwm}
          onChangeText={setSchedPwm}
          error={sheetError ?? undefined}
          testID="bmg-schedule-pwm-input"
        />
      </BottomSheet>
    </Screen>
  );
}

function CommandsList({ commands }: { commands: BmgCommand[] }) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  if (commands.length === 0) { return <Text style={styles.helperText}>No commands queued yet.</Text>; }
  return (
    <View style={styles.activityList}>
      {commands.map(cmd => (
        <View key={cmd.id} style={styles.activityRow}>
          <View style={styles.activityIcon}>
            {cmd.command === 'stop' ? <Square size={14} color={theme.ink700} /> : <Play size={14} color={theme.brandIcon} />}
          </View>
          <View style={styles.activityCopy}>
            <Text style={styles.activityTitle}>
              {cmd.command === 'stop' ? 'Stop' : `Run Now${cmd.rotations ? ` · ${cmd.rotations} rot` : ''}`} #{cmd.id}
            </Text>
            <Text style={styles.activitySub}>{cmd.created_at ?? '—'}</Text>
            {cmd.error_message ? <Text style={styles.activityErr}>{cmd.error_message}</Text> : null}
          </View>
          <StatusPill tone={statusToneFor(cmd.status)}>{cmd.status}</StatusPill>
        </View>
      ))}
    </View>
  );
}

function RunsList({ runs }: { runs: BmgRun[] }) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  if (runs.length === 0) { return <Text style={styles.helperText}>No completed runs reported yet.</Text>; }
  return (
    <View style={styles.activityList}>
      {runs.map(run => (
        <View key={run.id} style={styles.activityRow}>
          <View style={styles.activityCopy}>
            <Text style={styles.activityTitle}>
              {run.trigger_type} · {run.rotations_completed ?? 0} rotations
            </Text>
            <Text style={styles.activitySub}>{run.occurred_at ?? '—'}</Text>
            {run.error_message ? <Text style={styles.activityErr}>{run.error_message}</Text> : null}
          </View>
          <StatusPill tone={statusToneFor(run.status)}>{run.status}</StatusPill>
        </View>
      ))}
    </View>
  );
}

function PastBatchesList({ batches }: { batches: BmgBatch[] }) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  if (batches.length === 0) { return <Text style={styles.helperText}>No past batches recorded yet.</Text>; }
  return (
    <View style={styles.activityList}>
      {batches.map(batch => (
        <View key={batch.id} style={styles.activityRow}>
          <View style={styles.activityCopy}>
            <Text style={styles.activityTitle}>{batch.batch_code}</Text>
            <Text style={styles.activitySub}>
              In {batch.total_input_weight_kg} kg
              {batch.total_output_weight_kg !== null ? ` · Out ${batch.total_output_weight_kg} kg` : ''}
              {batch.released_at ? ` · ${batch.released_at}` : ''}
            </Text>
          </View>
          <StatusPill tone={statusToneFor(batch.status)}>{batch.status}</StatusPill>
        </View>
      ))}
    </View>
  );
}

const makeStyles = memoizeStyles((theme: Theme) => StyleSheet.create({
  screen: { paddingHorizontal: 18, paddingTop: 16, paddingBottom: 0 },
  content: { flexGrow: 1, paddingBottom: 36, gap: 14 },
  skeletons: { gap: 12 },
  banner: { padding: 12, borderRadius: 12, borderWidth: 1 },
  bannerSuccess: { borderColor: '#176259', backgroundColor: theme.mode === 'dark' ? '#132b28' : '#eef8f6' },
  bannerError: { borderColor: '#a33b3b', backgroundColor: theme.mode === 'dark' ? '#2c1818' : '#fdf2f2' },
  bannerSuccessText: { ...type.body, color: theme.mode === 'dark' ? '#8ce0d4' : '#176259' },
  bannerErrorText: { ...type.body, color: theme.mode === 'dark' ? '#f4a7a7' : '#a33b3b' },
  card: { padding: 16, borderRadius: 18, borderWidth: 1, borderColor: theme.mode === 'dark' ? '#303030' : theme.line, backgroundColor: theme.surface, gap: 12 },
  cardTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  sectionEyebrow: { fontFamily: font.body, fontSize: 9.5, fontWeight: '800', letterSpacing: 1.2, color: theme.ink500 },
  telemetryRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  telemetryPrimary: { fontFamily: font.body, fontSize: 14, fontWeight: '700', color: theme.ink900 },
  onlineText: { color: theme.mode === 'dark' ? '#7dd4c8' : '#176259' },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  infoChip: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 10, paddingVertical: 5, borderRadius: 999, backgroundColor: theme.surfaceWarm },
  infoChipText: { fontFamily: font.body, fontSize: 11, fontWeight: '600', color: theme.ink700 },
  stepperRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  stepperLabel: { fontFamily: font.body, fontSize: 13, fontWeight: '600', color: theme.ink700 },
  stepperControls: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  stepBtn: { width: 40, height: 40, borderRadius: 12, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surfaceWarm, alignItems: 'center', justifyContent: 'center' },
  stepperValue: { minWidth: 26, textAlign: 'center', fontFamily: font.display, fontSize: 18, fontWeight: '700', color: theme.ink900 },
  buttonRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  flexAction: { flex: 1 },
  stopAction: { minWidth: 96 },
  helperText: { ...type.body, fontSize: 12, lineHeight: 18, color: theme.ink500 },
  batchHeader: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  batchCode: { fontFamily: font.display, fontSize: 15, fontWeight: '700', color: theme.ink900 },
  detailLine: { fontFamily: font.body, fontSize: 13, fontWeight: '600', color: theme.ink900 },
  detailSubline: { fontFamily: font.body, fontSize: 12, color: theme.ink500, lineHeight: 18 },
  timeBadge: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 10, paddingVertical: 6, borderRadius: 10, backgroundColor: theme.brand50 },
  removableChip: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 10, paddingVertical: 7, borderRadius: 10, backgroundColor: theme.brand50 },
  timeBadgeText: { fontFamily: font.body, fontSize: 12, fontWeight: '700', color: theme.brandText },
  activityTabs: { flexDirection: 'row', gap: 6, padding: 4, borderRadius: 12, backgroundColor: theme.surfaceWarm },
  activityTab: { flex: 1, minHeight: 36, alignItems: 'center', justifyContent: 'center', borderRadius: 9, paddingHorizontal: 6 },
  activityTabActive: { backgroundColor: theme.surface, borderWidth: 1, borderColor: theme.mode === 'dark' ? '#303030' : theme.line },
  activityTabText: { fontFamily: font.body, fontSize: 11, fontWeight: '700', color: theme.ink500 },
  activityTabTextActive: { color: theme.brandText },
  activityList: { gap: 10 },
  activityRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingTop: 10, borderTopWidth: 1, borderTopColor: theme.mode === 'dark' ? '#303030' : theme.line },
  activityIcon: { width: 30, height: 30, borderRadius: 10, backgroundColor: theme.surfaceWarm, alignItems: 'center', justifyContent: 'center' },
  activityCopy: { flex: 1, minWidth: 0, gap: 2 },
  activityTitle: { fontFamily: font.body, fontSize: 13, fontWeight: '700', color: theme.ink900 },
  activitySub: { fontFamily: font.body, fontSize: 11, color: theme.ink500 },
  activityErr: { fontFamily: font.body, fontSize: 11, color: '#a33b3b' },
  sheetFooter: { gap: 8 },
  switchRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 12, paddingVertical: 6 },
  switchCopy: { flex: 1 },
  switchLabel: { fontFamily: font.body, fontSize: 13, fontWeight: '700', color: theme.ink900 },
  switchHint: { fontFamily: font.body, fontSize: 11, color: theme.ink500, marginTop: 2 },
  schedSection: { gap: 10, marginTop: 8 },
  schedLabel: { fontFamily: font.body, fontSize: 11, fontWeight: '700', color: theme.ink700 },
  addTimeRow: { flexDirection: 'row', alignItems: 'flex-end', gap: 8 },
  addTimeField: { flex: 1 },
  addTimeBtn: { height: 46, paddingHorizontal: 14, borderRadius: 12, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surfaceWarm, flexDirection: 'row', alignItems: 'center', gap: 4 },
  addTimeBtnText: { fontFamily: font.body, fontSize: 12, fontWeight: '700', color: theme.brandText },
  quickChip: { flexDirection: 'row', alignItems: 'center', gap: 6, alignSelf: 'flex-start', paddingHorizontal: 12, paddingVertical: 8, borderRadius: 10, backgroundColor: theme.brand50 },
  quickChipText: { fontFamily: font.body, fontSize: 11.5, fontWeight: '700', color: theme.brandText },
  pressed: { opacity: 0.72 },
  disabled: { opacity: 0.45 },
}));
