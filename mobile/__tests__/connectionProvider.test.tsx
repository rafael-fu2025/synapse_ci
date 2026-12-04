import React from 'react';
import { act, create, ReactTestRenderer } from 'react-test-renderer';
import {
  __resetClientForTests, getApiRuntime, SessionChangedError,
} from '../src/api/client';
import { ConnectionProvider } from '../src/features/connection/ConnectionProvider';
import { useOptionalConnection } from '../src/features/connection/ConnectionContext';
import { CONNECTION_PROFILES } from '../src/features/connection/profiles';
import {
  credentialBindingFor, newSavedConnection, readCustomProfiles, readSavedConnection,
  resolveSavedConnectionProfile, writeCustomProfiles, writeSavedConnection, type SavedConnection,
} from '../src/features/connection/storage';
import { bindRuntimeApiBaseUrl } from '../src/lib/config';
import { bindCredentialStorage, clearLanRefreshToken } from '../src/lib/keychain';
import { clearUnownedPushScope } from '../src/lib/push/scope';
import { setNavigationIntentOwner } from '../src/features/workspace/navigationIntent';
import { secureClientNonce } from '../src/lib/secureNonce';

jest.mock('../src/lib/config', () => ({
  config: { lanTest: true }, bindRuntimeApiBaseUrl: jest.fn(),
}));
jest.mock('../src/lib/keychain', () => ({
  bindCredentialStorage: jest.fn(), clearLanRefreshToken: jest.fn(), getRefreshToken: jest.fn(),
}));
jest.mock('../src/lib/push/registration', () => ({
  capturePushCleanup: () => Object.assign(() => Promise.resolve(), { clearScope: Promise.resolve() }),
}));
jest.mock('../src/lib/push/scope', () => ({ clearUnownedPushScope: jest.fn() }));
jest.mock('../src/features/connection/storage', () => ({
  credentialBindingFor: jest.fn(), newSavedConnection: jest.fn(),
  readCustomProfiles: jest.fn(), readSavedConnection: jest.fn(),
  resolveSavedConnectionProfile: jest.fn(),
  writeCustomProfiles: jest.fn(), writeSavedConnection: jest.fn(),
}));
jest.mock('../src/lib/secureNonce', () => ({
  secureClientNonce: jest.fn(() => '22222222-2222-4222-8222-222222222222'),
}));
jest.mock('lucide-react-native', () => new Proxy({}, { get: () => () => null }));
jest.mock('../src/features/workspace/navigationIntent', () => ({
  clearNavigationIntents: jest.fn(), setNavigationIntentOwner: jest.fn(),
}));
jest.mock('../src/components/Action', () => ({ Action: () => null }));
jest.mock('../src/components/Screen', () => ({ Screen: jest.requireActual('react-native').View }));
jest.mock('../src/theme/ThemeProvider', () => ({
  useTheme: () => ({ theme: jest.requireActual('../src/theme/tokens').lightTheme }),
}));

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>(yes => { resolve = yes; });
  return { promise, resolve };
}
function saved(profileId: SavedConnection['profileId'] = 'university'): SavedConnection {
  return { version: 1, profileId, generation: '11111111-1111-4111-8111-111111111111', phase: 'ready', session: 'active' };
}

let renderer: ReactTestRenderer | undefined;
let connection: NonNullable<ReturnType<typeof useOptionalConnection>>;
const releaseConfig = jest.fn();
const releaseCredential = jest.fn();

function Probe() { connection = useOptionalConnection()!; return null; }
async function mount() {
  await act(async () => { renderer = create(<ConnectionProvider><Probe /></ConnectionProvider>); });
}

beforeEach(() => {
  __resetClientForTests();
  jest.resetAllMocks();
  jest.mocked(secureClientNonce).mockReturnValue('22222222-2222-4222-8222-222222222222');
  jest.mocked(readCustomProfiles).mockResolvedValue([]);
  jest.mocked(writeCustomProfiles).mockResolvedValue(undefined);
  jest.mocked(readSavedConnection).mockResolvedValue(saved());
  jest.mocked(writeSavedConnection).mockResolvedValue(undefined);
  jest.mocked(resolveSavedConnectionProfile).mockImplementation((record, custom = []) => {
    const builtIn = CONNECTION_PROFILES.find(profile => profile.id === record.profileId);
    if (builtIn) { return builtIn; }
    const matched = custom.find(profile => profile.id === record.profileId);
    if (matched) { return matched; }
    if (record.apiBaseUrl) {
      return { id: record.profileId, label: record.label ?? record.profileId, apiBaseUrl: record.apiBaseUrl, custom: true };
    }
    return null;
  });
  jest.mocked(newSavedConnection).mockImplementation(profileOrId => {
    if (typeof profileOrId === 'string') {
      return { ...saved(profileOrId), phase: 'pending', session: 'signed-out' };
    }
    return {
      ...saved(profileOrId.id),
      apiBaseUrl: profileOrId.apiBaseUrl,
      label: profileOrId.label,
      phase: 'pending',
      session: 'signed-out',
    };
  });
  jest.mocked(credentialBindingFor).mockImplementation(record => JSON.stringify([
    record.profileId,
    record.apiBaseUrl ?? CONNECTION_PROFILES.find(profile => profile.id === record.profileId)!.apiBaseUrl,
    record.generation,
  ]));
  jest.mocked(bindRuntimeApiBaseUrl).mockReturnValue(releaseConfig);
  jest.mocked(bindCredentialStorage).mockReturnValue(releaseCredential);
  jest.mocked(clearLanRefreshToken).mockResolvedValue(undefined);
  jest.mocked(clearUnownedPushScope).mockResolvedValue(undefined);
});
afterEach(() => {
  act(() => { renderer?.unmount(); });
  renderer = undefined;
  __resetClientForTests();
});

it('activates the selected replacement only after its final ready record is saved', async () => {
  await mount();
  const previous = getApiRuntime();
  const finalWrite = deferred<void>();
  jest.mocked(writeSavedConnection).mockResolvedValueOnce(undefined).mockReturnValueOnce(finalWrite.promise);
  let pending!: Promise<void>;
  await act(async () => { pending = connection.selectProfile('home'); });

  expect(previous.active).toBe(false);
  expect(() => getApiRuntime()).toThrow(SessionChangedError);
  expect(bindRuntimeApiBaseUrl).toHaveBeenCalledTimes(1);
  expect(writeSavedConnection).toHaveBeenNthCalledWith(1, expect.objectContaining({ profileId: 'home', phase: 'pending' }));
  expect(writeSavedConnection).toHaveBeenNthCalledWith(2, expect.objectContaining({ profileId: 'home', phase: 'ready' }));

  await act(async () => { finalWrite.resolve(); await pending; });

  expect(connection.profile?.id).toBe('home');
  expect(getApiRuntime().apiBaseUrl).toBe(CONNECTION_PROFILES[1].apiBaseUrl);
  expect(bindRuntimeApiBaseUrl).toHaveBeenCalledTimes(2);
  expect(bindCredentialStorage).toHaveBeenCalledTimes(2);
  expect(setNavigationIntentOwner).toHaveBeenCalledTimes(2);
});

it.each(['initial', 'replacement'] as const)('does not activate an unmounted %s selection after its final storage write completes', async mode => {
  const initialRead = deferred<SavedConnection | null>();
  if (mode === 'initial') { jest.mocked(readSavedConnection).mockReturnValueOnce(initialRead.promise); }
  await mount();
  const finalWrite = deferred<void>();
  jest.mocked(writeSavedConnection).mockResolvedValueOnce(undefined).mockReturnValueOnce(finalWrite.promise);
  let pending!: Promise<void>;
  await act(async () => {
    if (mode === 'initial') {
      const context = renderer!.root.findAll(node => node.props.onSelect).find(node => typeof node.type === 'function')!;
      pending = context.props.onSelect('home');
      initialRead.resolve(null);
    } else { pending = connection.selectProfile('home'); }
  });
  const result = pending.then(() => undefined, (error: unknown) => error);
  const bindings = mode === 'replacement' ? 1 : 0;
  expect(writeSavedConnection).toHaveBeenCalledTimes(2);
  expect(bindRuntimeApiBaseUrl).toHaveBeenCalledTimes(bindings);
  act(() => { renderer!.unmount(); });
  renderer = undefined;

  await act(async () => { finalWrite.resolve(); expect(await result).toBeInstanceOf(SessionChangedError); });

  expect(() => getApiRuntime()).toThrow(SessionChangedError);
  expect(bindRuntimeApiBaseUrl).toHaveBeenCalledTimes(bindings);
  expect(bindCredentialStorage).toHaveBeenCalledTimes(bindings);
  expect(setNavigationIntentOwner).toHaveBeenCalledTimes(bindings);
  expect(releaseConfig).toHaveBeenCalledTimes(bindings);
  expect(releaseCredential).toHaveBeenCalledTimes(bindings);
});

it('does not finalize a pending server switch whose cleanup completed after unmount', async () => {
  await mount();
  const cleaned = deferred<void>();
  jest.mocked(clearLanRefreshToken).mockReturnValueOnce(cleaned.promise);
  let pending!: Promise<void>;
  act(() => { pending = connection.selectProfile('home'); });
  const result = pending.then(() => undefined, (error: unknown) => error);
  act(() => { renderer!.unmount(); });
  renderer = undefined;

  await act(async () => { cleaned.resolve(); expect(await result).toBeInstanceOf(SessionChangedError); });

  expect(writeSavedConnection).toHaveBeenCalledTimes(1);
  expect(bindRuntimeApiBaseUrl).toHaveBeenCalledTimes(1);
  expect(() => getApiRuntime()).toThrow(SessionChangedError);
});

it('includes Mobile preset and supports adding, selecting, and removing a custom private LAN server', async () => {
  await mount();
  expect(connection.profiles?.map(item => [item.id, item.apiBaseUrl])).toEqual([
    ['university', 'http://172.16.153.237:8080'],
    ['home', 'http://192.168.1.11:8080'],
    ['mobile', 'http://10.251.192.252:8080'],
  ]);

  await act(async () => { await connection.selectProfile('mobile'); });
  expect(connection.profile?.id).toBe('mobile');
  expect(getApiRuntime().apiBaseUrl).toBe('http://10.251.192.252:8080');

  let created!: Awaited<ReturnType<NonNullable<typeof connection.addCustomProfile>>>;
  await act(async () => {
    created = await connection.addCustomProfile!({ label: 'Field Hotspot', apiBaseUrl: '10.10.20.30' });
  });
  expect(created).toEqual({
    id: 'custom-22222222',
    label: 'Field Hotspot',
    apiBaseUrl: 'http://10.10.20.30:8080',
    custom: true,
  });
  expect(writeCustomProfiles).toHaveBeenCalledWith([created]);

  await act(async () => { await connection.selectProfile(created.id); });
  expect(connection.profile?.id).toBe(created.id);
  expect(getApiRuntime().apiBaseUrl).toBe('http://10.10.20.30:8080');

  await expect(connection.removeCustomProfile!(created.id)).rejects.toThrow('Switch to another server');

  await act(async () => { await connection.selectProfile('home'); });
  await act(async () => { await connection.removeCustomProfile!(created.id); });
  expect(connection.profiles?.some(item => item.id === created.id)).toBe(false);
});
