export const CONNECTION_PROFILES = [
  { id: 'university', label: 'University', apiBaseUrl: 'http://172.16.153.237:8080' },
  { id: 'home', label: 'Home', apiBaseUrl: 'http://192.168.1.11:8080' },
  { id: 'mobile', label: 'Mobile', apiBaseUrl: 'http://10.251.192.252:8080' },
] as const;

export type BuiltInConnectionProfile = typeof CONNECTION_PROFILES[number];
export type BuiltInConnectionProfileId = BuiltInConnectionProfile['id'];
export type ConnectionProfile = {
  id: string;
  label: string;
  apiBaseUrl: string;
  custom?: boolean;
};
export type ConnectionProfileId = string;

export const CUSTOM_PROFILE_ID_PREFIX = 'custom-';
const CUSTOM_PROFILE_ID_PATTERN = /^custom-[a-z0-9-]{4,48}$/i;
const IPV4_PATTERN = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/;
const CANONICAL_LAN_URL_PATTERN = /^http:\/\/(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}):(\d{1,5})$/;
const DEFAULT_LAN_PORT = 8080;

export function isCustomProfileId(id: unknown): id is string {
  return typeof id === 'string' && CUSTOM_PROFILE_ID_PATTERN.test(id);
}

export function isPrivateIpv4(host: string): boolean {
  const match = IPV4_PATTERN.exec(host);
  if (!match) { return false; }
  const octets = match.slice(1);
  if (octets.some(part => part.length > 1 && part.startsWith('0'))) { return false; }
  const [a, b, c, d] = octets.map(Number);
  if (a > 255 || b > 255 || c > 255 || d > 255) { return false; }
  return a === 10 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168);
}

export function normalizeLanServerUrl(raw: string): string {
  const trimmed = raw.trim();
  if (!trimmed) {
    throw new Error('Enter a private LAN server IP or URL (e.g. http://10.251.192.252:8080).');
  }
  const withScheme = trimmed.includes('://') ? trimmed : `http://${trimmed}`;
  let parsed: URL;
  try { parsed = new URL(withScheme); }
  catch { throw new Error('Enter a valid private LAN URL (e.g. http://10.251.192.252:8080).'); }
  if (parsed.protocol !== 'http:') {
    throw new Error('LAN test servers must use http:// with a private IP address.');
  }
  if (parsed.username || parsed.password || parsed.search || parsed.hash || (parsed.pathname && parsed.pathname !== '/')) {
    throw new Error('Enter only the server address and port (e.g. http://10.251.192.252:8080).');
  }
  if (!isPrivateIpv4(parsed.hostname)) {
    throw new Error('Only private LAN IPv4 addresses (10.x.x.x, 172.16–31.x.x, 192.168.x.x) are allowed.');
  }
  const port = parsed.port === '' ? DEFAULT_LAN_PORT : Number(parsed.port);
  if (!Number.isInteger(port) || port < 1 || port > 65535) {
    throw new Error('Enter a valid port between 1 and 65535.');
  }
  return `http://${parsed.hostname}:${port}`;
}

export function normalizeCustomProfileLabel(raw: string, apiBaseUrl: string): string {
  const cleaned = raw.trim().replace(/\s+/g, ' ').slice(0, 40);
  if (cleaned.length > 0) { return cleaned; }
  const host = apiBaseUrl.replace(/^http:\/\//, '').split(':')[0];
  return `Custom (${host})`;
}

export function mergeConnectionProfiles(customProfiles: readonly ConnectionProfile[] = []): ConnectionProfile[] {
  const seen = new Set<string>(CONNECTION_PROFILES.map(profile => profile.id));
  const merged: ConnectionProfile[] = [...CONNECTION_PROFILES];
  for (const profile of customProfiles) {
    if (!seen.has(profile.id)) {
      seen.add(profile.id);
      merged.push(profile);
    }
  }
  return merged;
}

export function findConnectionProfile(
  id: unknown,
  customProfiles: readonly ConnectionProfile[] = [],
): ConnectionProfile | null {
  if (typeof id !== 'string') { return null; }
  const builtIn = CONNECTION_PROFILES.find(profile => profile.id === id);
  if (builtIn) { return builtIn; }
  return customProfiles.find(profile => profile.id === id) ?? null;
}

export function resolveLanApiBaseUrl(value: string): string {
  const builtIn = CONNECTION_PROFILES.find(item => item.apiBaseUrl === value);
  if (builtIn) { return builtIn.apiBaseUrl; }
  const match = CANONICAL_LAN_URL_PATTERN.exec(value);
  if (!match) {
    throw new Error('Choose an approved LAN server or enter a valid private network IP.');
  }
  const port = Number(match[2]);
  if (!isPrivateIpv4(match[1]) || !Number.isInteger(port) || port < 1 || port > 65535 || String(port) !== match[2]) {
    throw new Error('Choose an approved LAN server or enter a valid private network IP.');
  }
  return value;
}
