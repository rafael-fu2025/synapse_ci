import React from 'react';
import { Image, View } from 'react-native';
import { act, create, ReactTestRenderer } from 'react-test-renderer';
import { SvgXml } from 'react-native-svg';
import { ProfileCard } from '../src/components/ProfileCard';
import { LEVIN7_ART } from '../src/assets/brand/levin7Art';
import { isProfileCardLogoAsset } from '../src/api/endpoints/branding';

jest.mock('../src/lib/config', () => ({ config: { apiBaseUrl: 'https://api.test', lanTest: false } }));
jest.mock('../src/lib/keychain', () => ({ getRefreshToken: jest.fn(), setRefreshToken: jest.fn() }));
jest.mock('../src/theme/ThemeProvider', () => ({
  useTheme: () => ({ theme: jest.requireActual('../src/theme/tokens').lightTheme }),
}));
jest.mock('react-native-linear-gradient', () => jest.requireActual('react-native').View);
jest.mock('react-native-svg', () => ({
  SvgXml: jest.fn(() => null),
}));
jest.mock('lucide-react-native', () => ({
  IdCard: () => null,
  TriangleAlert: () => null,
}));

const baseProps = {
  caption: 'Student Profile',
  name: 'Juan Dela Cruz',
  idNumber: '2026-00142',
  rows: [{ label: 'Email', value: 'juan@foundationu.com' }],
};

let renderer: ReactTestRenderer | undefined;

beforeEach(() => {
  jest.clearAllMocks();
});

afterEach(() => {
  act(() => renderer?.unmount());
  renderer = undefined;
});

function triggerLayout(root: ReactTestRenderer['root'], height = 228) {
  const card = root.findAllByType(View).find(node => typeof node.props.onLayout === 'function');
  expect(card).toBeDefined();
  act(() => {
    card!.props.onLayout({ nativeEvent: { layout: { height } } });
  });
}

it('renders bundled LEVIN7_ART by default when no dynamic logo is provided', () => {
  act(() => {
    renderer = create(<ProfileCard {...baseProps} />);
  });
  triggerLayout(renderer!.root);

  const svg = renderer!.root.findByType(SvgXml);
  expect(svg.props.xml).toBe(LEVIN7_ART);
  expect(renderer!.root.findAllByType(Image)).toHaveLength(0);
});

it('renders a dynamic custom SVG logo with its intrinsic aspect ratio', () => {
  const customXml = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 200"><rect width="400" height="200" fill="white"/></svg>';
  act(() => {
    renderer = create(
      <ProfileCard
        {...baseProps}
        logo={{ kind: 'svg', xml: customXml, width: 400, height: 200 }}
      />,
    );
  });
  triggerLayout(renderer!.root, 200);

  const svg = renderer!.root.findByType(SvgXml);
  expect(svg.props.xml).toBe(customXml);
  expect(svg.props.height).toBeCloseTo(144);
  expect(svg.props.width).toBeCloseTo(288);
});

it('renders a dynamic raster PNG logo via Image instead of SvgXml', () => {
  const uri = 'data:image/png;base64,iVBORw0KGgo=';
  act(() => {
    renderer = create(
      <ProfileCard
        {...baseProps}
        logo={{ kind: 'raster', uri, width: 300, height: 150 }}
      />,
    );
  });
  triggerLayout(renderer!.root, 200);

  const img = renderer!.root.findByType(Image);
  expect(img.props.source).toEqual({ uri });
  expect(img.props.style).toEqual({ width: 288, height: 144 });
  expect(renderer!.root.findAllByType(SvgXml)).toHaveLength(0);
});

it('validates ProfileCardLogoAsset shapes strictly', () => {
  expect(isProfileCardLogoAsset({ kind: 'svg', xml: '<svg></svg>', width: 100, height: 100 })).toBe(true);
  expect(isProfileCardLogoAsset({ kind: 'raster', uri: 'data:image/png;base64,abc', width: 100, height: 100 })).toBe(true);
  expect(isProfileCardLogoAsset({ entitlements: { staff_queue_units: [] } })).toBe(false);
  expect(isProfileCardLogoAsset({ kind: 'raster', uri: 'https://evil.example/a.png', width: 100, height: 100 })).toBe(false);
  expect(isProfileCardLogoAsset(null)).toBe(false);
});
