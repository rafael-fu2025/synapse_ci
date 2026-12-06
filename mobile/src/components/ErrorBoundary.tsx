import React, { Component, type ComponentType, type ErrorInfo, type ReactNode } from 'react';
import { Pressable, SafeAreaView, StyleSheet, Text, View } from 'react-native';

interface ErrorBoundaryProps {
  children: ReactNode;
  scope?: string;
  onReset?: () => void;
}

interface ErrorBoundaryState {
  hasError: boolean;
  resetKey: number;
}

/**
 * Catch render/lifecycle exceptions without leaking clinical or token state into the UI
 * and allow the user to retry the affected boundary without killing the whole app.
 */
export class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
  state: ErrorBoundaryState = { hasError: false, resetKey: 0 };

  static getDerivedStateFromError(): Partial<ErrorBoundaryState> {
    return { hasError: true };
  }

  componentDidCatch(error: Error, _info: ErrorInfo): void {
    if (__DEV__) {
      const scope = this.props.scope ?? 'app';
      // Log only error class name and scope, never component props/state or raw message payloads.
      console.warn(`[ErrorBoundary:${scope}] ${error.name || 'Error'}`);
    }
  }

  private handleReset = () => {
    this.props.onReset?.();
    this.setState(prev => ({ hasError: false, resetKey: prev.resetKey + 1 }));
  };

  render(): ReactNode {
    if (!this.state.hasError) {
      return <React.Fragment key={this.state.resetKey}>{this.props.children}</React.Fragment>;
    }

    const scopeLabel = this.props.scope ? `${this.props.scope} view` : 'application';
    return (
      <SafeAreaView style={styles.container}>
        <View style={styles.card} accessibilityRole="alert">
          <Text style={styles.title}>Something went wrong</Text>
          <Text style={styles.message}>
            The {scopeLabel} encountered an unexpected error. No data was modified.
          </Text>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Try again"
            onPress={this.handleReset}
            style={({ pressed }) => [styles.button, pressed ? styles.buttonPressed : null]}>
            <Text style={styles.buttonText}>Try again</Text>
          </Pressable>
        </View>
      </SafeAreaView>
    );
  }
}

export function withErrorBoundary<P extends object>(
  Wrapped: ComponentType<P>,
  scope: string,
): ComponentType<P> {
  function GuardedScreen(props: P) {
    return (
      <ErrorBoundary scope={scope}>
        <Wrapped {...props} />
      </ErrorBoundary>
    );
  }
  GuardedScreen.displayName = `WithErrorBoundary(${Wrapped.displayName || Wrapped.name || scope})`;
  return GuardedScreen;
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 24,
    backgroundColor: '#F6F7FB',
  },
  card: {
    width: '100%',
    maxWidth: 400,
    padding: 20,
    borderRadius: 12,
    backgroundColor: '#FFFFFF',
    borderWidth: 1,
    borderColor: '#E2E8F0',
  },
  title: {
    fontSize: 18,
    fontWeight: '700',
    color: '#0F172A',
    marginBottom: 8,
  },
  message: {
    fontSize: 14,
    lineHeight: 20,
    color: '#475569',
    marginBottom: 16,
  },
  button: {
    alignSelf: 'flex-start',
    paddingHorizontal: 16,
    paddingVertical: 10,
    borderRadius: 8,
    backgroundColor: '#0F766E',
  },
  buttonPressed: {
    opacity: 0.85,
  },
  buttonText: {
    fontSize: 14,
    fontWeight: '600',
    color: '#FFFFFF',
  },
});
