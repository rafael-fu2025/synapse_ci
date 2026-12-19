import React from 'react';
import { Text } from 'react-native';
import { act, create, ReactTestRenderer } from 'react-test-renderer';
import { notificationDestination } from '../src/features/notifications/targets';
import { pushNavigationIntent } from '../src/features/workspace/navigationIntent';
import { ticketPresentation } from '../src/features/queue/components/QueueTicketCard';
import { CallSlipsScreen } from '../src/features/guidance/screens/CallSlipsScreen';

const mockGoBack = jest.fn();
const mockMutate = jest.fn();
const mockRefetch = jest.fn(() => Promise.resolve());

jest.mock('../src/lib/useReducedMotion', () => ({ useReducedMotion: () => true }));
jest.mock('react-native-safe-area-context', () => ({ SafeAreaView: jest.requireActual('react-native').View }));
jest.mock('react-native-linear-gradient', () => jest.requireActual('react-native').View);
jest.mock('lucide-react-native', () => ({
  ArrowLeft: () => null,
  CalendarClock: () => null,
  ChevronLeft: () => null,
  ListChecks: () => null,
  Ticket: () => null,
  UserCheck: () => null,
}));
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({ goBack: mockGoBack }),
  useRoute: () => ({ params: { highlightId: 7 } }),
}));
jest.mock('../src/theme/ThemeProvider', () => {
  const { lightTheme } = jest.requireActual('../src/theme/tokens');
  return { useTheme: () => ({ theme: lightTheme }) };
});
jest.mock('../src/store/auth', () => ({
  useAuth: () => ({ user: { id: 10, role: 'student', name: 'Maya Student' } }),
}));
jest.mock('../src/features/guidance/hooks', () => ({
  useGuidanceDashboard: () => ({
    isLoading: false,
    isError: false,
    isFetching: false,
    isRefetching: false,
    fetchStatus: 'idle',
    refetch: mockRefetch,
    data: {
      data: {
        person_id: 42,
        tenant_id: 1,
        surface: 'mobile_student',
        call_slips: [
          {
            id: 7,
            person_id: 42,
            call_slip_number: 'CS-20261207-0001',
            call_date: '2026-12-08',
            call_time: '10:30:00',
            purpose: 'personal_counseling',
            purpose_other: null,
            attendance_status: 'pending',
            acknowledged_at: null,
            attended_at: null,
            issuing_counselor_user_id: 3,
            counselor_name: 'Guidance Counselor',
          },
        ],
        referrals: [
          {
            id: 99,
            referral_code: 'REF-2026-0099',
            target_module: 'guidance',
            status: 'acknowledged',
            created_at: '2026-12-07 09:00:00',
          },
        ],
      },
    },
  }),
  useAcknowledgeCallSlip: () => ({
    isPending: false,
    variables: undefined,
    mutate: mockMutate,
  }),
}));

describe('Guidance Call Slips & Journey Mobile Parity (P4 + P6)', () => {
  let renderer: ReactTestRenderer | undefined;

  beforeEach(() => {
    jest.clearAllMocks();
  });

  afterEach(() => {
    if (renderer) {
      act(() => { renderer!.unmount(); });
      renderer = undefined;
    }
  });

  it('routes call_slip notifications and push payloads to CallSlips', () => {
    expect(notificationDestination({
      id: 1,
      title: 'Guidance Call Slip',
      message: 'You have an official Guidance Call Slip awaiting acknowledgment.',
      created_at: '2026-12-07 08:00:00',
      read_at: null,
      target: { kind: 'call_slip', id: 7 },
    })).toEqual({ kind: 'call_slip', id: 7 });

    expect(pushNavigationIntent({
      data: { type: 'guidance_call_slip_issued', id: '7' },
    })).toEqual({ kind: 'call_slip', id: 7 });
  });

  it('shows skip_until hold deadline on skipped queue tickets and falls back cleanly', () => {
    const withDeadline = ticketPresentation({
      unit: 'clinic',
      ticket_code: 'C-005',
      status: 'skipped',
      priority: 'routine',
      position: null,
      people_ahead: null,
      estimated_wait_minutes: null,
      skip_until: '2026-12-07 10:45:00',
    });
    expect(withDeadline.wait).toContain('Until ');

    const withoutDeadline = ticketPresentation({
      unit: 'clinic',
      ticket_code: 'C-005',
      status: 'skipped',
      priority: 'routine',
      position: null,
      people_ahead: null,
      estimated_wait_minutes: null,
    });
    expect(withoutDeadline.wait).toBe('Ask reception');
  });

  it('renders scheduled call slips as read-only notices alongside neutral referral status', () => {
    act(() => { renderer = create(<CallSlipsScreen />); });
    const allText = renderer!.root
      .findAllByType(Text)
      .map(node => React.Children.toArray(node.props.children).join(''));

    expect(allText).toContain('CS-20261207-0001');
    expect(allText).toContain('Personal Counseling');
    expect(allText).toContain('Scheduled');
    expect(allText).toContain('REF-2026-0099');
    expect(allText).toContain('Acknowledged — preparing next step');
    expect(allText.some(t => t.includes('Official schedule notice'))).toBe(true);

    const ackButton = renderer!.root.findAll(
      node => typeof node.props.onPress === 'function' && node.props.accessibilityRole === 'button',
    ).find(node =>
      node.findAllByType(Text).some(child => React.Children.toArray(child.props.children).join('') === 'Acknowledge receipt'),
    );
    expect(ackButton).toBeUndefined();
    expect(mockMutate).not.toHaveBeenCalled();
  });
});
