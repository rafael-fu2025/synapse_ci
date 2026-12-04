import React from 'react';
import { Text, TextInput } from 'react-native';
import { act, create, type ReactTestRenderer } from 'react-test-renderer';
import { Action } from '../src/components/Action';
import { ConfirmDialog } from '../src/components/ConfirmDialog';
import { BmgUnitsScreen } from '../src/features/bmg/screens/BmgUnitsScreen';
import { BmgUnitDetailScreen } from '../src/features/bmg/screens/BmgUnitDetailScreen';
import {
  useBmgUnit,
  useBmgUnits,
  useCancelBmgBatch,
  useReleaseBmgBatch,
  useSaveBmgSchedule,
  useSendBmgCommand,
  useStartBmgBatch,
} from '../src/features/bmg/hooks';
import { useWorkspace } from '../src/features/workspace/WorkspaceContext';

const mockNavigate = jest.fn();
const mockGoBack = jest.fn();
const mockRegisterSubmission = jest.fn(() => jest.fn());

jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({ navigate: mockNavigate, goBack: mockGoBack }),
  useRoute: () => ({ params: { id: 3 } }),
}));
jest.mock('../src/features/workspace/WorkspaceContext', () => ({
  useWorkspace: jest.fn(),
}));
jest.mock('../src/features/workspace/WorkspaceHeaderActions', () => ({
  WorkspaceHeaderActions: ({ children }: { children?: React.ReactNode }) => children ?? null,
}));
jest.mock('../src/features/bmg/hooks', () => ({
  bmgErrorMessage: (err: unknown, fallback = 'Error') => (err instanceof Error ? err.message : fallback),
  useBmgUnits: jest.fn(),
  useBmgUnit: jest.fn(),
  useSendBmgCommand: jest.fn(),
  useSaveBmgSchedule: jest.fn(),
  useStartBmgBatch: jest.fn(),
  useReleaseBmgBatch: jest.fn(),
  useCancelBmgBatch: jest.fn(),
}));
jest.mock('../src/theme/ThemeProvider', () => ({
  useTheme: () => ({ theme: jest.requireActual('../src/theme/tokens').lightTheme }),
}));
jest.mock('react-native-safe-area-context', () => ({
  SafeAreaView: jest.requireActual('react-native').View,
  useSafeAreaInsets: () => ({ top: 0, right: 0, bottom: 0, left: 0 }),
}));
jest.mock('lucide-react-native', () => new Proxy({}, { get: () => () => null }));
jest.mock('../src/lib/useKeyboardVisible', () => ({ useKeyboardVisible: () => false }));

const SAMPLE_UNITS_RESPONSE = {
  data: [
    {
      unit: { id: 3, unit_code: 'BMG-03', name: 'Bioreactor Drum 3', status: 'active', drum_capacity_kg: '50.00', updated_at: '2026-12-04 06:00:00' },
      schedule: { version: 4, enabled: true, timezone: 'Asia/Manila', times: ['08:00', '16:00'], rotations: 5, pwm: 220, direction: 'forward', next_run_at: '2026-12-04 08:00:00' },
      device: {
        id: 9, chip_mac: 'b8:1f:3f:d7:ec:18', firmware_version: 'bmg-motor-1.0.0', status: 'active',
        last_seen_at: '2026-12-04 06:30:00', seconds_since_seen: 12, is_online: true, rtc_valid: true, applied_schedule_version: 4,
      },
      active_batch: null,
      hardware_enabled: true,
    },
  ],
  meta: {
    stats: { total: 1, active: 1, maintenance: 0, bound: 1, online: 1, active_batches: 0 },
    access: { can_manage: true, can_cancel_batch: true, can_configure: true, can_hardware: true, hardware_enabled: true },
    server_time: '2026-12-04 06:30:12',
  },
};

const SAMPLE_DETAIL_RESPONSE = {
  data: {
    unit: SAMPLE_UNITS_RESPONSE.data[0].unit,
    schedule: SAMPLE_UNITS_RESPONSE.data[0].schedule,
    device: SAMPLE_UNITS_RESPONSE.data[0].device,
    hardware_enabled: true,
    active_batch: null,
    past_batches: [],
    commands: [{ id: 14, command: 'run_now', rotations: 3, status: 'completed', error_message: null, created_at: '2026-12-04 06:15:00', expires_at: null, acknowledged_at: '2026-12-04 06:15:04' }],
    runs: [],
  },
  meta: {
    access: SAMPLE_UNITS_RESPONSE.meta.access,
    server_time: '2026-12-04 06:30:12',
  },
};

let renderer: ReactTestRenderer | undefined;
const sendCommandAsync = jest.fn();
const saveScheduleAsync = jest.fn();
const startBatchAsync = jest.fn();
const releaseBatchAsync = jest.fn();
const cancelBatchAsync = jest.fn();

function hasText(text: string) {
  return renderer!.root.findAllByType(Text).some(node => {
    const value = Array.isArray(node.props.children) ? node.props.children.join('') : String(node.props.children ?? '');
    return value.includes(text);
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  jest.mocked(useWorkspace).mockReturnValue({
    activeUnit: {
      unit: 'facilities',
      label: 'BMG Facilities',
      can_manage: true,
      features: { team_board: true, my_tasks: true, team_chat: true, team_calendar: true, bmg_operations: true },
    },
    registerSubmission: mockRegisterSubmission,
  } as unknown as ReturnType<typeof useWorkspace>);
  jest.mocked(useBmgUnits).mockReturnValue({
    data: SAMPLE_UNITS_RESPONSE,
    isLoading: false,
    isError: false,
    error: null,
    eligible: true,
    refetch: jest.fn(),
  } as unknown as ReturnType<typeof useBmgUnits>);
  jest.mocked(useBmgUnit).mockReturnValue({
    data: SAMPLE_DETAIL_RESPONSE,
    isLoading: false,
    isError: false,
    error: null,
    eligible: true,
    refetch: jest.fn(),
  } as unknown as ReturnType<typeof useBmgUnit>);
  sendCommandAsync.mockResolvedValue({ data: { command_id: 15, status: 'pending' }, message: 'Command #15 queued.' });
  saveScheduleAsync.mockResolvedValue({ data: { schedule: SAMPLE_DETAIL_RESPONSE.data.schedule }, message: 'Schedule saved.' });
  startBatchAsync.mockResolvedValue({ data: { id: 5, batch_code: 'BATCH-2026-TEST' }, message: 'Batch started.' });
  jest.mocked(useSendBmgCommand).mockReturnValue({ mutateAsync: sendCommandAsync, isPending: false } as unknown as ReturnType<typeof useSendBmgCommand>);
  jest.mocked(useSaveBmgSchedule).mockReturnValue({ mutateAsync: saveScheduleAsync, isPending: false } as unknown as ReturnType<typeof useSaveBmgSchedule>);
  jest.mocked(useStartBmgBatch).mockReturnValue({ mutateAsync: startBatchAsync, isPending: false } as unknown as ReturnType<typeof useStartBmgBatch>);
  jest.mocked(useReleaseBmgBatch).mockReturnValue({ mutateAsync: releaseBatchAsync, isPending: false } as unknown as ReturnType<typeof useReleaseBmgBatch>);
  jest.mocked(useCancelBmgBatch).mockReturnValue({ mutateAsync: cancelBatchAsync, isPending: false } as unknown as ReturnType<typeof useCancelBmgBatch>);
});

afterEach(() => {
  act(() => { renderer?.unmount(); });
  renderer = undefined;
});

it('renders BMG fleet status and navigates to drum detail on unit tap', async () => {
  await act(async () => { renderer = create(<BmgUnitsScreen />); });
  expect(hasText('BMG Operations')).toBe(true);
  expect(hasText('Bioreactor Drum 3')).toBe(true);
  expect(hasText('Online · 12s ago')).toBe(true);
  expect(hasText('bmg-motor-1.0.0')).toBe(true);

  const card = renderer!.root.findAll(node => node.props.testID === 'bmg-unit-card-3' && typeof node.props.onPress === 'function')[0];
  act(() => card.props.onPress());
  expect(mockNavigate).toHaveBeenCalledWith('BmgUnitDetail', { id: 3 });
});

it('requires confirmation before queueing Run Now with expected_version', async () => {
  await act(async () => { renderer = create(<BmgUnitDetailScreen />); });
  expect(hasText('Bioreactor Drum 3')).toBe(true);
  expect(hasText('Schedule synced (v4)')).toBe(true);

  const runBtn = renderer!.root.findAllByType(Action).find(node => node.props.testID === 'bmg-run-now-button')!;
  act(() => runBtn.props.onPress());
  expect(sendCommandAsync).not.toHaveBeenCalled();

  const dialog = renderer!.root.findByType(ConfirmDialog);
  expect(dialog.props.visible).toBe(true);
  await act(async () => { await dialog.props.onConfirm(); });

  expect(sendCommandAsync).toHaveBeenCalledWith({
    command: 'run_now',
    rotations: 3,
    expected_version: 4,
  });
  expect(hasText('Command #15 queued.')).toBe(true);
});

it('opens Start Batch sheet and submits input weight', async () => {
  await act(async () => { renderer = create(<BmgUnitDetailScreen />); });
  const startBtn = renderer!.root.findAllByType(Action).find(node => node.props.testID === 'bmg-start-batch-button')!;
  act(() => startBtn.props.onPress());

  const weightInput = renderer!.root.findAllByType(TextInput).find(node => node.props.testID === 'bmg-batch-input-weight')!;
  act(() => weightInput.props.onChangeText('15.5'));

  const submitBtn = renderer!.root.findAllByType(Action).find(node => node.props.children === 'Start Batch')!;
  await act(async () => { await submitBtn.props.onPress(); });

  expect(startBatchAsync).toHaveBeenCalledWith({
    input_weight_kg: '15.5',
    notes: null,
  });
  expect(hasText('Batch started.')).toBe(true);
});
