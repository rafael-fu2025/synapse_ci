import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Plus, Trash2 } from 'lucide-react-native';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { activateApiRuntime, captureRuntimeCleanup, createApiRuntime, retireApiRuntime, SessionChangedError, type ApiRuntime } from '../../api/client';
import { ApiRuntimeProvider } from '../../api/runtime';
import { Action } from '../../components/Action';
import { Screen } from '../../components/Screen';
import { TextField } from '../../components/TextField';
import { bindRuntimeApiBaseUrl, config } from '../../lib/config';
import { bindCredentialStorage, clearLanRefreshToken } from '../../lib/keychain';
import { capturePushCleanup } from '../../lib/push/registration';
import { clearUnownedPushScope } from '../../lib/push/scope';
import { createQueryClient } from '../../lib/queryClient';
import { secureClientNonce } from '../../lib/secureNonce';
import { useTheme } from '../../theme/ThemeProvider';
import { memoizeStyles, type, type Theme } from '../../theme/tokens';
import { clearNavigationIntents, setNavigationIntentOwner } from '../workspace/navigationIntent';
import { ConnectionContext, ConnectionSessionContext, type ConnectionSessionValue } from './ConnectionContext';
import {
  CUSTOM_PROFILE_ID_PREFIX,
  findConnectionProfile,
  isCustomProfileId,
  mergeConnectionProfiles,
  normalizeCustomProfileLabel,
  normalizeLanServerUrl,
  type ConnectionProfile,
  type ConnectionProfileId,
} from './profiles';
import {
  credentialBindingFor,
  newSavedConnection,
  readCustomProfiles,
  readSavedConnection,
  resolveSavedConnectionProfile,
  writeCustomProfiles,
  writeSavedConnection,
  type SavedConnection,
} from './storage';

type ReadyConnection = {
  runtime: ApiRuntime;
  cache: QueryClient;
  record: SavedConnection | null;
  restoreSession: boolean;
  release: () => void;
};

type ConnectionState = {
  phase: 'loading' | 'selection' | 'switching' | 'ready';
  ready: ReadyConnection | null;
  error: string | null;
};

/** Account/data consumers do not mount until one validated server owns the runtime. */
export function ConnectionProvider({ children }: { children: React.ReactNode }) {
  const [state, setState] = useState<ConnectionState>({ phase: 'loading', ready: null, error: null });
  const [customProfiles, setCustomProfiles] = useState<ConnectionProfile[]>([]);
  const customProfilesRef = useRef<ConnectionProfile[]>([]);
  customProfilesRef.current = customProfiles;
  const current = useRef(state);
  current.current = state;
  const alive = useRef(false);
  const operation = useRef(0);
  const selection = useRef<Promise<void> | null>(null);
  const retirements = useRef(new Set<() => void>());
  const readyRef = useRef<ReadyConnection | null>(null);

  const profiles = useMemo(() => mergeConnectionProfiles(customProfiles), [customProfiles]);

  const publish = useCallback((next: ConnectionState) => {
    if (!alive.current) { return; }
    current.current = next;
    setState(next);
  }, []);

  const release = useCallback((ready: ReadyConnection) => {
    for (const retire of retirements.current) { retire(); }
    retirements.current.clear();
    retireApiRuntime(ready.runtime);
    ready.cache.clear();
    ready.release();
    if (readyRef.current === ready) { readyRef.current = null; }
    clearNavigationIntents();
  }, []);

  const start = useCallback((record: SavedConnection | null, loadedCustom?: readonly ConnectionProfile[]): ReadyConnection => {
    const customList = loadedCustom ?? customProfilesRef.current;
    const profile = record ? (resolveSavedConnectionProfile?.(record, customList) ?? findConnectionProfile(record.profileId, customList)) : null;
    const runtime = createApiRuntime({
      apiBaseUrl: profile?.apiBaseUrl ?? config.apiBaseUrl,
      profileId: profile?.id ?? null,
      credentialBinding: record ? credentialBindingFor(record) : null,
      lanTest: config.lanTest,
    });
    const releaseConfig = bindRuntimeApiBaseUrl(runtime.id, runtime.apiBaseUrl);
    const releaseCredential = runtime.credentialBinding ? bindCredentialStorage(runtime.credentialBinding) : () => undefined;
    activateApiRuntime(runtime);
    setNavigationIntentOwner(runtime.id);
    const ready: ReadyConnection = {
      runtime, cache: createQueryClient(), record,
      restoreSession: record === null || record.session === 'active',
      release: () => { releaseCredential(); releaseConfig(); },
    };
    readyRef.current = ready;
    return ready;
  }, []);

  useEffect(() => {
    alive.current = true;
    const version = ++operation.current;
    (async () => {
      let record: SavedConnection | null = null;
      let loadedCustom: ConnectionProfile[] = [];
      if (config.lanTest) {
        const readCustom = typeof readCustomProfiles === 'function' ? readCustomProfiles() : Promise.resolve([]);
        const [savedRecord, storedCustom] = await Promise.all([
          readSavedConnection(),
          Promise.resolve(readCustom).catch(() => [] as ConnectionProfile[]),
        ]);
        record = savedRecord;
        loadedCustom = Array.isArray(storedCustom) ? storedCustom : [];
        if (!alive.current || version !== operation.current) { return; }
        customProfilesRef.current = loadedCustom;
        setCustomProfiles(loadedCustom);
        if (record === null) { publish({ phase: 'selection', ready: null, error: null }); return; }
        if (record.phase === 'pending' || record.session === 'signed-out') {
          await clearLanRefreshToken();
          await clearUnownedPushScope();
          record = { ...record, phase: 'ready', session: 'signed-out' };
          await writeSavedConnection(record);
        }
      }
      if (!alive.current || version !== operation.current) { return; }
      publish({ phase: 'ready', ready: start(record, loadedCustom), error: null });
    })().catch(() => {
      if (alive.current && version === operation.current) {
        publish({ phase: 'selection', ready: null, error: config.lanTest
          ? 'Saved connection settings could not be loaded. Choose a server and try again.'
          : 'The app connection is not configured. Configure an HTTPS server and rebuild the app.' });
      }
    });
    return () => {
      alive.current = false;
      operation.current += 1;
      if (readyRef.current) { release(readyRef.current); }
    };
  }, [publish, release, start]);

  const owner = state.ready?.runtime.id ?? 0;

  const addCustomProfile = useCallback(async (input: { label: string; apiBaseUrl: string }): Promise<ConnectionProfile> => {
    if (!config.lanTest || !alive.current) { throw new SessionChangedError(); }
    const normalizedUrl = normalizeLanServerUrl(input.apiBaseUrl);
    const existing = mergeConnectionProfiles(customProfilesRef.current);
    if (existing.some(item => item.apiBaseUrl === normalizedUrl)) {
      throw new Error('That server address is already in the list.');
    }
    const label = normalizeCustomProfileLabel(input.label, normalizedUrl);
    const id = `${CUSTOM_PROFILE_ID_PREFIX}${secureClientNonce().slice(0, 8).toLowerCase()}`;
    const created: ConnectionProfile = { id, label, apiBaseUrl: normalizedUrl, custom: true };
    const next = [...customProfilesRef.current, created];
    await writeCustomProfiles(next);
    if (!alive.current) { throw new SessionChangedError(); }
    customProfilesRef.current = next;
    setCustomProfiles(next);
    return created;
  }, []);

  const removeCustomProfile = useCallback(async (id: ConnectionProfileId): Promise<void> => {
    if (!config.lanTest || !alive.current || !isCustomProfileId(id)) { return; }
    if (readyRef.current?.record?.profileId === id) {
      throw new Error('Switch to another server before removing the active custom server.');
    }
    const next = customProfilesRef.current.filter(item => item.id !== id);
    if (next.length === customProfilesRef.current.length) { return; }
    await writeCustomProfiles(next);
    if (!alive.current) { return; }
    customProfilesRef.current = next;
    setCustomProfiles(next);
  }, []);

  const selectProfile = useCallback((id: ConnectionProfileId): Promise<void> => {
    const target = findConnectionProfile(id, customProfilesRef.current);
    if (!config.lanTest || !target || !alive.current) { return Promise.reject(new SessionChangedError()); }
    if (selection.current) { return selection.current; }
    const previous = readyRef.current;
    if ((previous?.runtime.id ?? 0) !== owner) { return Promise.reject(new SessionChangedError()); }
    if (previous?.record?.profileId === id && previous.runtime.active) { return Promise.resolve(); }
    let pending: SavedConnection;
    try { pending = newSavedConnection(target.custom ? target : target.id); }
    catch { return Promise.reject(new Error('Secure connection settings are unavailable. Please try again.')); }
    const version = ++operation.current;
    const revoke = previous ? captureRuntimeCleanup(previous.runtime) : null;
    const pushCleanup = previous ? capturePushCleanup(previous.runtime) : null;
    if (previous) { release(previous); }
    publish({ phase: 'switching', ready: null, error: null });
    const job = (async () => {
      // The pending signed-out record is durable before replacement credentials can exist.
      const cleanup = [
        writeSavedConnection(pending), clearLanRefreshToken(),
        pushCleanup ? pushCleanup.clearScope : clearUnownedPushScope(),
        revoke?.revokeSession() ?? Promise.resolve(), pushCleanup?.() ?? Promise.resolve(),
      ];
      const results = await Promise.allSettled(cleanup);
      const failure = results.find(result => result.status === 'rejected');
      if (failure?.status === 'rejected') { throw failure.reason; }
      // A retired switch must not overwrite the record a newer instance finalized.
      if (!alive.current || version !== operation.current) { throw new SessionChangedError(); }
      const record: SavedConnection = { ...pending, phase: 'ready' };
      await writeSavedConnection(record);
      if (!alive.current || version !== operation.current) { throw new SessionChangedError(); }
      publish({ phase: 'ready', ready: start(record), error: null });
    })().catch(error => {
      if (alive.current && version === operation.current) {
        publish({ phase: 'selection', ready: null, error: 'The server change could not be completed. Your account is closed locally. Choose a server to retry.' });
      }
      throw error;
    });
    selection.current = job;
    const done = () => { if (selection.current === job) { selection.current = null; } };
    job.then(done, done);
    return job;
  }, [owner, publish, release, start]);

  const setSessionRestorable = useCallback(async (active: boolean) => {
    const ready = readyRef.current;
    if (!ready || ready.runtime.id !== owner || !ready.runtime.active) { throw new SessionChangedError(); }
    if (!ready.record) { return; }
    const version = ready.runtime.sessionVersion;
    const record: SavedConnection = { ...ready.record, session: active ? 'active' : 'signed-out' };
    await writeSavedConnection(record);
    if (readyRef.current !== ready || !ready.runtime.active || version !== ready.runtime.sessionVersion) { throw new SessionChangedError(); }
    ready.record = record;
  }, [owner]);

  const registerRetirement = useCallback((retire: () => void) => {
    const ready = readyRef.current;
    if (!ready || ready.runtime.id !== owner || !ready.runtime.active) { retire(); return () => undefined; }
    retirements.current.add(retire);
    return () => { retirements.current.delete(retire); };
  }, [owner]);

  const activeProfile = useMemo(() => {
    const record = state.ready?.record;
    if (!record) { return null; }
    return resolveSavedConnectionProfile?.(record, customProfiles) ?? findConnectionProfile(record.profileId, customProfiles);
  }, [customProfiles, state.ready]);

  const value = useMemo(() => ({
    enabled: config.lanTest,
    profile: activeProfile,
    profiles,
    owner,
    switching: state.phase === 'switching',
    error: state.error,
    selectProfile,
    addCustomProfile,
    removeCustomProfile,
  }), [activeProfile, addCustomProfile, owner, profiles, removeCustomProfile, selectProfile, state.error, state.phase]);

  const session = useMemo<ConnectionSessionValue | null>(() => state.ready ? ({
    runtime: state.ready.runtime, restoreSession: state.ready.restoreSession, setSessionRestorable, registerRetirement,
  }) : null, [registerRetirement, setSessionRestorable, state.ready]);

  return (
    <ConnectionContext.Provider value={value}>
      {state.phase === 'ready' && state.ready && session ? (
        <ApiRuntimeProvider key={state.ready.runtime.id} value={state.ready.runtime}>
          <QueryClientProvider client={state.ready.cache}>
            <ConnectionSessionContext.Provider value={session}>{children}</ConnectionSessionContext.Provider>
          </QueryClientProvider>
        </ApiRuntimeProvider>
      ) : (
        <ConnectionStartScreen
          loading={state.phase === 'loading'}
          switching={state.phase === 'switching'}
          enabled={config.lanTest}
          error={state.error}
          profiles={profiles}
          onSelect={selectProfile}
          onAddCustom={addCustomProfile}
          onRemoveCustom={removeCustomProfile}
        />
      )}
    </ConnectionContext.Provider>
  );
}

function ConnectionStartScreen({ loading, switching, enabled, error, profiles, onSelect, onAddCustom, onRemoveCustom }: {
  loading: boolean;
  switching: boolean;
  enabled: boolean;
  error: string | null;
  profiles: readonly ConnectionProfile[];
  onSelect: (id: ConnectionProfileId) => Promise<void>;
  onAddCustom: (input: { label: string; apiBaseUrl: string }) => Promise<ConnectionProfile>;
  onRemoveCustom: (id: ConnectionProfileId) => Promise<void>;
}) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const [selected, setSelected] = useState<ConnectionProfileId | null>(null);
  const [adding, setAdding] = useState(false);
  const [customLabel, setCustomLabel] = useState('');
  const [customUrl, setCustomUrl] = useState('');
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function handleSaveCustom() {
    if (saving) { return; }
    setFormError(null);
    setSaving(true);
    try {
      const created = await onAddCustom({ label: customLabel, apiBaseUrl: customUrl });
      setSelected(created.id);
      setCustomLabel('');
      setCustomUrl('');
      setAdding(false);
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'Could not save the custom server.');
    } finally {
      setSaving(false);
    }
  }

  async function handleRemoveCustom(id: ConnectionProfileId) {
    setFormError(null);
    try {
      await onRemoveCustom(id);
      setSelected(prev => (prev === id ? null : prev));
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'Could not remove the custom server.');
    }
  }

  return (
    <Screen bottomSafeArea>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <Text accessibilityRole="header" style={styles.title}>Synapse LAN Test</Text>
        <Text style={styles.description}>{switching ? 'Closing the previous connection…' : enabled
          ? 'Choose where the app connects. You can change this later on the sign-in screen or in Settings.'
          : 'Connection setup required'}</Text>
        {error ? <Text accessibilityRole="alert" style={styles.warning}>{error}</Text> : null}
        {loading || switching ? <ActivityIndicator accessibilityLabel={switching ? 'Changing server' : 'Loading saved server choice'} color={theme.brandIcon} /> : null}
        {enabled && !loading && !switching ? (
          <>
            <View accessibilityRole="radiogroup" accessibilityLabel="Server" style={styles.options}>
              {profiles.map(profile => (
                <View key={profile.id} style={[styles.optionRow, selected === profile.id && styles.selected]}>
                  <Pressable
                    accessibilityRole="radio"
                    accessibilityLabel={`${profile.label}, ${profile.apiBaseUrl}`}
                    accessibilityState={{ checked: selected === profile.id }}
                    onPress={() => setSelected(profile.id)}
                    style={styles.optionPressable}>
                    <Text style={styles.label}>{profile.label}</Text>
                    <Text style={styles.address}>{profile.apiBaseUrl}</Text>
                  </Pressable>
                  {profile.custom ? (
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel={`Remove ${profile.label}`}
                      onPress={() => { handleRemoveCustom(profile.id).catch(() => undefined); }}
                      style={styles.removeButton}>
                      <Trash2 size={16} color={theme.ink500} />
                    </Pressable>
                  ) : null}
                </View>
              ))}
            </View>
            {adding ? (
              <View style={styles.addCard}>
                <Text style={styles.addTitle}>Add custom LAN server</Text>
                <TextField
                  label="Server name"
                  placeholder="e.g. Hotspot or Lab"
                  value={customLabel}
                  onChangeText={setCustomLabel}
                  maxLength={40}
                  returnKeyType="next"
                  testID="start-custom-server-label"
                />
                <TextField
                  label="Server IP or URL"
                  placeholder="e.g. http://10.251.192.252:8080"
                  hint="Private LAN IPv4 address. Defaults to port 8080 if omitted."
                  value={customUrl}
                  onChangeText={setCustomUrl}
                  autoCapitalize="none"
                  autoCorrect={false}
                  keyboardType="url"
                  returnKeyType="done"
                  error={formError ?? undefined}
                  testID="start-custom-server-url"
                />
                <View style={styles.addActions}>
                  <Action full loading={saving} onPress={() => { handleSaveCustom().catch(() => undefined); }}>Save server</Action>
                  <Action full variant="secondary" disabled={saving} onPress={() => { setAdding(false); setFormError(null); }}>Cancel</Action>
                </View>
              </View>
            ) : (
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Add custom server"
                onPress={() => { setFormError(null); setAdding(true); }}
                style={styles.addTrigger}
                testID="start-add-custom-server">
                <Plus size={16} color={theme.brandText} />
                <Text style={styles.addTriggerLabel}>Add custom server</Text>
              </Pressable>
            )}
            <Text style={styles.warning}>For controlled testing only. These HTTP connections are not encrypted.</Text>
            <Action full disabled={selected === null || adding} onPress={() => { if (selected) { onSelect(selected).catch(() => undefined); } }}>Use selected server</Action>
          </>
        ) : null}
      </ScrollView>
    </Screen>
  );
}

const makeStyles = memoizeStyles((theme: Theme) => StyleSheet.create({
  content: { flexGrow: 1, justifyContent: 'center', paddingVertical: 32, gap: 18 },
  title: { ...type.pageTitle, color: theme.ink900 },
  description: { ...type.body, fontSize: 14, lineHeight: 21, color: theme.ink700 },
  options: { gap: 12 },
  optionRow: { flexDirection: 'row', alignItems: 'center', minHeight: 64, borderRadius: 14, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surface },
  optionPressable: { flex: 1, minHeight: 64, padding: 16, gap: 6, justifyContent: 'center' },
  selected: { borderColor: theme.brandText, backgroundColor: theme.brand50 },
  removeButton: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center', marginRight: 6 },
  label: { ...type.bodyStrong, fontSize: 15, color: theme.ink900 },
  address: { ...type.body, fontSize: 13, color: theme.ink500 },
  addTrigger: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, minHeight: 48, borderRadius: 12, borderWidth: 1, borderStyle: 'dashed', borderColor: theme.line, backgroundColor: theme.surface, paddingHorizontal: 14 },
  addTriggerLabel: { ...type.action, color: theme.brandText },
  addCard: { padding: 14, borderRadius: 14, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surface },
  addTitle: { ...type.bodyStrong, fontSize: 14, color: theme.ink900 },
  addActions: { marginTop: 14, gap: 8 },
  warning: { ...type.body, fontSize: 12, lineHeight: 18, color: theme.ink700 },
}));
