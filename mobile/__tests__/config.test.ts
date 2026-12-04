import { resolveApiBaseUrl } from '../src/lib/apiConfig';
import { CONNECTION_PROFILES, normalizeLanServerUrl, resolveLanApiBaseUrl } from '../src/features/connection/profiles';

jest.mock('react-native-config', () => ({
  __esModule: true,
  default: { API_BASE_URL: 'https://api.example.test/' },
}));

describe('API configuration', () => {
  it.each([undefined, '', '   '])('uses USB loopback in development without an explicit URL (%s)', value => {
    expect(resolveApiBaseUrl(value, true)).toBe('http://127.0.0.1:8080');
  });

  it.each([
    ['http://127.0.0.1:8080/', 'http://127.0.0.1:8080'],
    [' http://10.0.2.2:8080/// ', 'http://10.0.2.2:8080'],
    ['http://172.16.153.237:8080', 'http://172.16.153.237:8080'],
    ['http://[::1]:8080/', 'http://[::1]:8080'],
    ['https://api.example.test/portal/', 'https://api.example.test/portal'],
  ])('normalizes an explicit development URL %s', (value, expected) => {
    expect(resolveApiBaseUrl(value, true)).toBe(expected);
  });

  it.each([
    '172.16.153.237:8080',
    'ftp://api.example.test',
    'not a URL',
    'http://user:password@api.example.test',
    'http://api.example.test?token=secret',
    'http://api.example.test#fragment',
  ])('rejects invalid configuration rather than silently contacting another server (%s)', value => {
    expect(() => resolveApiBaseUrl(value, true)).toThrow('API_BASE_URL');
  });

  it.each([undefined, '', 'http://127.0.0.1:8080', 'http://api.example.test'])('rejects unsafe release configuration (%s)', value => {
    expect(() => resolveApiBaseUrl(value, false)).toThrow('API_BASE_URL');
  });

  it('accepts an explicit HTTPS API in release builds', () => {
    expect(resolveApiBaseUrl('https://api.example.test/', false)).toBe('https://api.example.test');
  });

  it('uses the native compiled environment value', () => {
    const { config } = require('../src/lib/config');
    expect(config.apiBaseUrl).toBe('https://api.example.test');
  });
});

describe('LAN server profiles and dynamic URL validation', () => {
  it('keeps University and Home presets and adds Mobile preset', () => {
    expect(CONNECTION_PROFILES).toEqual([
      { id: 'university', label: 'University', apiBaseUrl: 'http://172.16.153.237:8080' },
      { id: 'home', label: 'Home', apiBaseUrl: 'http://192.168.1.11:8080' },
      { id: 'mobile', label: 'Mobile', apiBaseUrl: 'http://10.251.192.252:8080' },
    ]);
  });

  it.each([
    ['10.251.192.252', 'http://10.251.192.252:8080'],
    ['10.251.192.252:8080', 'http://10.251.192.252:8080'],
    [' http://192.168.43.1:9000/ ', 'http://192.168.43.1:9000'],
    ['http://172.16.0.5:8080', 'http://172.16.0.5:8080'],
  ])('normalizes custom private LAN input %s to %s', (input, expected) => {
    expect(normalizeLanServerUrl(input)).toBe(expected);
    expect(resolveLanApiBaseUrl(expected)).toBe(expected);
  });

  it.each([
    '',
    'https://10.251.192.252:8080',
    'http://8.8.8.8:8080',
    'http://127.0.0.1:8080',
    'http://172.15.0.1:8080',
    'http://172.32.0.1:8080',
    'http://192.169.1.1:8080',
    'http://10.251.192.252:8080/api',
    'http://user:pass@10.251.192.252:8080',
    'http://10.251.192.252.example.invalid:8080',
  ])('rejects non-private or malformed custom LAN input (%s)', value => {
    expect(() => normalizeLanServerUrl(value)).toThrow();
    expect(() => resolveLanApiBaseUrl(value)).toThrow();
  });
});
