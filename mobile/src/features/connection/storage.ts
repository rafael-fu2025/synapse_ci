import AsyncStorage from '@react-native-async-storage/async-storage';
import { secureClientNonce } from '../../lib/secureNonce';
import {
  findConnectionProfile,
  isCustomProfileId,
  normalizeCustomProfileLabel,
  resolveLanApiBaseUrl,
  type ConnectionProfile,
  type ConnectionProfileId,
} from './profiles';

const SELECTION_KEY = 'synapse.connection.lan-test';
const CUSTOM_PROFILES_KEY = 'synapse.connection.lan-test.custom-servers';
const GENERATION = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const MAX_CUSTOM_PROFILES = 20;

export type SavedConnection = {
  version: 1;
  profileId: ConnectionProfileId;
  apiBaseUrl?: string;
  label?: string;
  generation: string;
  phase: 'pending' | 'ready';
  session: 'signed-out' | 'active';
};

let writes: Promise<void> = Promise.resolve();
let customProfileWrites: Promise<void> = Promise.resolve();

export function resolveSavedConnectionProfile(
  record: SavedConnection,
  customProfiles: readonly ConnectionProfile[] = [],
): ConnectionProfile | null {
  const builtIn = findConnectionProfile(record.profileId);
  if (builtIn) { return builtIn; }
  const custom = customProfiles.find(profile => profile.id === record.profileId);
  if (custom && (!record.apiBaseUrl || custom.apiBaseUrl === record.apiBaseUrl)) {
    return custom;
  }
  if (isCustomProfileId(record.profileId) && typeof record.apiBaseUrl === 'string') {
    try {
      const apiBaseUrl = resolveLanApiBaseUrl(record.apiBaseUrl);
      const label = normalizeCustomProfileLabel(record.label ?? '', apiBaseUrl);
      return { id: record.profileId, label, apiBaseUrl, custom: true };
    } catch { return null; }
  }
  return null;
}

export function newSavedConnection(profileOrId: ConnectionProfileId | ConnectionProfile): SavedConnection {
  if (typeof profileOrId === 'string') {
    const builtIn = findConnectionProfile(profileOrId);
    if (!builtIn) { throw new Error('Choose a valid server.'); }
    return { version: 1, profileId: builtIn.id, generation: secureClientNonce(), phase: 'pending', session: 'signed-out' };
  }
  const builtIn = findConnectionProfile(profileOrId.id);
  if (builtIn) {
    return { version: 1, profileId: builtIn.id, generation: secureClientNonce(), phase: 'pending', session: 'signed-out' };
  }
  if (!isCustomProfileId(profileOrId.id)) {
    throw new Error('Choose a valid server.');
  }
  const apiBaseUrl = resolveLanApiBaseUrl(profileOrId.apiBaseUrl);
  const label = normalizeCustomProfileLabel(profileOrId.label, apiBaseUrl);
  return {
    version: 1,
    profileId: profileOrId.id,
    apiBaseUrl,
    label,
    generation: secureClientNonce(),
    phase: 'pending',
    session: 'signed-out',
  };
}

function validate(value: unknown): SavedConnection {
  const record = value as Partial<SavedConnection> | null;
  if (!record || record.version !== 1 ||
      typeof record.profileId !== 'string' ||
      typeof record.generation !== 'string' || !GENERATION.test(record.generation) ||
      (record.phase !== 'pending' && record.phase !== 'ready') ||
      (record.session !== 'signed-out' && record.session !== 'active')) {
    throw new Error('The saved server choice could not be read. Choose a server again.');
  }
  const builtIn = findConnectionProfile(record.profileId);
  if (builtIn) {
    if (record.apiBaseUrl !== undefined && record.apiBaseUrl !== builtIn.apiBaseUrl) {
      throw new Error('The saved server choice could not be read. Choose a server again.');
    }
    return record as SavedConnection;
  }
  if (!isCustomProfileId(record.profileId) || typeof record.apiBaseUrl !== 'string') {
    throw new Error('The saved server choice could not be read. Choose a server again.');
  }
  resolveLanApiBaseUrl(record.apiBaseUrl);
  if (record.label !== undefined && (typeof record.label !== 'string' || record.label.trim().length === 0)) {
    throw new Error('The saved server choice could not be read. Choose a server again.');
  }
  return record as SavedConnection;
}

function validateCustomProfile(value: unknown): ConnectionProfile | null {
  const item = value as Partial<ConnectionProfile> | null;
  if (!item || !isCustomProfileId(item.id) || typeof item.apiBaseUrl !== 'string' || typeof item.label !== 'string') {
    return null;
  }
  try {
    const apiBaseUrl = resolveLanApiBaseUrl(item.apiBaseUrl);
    const label = normalizeCustomProfileLabel(item.label, apiBaseUrl);
    return { id: item.id, label, apiBaseUrl, custom: true };
  } catch {
    return null;
  }
}

export async function readCustomProfiles(): Promise<ConnectionProfile[]> {
  await customProfileWrites;
  let text: string | null;
  try { text = await AsyncStorage.getItem(CUSTOM_PROFILES_KEY); }
  catch { return []; }
  if (text === null) { return []; }
  try {
    const parsed = JSON.parse(text);
    if (!Array.isArray(parsed)) { return []; }
    const seen = new Set<string>();
    const result: ConnectionProfile[] = [];
    for (const entry of parsed) {
      const valid = validateCustomProfile(entry);
      if (valid && !seen.has(valid.id)) {
        seen.add(valid.id);
        result.push(valid);
        if (result.length >= MAX_CUSTOM_PROFILES) { break; }
      }
    }
    return result;
  } catch {
    return [];
  }
}

export function writeCustomProfiles(profiles: readonly ConnectionProfile[]): Promise<void> {
  const validated: ConnectionProfile[] = [];
  const seen = new Set<string>();
  for (const profile of profiles) {
    const valid = validateCustomProfile(profile);
    if (!valid || seen.has(valid.id)) {
      throw new Error('Custom server list contains an invalid entry.');
    }
    seen.add(valid.id);
    validated.push(valid);
  }
  if (validated.length > MAX_CUSTOM_PROFILES) {
    throw new Error(`You can save up to ${MAX_CUSTOM_PROFILES} custom servers.`);
  }
  const result = customProfileWrites.then(async () => {
    try { await AsyncStorage.setItem(CUSTOM_PROFILES_KEY, JSON.stringify(validated)); }
    catch { throw new Error('The custom server list could not be saved. Please try again.'); }
  });
  customProfileWrites = result.catch(() => undefined);
  return result;
}

export async function readSavedConnection(): Promise<SavedConnection | null> {
  await writes;
  let text: string | null;
  try { text = await AsyncStorage.getItem(SELECTION_KEY); }
  catch { throw new Error('Saved server settings are unavailable. Please try again.'); }
  if (text === null) { return null; }
  try { return validate(JSON.parse(text)); }
  catch { throw new Error('The saved server choice could not be read. Choose a server again.'); }
}

export function writeSavedConnection(record: SavedConnection): Promise<void> {
  const snapshot = { ...validate(record) };
  const result = writes.then(async () => {
    try { await AsyncStorage.setItem(SELECTION_KEY, JSON.stringify(snapshot)); }
    catch { throw new Error('The server choice could not be saved. Please try again.'); }
  });
  writes = result.catch(() => undefined);
  return result;
}

export function credentialBindingFor(record: SavedConnection): string {
  const profile = resolveSavedConnectionProfile(record);
  if (!profile) { throw new Error('The saved server choice could not be read. Choose a server again.'); }
  return JSON.stringify([profile.id, profile.apiBaseUrl, record.generation]);
}
