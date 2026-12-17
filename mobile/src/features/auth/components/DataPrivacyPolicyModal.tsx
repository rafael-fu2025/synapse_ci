import React from 'react';
import { Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { ShieldCheck } from 'lucide-react-native';
import { Action } from '../../../components/Action';
import { Theme, font, memoizeStyles, type } from '../../../theme/tokens';
import { useTheme } from '../../../theme/ThemeProvider';
import { PRIVACY_POLICY_SECTIONS, PRIVACY_POLICY_TITLE } from '../privacyPolicyContent';

export interface DataPrivacyPolicyModalProps {
  visible: boolean;
  onClose: () => void;
  onAccept: () => void;
}

/** Standalone modal for reading and accepting the Foundation University Data Privacy Policy on sign-in. */
export function DataPrivacyPolicyModal({ visible, onClose, onAccept }: DataPrivacyPolicyModalProps) {
  const { theme } = useTheme();
  const styles = makeStyles(theme);

  if (!visible) {
    return null;
  }

  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.overlay} accessibilityViewIsModal importantForAccessibility="yes">
        <Pressable
          accessible={false}
          importantForAccessibility="no"
          onPress={onClose}
          style={[StyleSheet.absoluteFill, styles.backdrop]}
        />
        <View style={styles.dialog}>
          <View style={styles.header}>
            <View style={styles.headerTitleWrap}>
              <ShieldCheck size={18} color={theme.brandIcon} />
              <Text accessible accessibilityRole="header" style={styles.headerTitle}>
                {PRIVACY_POLICY_TITLE}
              </Text>
            </View>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="Close Data Privacy Policy"
              onPress={onClose}
              style={styles.closeTextButton}>
              <Text style={styles.closeText}>Close</Text>
            </Pressable>
          </View>

          <ScrollView style={styles.body} contentContainerStyle={styles.bodyContent}>
            {PRIVACY_POLICY_SECTIONS.map(section => (
              <View key={section.heading} style={styles.section}>
                <Text style={styles.sectionHeading}>{section.heading}</Text>
                {section.paragraphs?.map((paragraph, index) => (
                  <Text key={`p-${index}`} style={styles.paragraph}>
                    {paragraph}
                  </Text>
                ))}
                {section.list?.map((item, index) => (
                  <Text key={`l-${index}`} style={styles.listItem}>
                    {item}
                  </Text>
                ))}
                {section.trailingParagraphs?.map((paragraph, index) => (
                  <Text key={`tp-${index}`} style={styles.paragraph}>
                    {paragraph}
                  </Text>
                ))}
                {section.subsections?.map(sub => (
                  <View key={sub.subheading} style={styles.subsection}>
                    <Text style={styles.subheading}>{sub.subheading}</Text>
                    {sub.intro ? <Text style={styles.paragraph}>{sub.intro}</Text> : null}
                    {sub.items?.map((item, index) => (
                      <Text key={`si-${index}`} style={styles.listItem}>
                        • {item}
                      </Text>
                    ))}
                    {sub.outro ? <Text style={styles.paragraph}>{sub.outro}</Text> : null}
                  </View>
                ))}
              </View>
            ))}
          </ScrollView>

          <View style={styles.footer}>
            <View style={styles.footerButton}>
              <Action full variant="secondary" onPress={onClose}>
                Close
              </Action>
            </View>
            <View style={styles.footerButton}>
              <Action full variant="primary" onPress={onAccept}>
                I Have Read &amp; Accept
              </Action>
            </View>
          </View>
        </View>
      </View>
    </Modal>
  );
}

function createStyles(theme: Theme) {
  return StyleSheet.create({
    overlay: {
      flex: 1,
      justifyContent: 'center',
      paddingHorizontal: 18,
      paddingVertical: 28,
    },
    backdrop: {
      backgroundColor: 'rgba(0,0,0,0.52)',
    },
    dialog: {
      maxHeight: '86%',
      borderRadius: 16,
      backgroundColor: theme.surface,
      borderWidth: 1,
      borderColor: theme.line,
      overflow: 'hidden',
    },
    header: {
      flexDirection: 'row',
      alignItems: 'center',
      justifyContent: 'space-between',
      gap: 10,
      paddingHorizontal: 16,
      paddingVertical: 14,
      borderBottomWidth: 1,
      borderBottomColor: theme.line,
    },
    headerTitleWrap: {
      flex: 1,
      flexDirection: 'row',
      alignItems: 'center',
      gap: 8,
    },
    headerTitle: {
      flex: 1,
      ...type.cardTitle,
      fontSize: 13.5,
      color: theme.ink900,
    },
    closeTextButton: {
      minWidth: 44,
      minHeight: 32,
      justifyContent: 'center',
      alignItems: 'flex-end',
    },
    closeText: {
      color: theme.brandText,
      fontSize: 11.5,
      fontWeight: '700',
      fontFamily: font.body,
    },
    body: {
      flexGrow: 0,
      flexShrink: 1,
    },
    bodyContent: {
      paddingHorizontal: 16,
      paddingVertical: 14,
      gap: 12,
    },
    section: {
      gap: 6,
    },
    sectionHeading: {
      fontSize: 11.5,
      fontWeight: '800',
      color: theme.ink900,
      fontFamily: font.body,
    },
    subsection: {
      gap: 4,
      marginTop: 4,
    },
    subheading: {
      fontSize: 11,
      fontWeight: '700',
      color: theme.ink900,
      fontFamily: font.body,
    },
    paragraph: {
      fontSize: 10.5,
      lineHeight: 15.5,
      color: theme.ink700,
      fontFamily: font.body,
    },
    listItem: {
      fontSize: 10.5,
      lineHeight: 15.5,
      paddingLeft: 8,
      color: theme.ink700,
      fontFamily: font.body,
    },
    footer: {
      flexDirection: 'row',
      gap: 10,
      paddingHorizontal: 16,
      paddingVertical: 12,
      borderTopWidth: 1,
      borderTopColor: theme.line,
    },
    footerButton: {
      flex: 1,
    },
  });
}

const makeStyles = memoizeStyles(createStyles);
