import React from 'react';
import { Image, Text } from 'react-native';
import { act, create, ReactTestRenderer } from 'react-test-renderer';
import { ProfileHomeScreen } from '../src/features/profile/screens/ProfileHomeScreen';

jest.mock('../src/lib/config', () => ({ config: { apiBaseUrl: 'https://api.test', lanTest: false } }));
jest.mock('../src/lib/keychain', () => ({ getRefreshToken: jest.fn(), setRefreshToken: jest.fn() }));
jest.mock('@tanstack/react-query', () => ({ useQuery: () => ({ data: { entitlements: { staff_queue_units: [] } } }) }));
jest.mock('@react-navigation/native', () => ({ useNavigation: () => ({ navigate: mockNavigate }) }));
jest.mock('../src/api/endpoints/me', () => ({ me: jest.fn() }));
jest.mock('../src/features/profile/hooks', () => ({ useHealthSummary: () => ({ isError: false }) }));
jest.mock('../src/store/auth', () => ({
  useAuth: () => ({ user: { id: 1, tenant_id: 1, name: 'Test Student', role: 'student', identifier: 'TEST-1', avatar_initials: 'TS' } }),
}));
jest.mock('../src/theme/ThemeProvider', () => ({ useTheme: () => ({ theme: jest.requireActual('../src/theme/tokens').lightTheme }) }));
jest.mock('react-native-safe-area-context', () => ({ SafeAreaView: jest.requireActual('react-native').View }));
jest.mock('react-native-linear-gradient', () => jest.requireActual('react-native').View);
jest.mock('react-native-svg', () => ({ SvgXml: () => null }));
jest.mock('lucide-react-native', () => ({
  Building2: () => null, CalendarDays: () => null, ChevronRight: () => null,
  CircleCheck: () => null, FileHeart: () => null, HeartPulse: () => null, RefreshCw: () => null,
  Settings: () => null, IdCard: () => null, TriangleAlert: () => null, ArrowLeft: () => null,
}));

const mockNavigate = jest.fn();
let renderer: ReactTestRenderer | undefined;

beforeEach(() => {
  jest.clearAllMocks();
});
afterEach(() => {
  act(() => renderer?.unmount());
  renderer = undefined;
});

it('renders initials avatar on Profile without a photo upload camera button', () => {
  act(() => { renderer = create(<ProfileHomeScreen />); });
  expect(renderer!.root.findAllByType(Image)).toHaveLength(0);
  expect(renderer!.root.findAllByType(Text).some(node => node.props.children === 'TS')).toBe(true);
  const camera = renderer!.root.findAll(node => node.props.accessibilityLabel === 'Change profile photo');
  expect(camera).toHaveLength(0);
  expect(mockNavigate).not.toHaveBeenCalled();
});
