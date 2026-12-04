import React from 'react';
import { Animated, Pressable, StyleSheet, Text, View } from 'react-native';
import { Plus, Trash2 } from 'lucide-react-native';
import { usePressFeedback } from '../../lib/usePressFeedback';
import { useTheme } from '../../theme/ThemeProvider';
import { memoizeStyles, Theme, type } from '../../theme/tokens';
import { CONNECTION_PROFILES, ConnectionProfile, ConnectionProfileId } from './profiles';

type Props = {
  profiles?: readonly ConnectionProfile[];
  selectedId: ConnectionProfileId | null;
  currentId?: ConnectionProfileId;
  onSelect: (id: ConnectionProfileId) => void;
  onAddCustomPress?: () => void;
  onRemoveCustom?: (id: ConnectionProfileId) => void;
  disabled?: boolean;
};

/** Choosing a radio only changes the provisional choice, never the runtime. */
export function ServerProfileChoices({
  profiles = CONNECTION_PROFILES,
  selectedId,
  currentId,
  onSelect,
  onAddCustomPress,
  onRemoveCustom,
  disabled = false,
}: Props) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  return (
    <View style={styles.container}>
      <View accessibilityRole="radiogroup" accessibilityLabel="Server profiles" style={styles.list}>
        {profiles.map(profile => (
          <ProfileChoice
            key={profile.id}
            profile={profile}
            checked={selectedId === profile.id}
            current={currentId === profile.id}
            disabled={disabled}
            onSelect={onSelect}
            onRemove={profile.custom && currentId !== profile.id && onRemoveCustom ? () => onRemoveCustom(profile.id) : undefined}
          />
        ))}
      </View>
      {onAddCustomPress ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Add custom server"
          accessibilityHint="Enter a custom private LAN server IP and port"
          disabled={disabled}
          onPress={disabled ? undefined : onAddCustomPress}
          testID="add-custom-server-button"
          style={({ pressed }) => [styles.addRow, pressed && !disabled && styles.pressed, disabled && styles.disabled]}>
          <Plus size={16} color={theme.brandText} />
          <Text style={styles.addLabel}>Add custom server</Text>
        </Pressable>
      ) : null}
    </View>
  );
}

function ProfileChoice({ profile, checked, current, disabled, onSelect, onRemove }: {
  profile: ConnectionProfile;
  checked: boolean;
  current: boolean;
  disabled: boolean;
  onSelect: Props['onSelect'];
  onRemove?: () => void;
}) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);
  const feedback = usePressFeedback(disabled);
  return (
    <View style={styles.rowWrap}>
      <Pressable
        accessibilityRole="radio"
        accessibilityLabel={`${profile.label}, ${profile.apiBaseUrl}${current ? ', current server' : ''}`}
        accessibilityHint="Selects this server for review before switching"
        accessibilityState={{ checked, disabled }}
        disabled={disabled}
        onPress={disabled ? undefined : () => onSelect(profile.id)}
        onPressIn={feedback.onPressIn}
        onPressOut={feedback.onPressOut}
        testID={`server-profile-${profile.id}`}
        style={({ pressed }) => [styles.choice, checked && styles.checked, pressed && !disabled && styles.pressed, disabled && styles.disabled]}>
        <Animated.View style={[styles.content, { transform: [{ scale: feedback.scale }] }]} pointerEvents="none">
          <View style={[styles.radio, checked && styles.checkedRadio]} accessible={false}>
            {checked ? <View style={styles.dot} /> : null}
          </View>
          <View style={styles.copy}>
            <Text style={styles.label}>{profile.label}</Text>
            <Text style={styles.address}>{profile.apiBaseUrl}</Text>
            {current ? <Text style={styles.current}>Current server</Text> : null}
          </View>
        </Animated.View>
      </Pressable>
      {onRemove ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`Remove ${profile.label}`}
          disabled={disabled}
          onPress={disabled ? undefined : onRemove}
          testID={`remove-server-profile-${profile.id}`}
          style={({ pressed }) => [styles.removeButton, pressed && !disabled && styles.pressed, disabled && styles.disabled]}>
          <Trash2 size={16} color={theme.ink500} />
        </Pressable>
      ) : null}
    </View>
  );
}

function createStyles(theme: Theme) {
  return StyleSheet.create({
    container: { gap: 10 },
    list: { gap: 10 },
    rowWrap: { flexDirection: 'row', alignItems: 'center', gap: 8 },
    choice: { flex: 1, minHeight: 64, padding: 14, borderRadius: 12, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surface },
    checked: { borderColor: theme.brandIcon, backgroundColor: theme.brand50 },
    pressed: { opacity: 0.75 },
    disabled: { opacity: 0.5 },
    content: { flexDirection: 'row', alignItems: 'flex-start', gap: 12 },
    radio: { width: 20, height: 20, borderRadius: 10, borderWidth: 2, borderColor: theme.ink400, alignItems: 'center', justifyContent: 'center', marginTop: 1 },
    checkedRadio: { borderColor: theme.brandIcon },
    dot: { width: 10, height: 10, borderRadius: 5, backgroundColor: theme.brandIcon },
    copy: { flex: 1, minWidth: 0 },
    label: { ...type.action, color: theme.ink900 },
    address: { ...type.body, color: theme.ink500, marginTop: 4, flexShrink: 1 },
    current: { ...type.caption, color: theme.brandText, marginTop: 4 },
    removeButton: { width: 44, height: 44, borderRadius: 12, borderWidth: 1, borderColor: theme.line, backgroundColor: theme.surface, alignItems: 'center', justifyContent: 'center' },
    addRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, minHeight: 48, paddingHorizontal: 14, borderRadius: 12, borderWidth: 1, borderStyle: 'dashed', borderColor: theme.line, backgroundColor: theme.surface },
    addLabel: { ...type.action, color: theme.brandText },
  });
}
const makeStyles = memoizeStyles(createStyles);
