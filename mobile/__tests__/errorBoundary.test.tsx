import React from 'react';
import { Text } from 'react-native';
import { act, create, type ReactTestRenderer } from 'react-test-renderer';
import { ErrorBoundary, withErrorBoundary } from '../src/components/ErrorBoundary';

describe('ErrorBoundary', () => {
  let consoleErrorSpy: jest.SpyInstance;
  let consoleWarnSpy: jest.SpyInstance;

  beforeEach(() => {
    consoleErrorSpy = jest.spyOn(console, 'error').mockImplementation(() => undefined);
    consoleWarnSpy = jest.spyOn(console, 'warn').mockImplementation(() => undefined);
  });

  afterEach(() => {
    consoleErrorSpy.mockRestore();
    consoleWarnSpy.mockRestore();
  });

  it('catches render errors, masks raw exception messages, and recovers on reset', () => {
    let shouldThrow = true;
    function UnstableScreen(): React.JSX.Element {
      if (shouldThrow) {
        throw new Error('SECRET_CLINICAL_TOKEN_XYZ');
      }
      return <Text>Recovered screen</Text>;
    }

    let renderer: ReactTestRenderer;
    act(() => {
      renderer = create(
        <ErrorBoundary scope="workspace">
          <UnstableScreen />
        </ErrorBoundary>,
      );
    });

    const treeText = JSON.stringify(renderer!.toJSON());
    expect(treeText).toContain('Something went wrong');
    expect(treeText).toContain('workspace view');
    expect(treeText).not.toContain('SECRET_CLINICAL_TOKEN_XYZ');

    shouldThrow = false;
    const retry = renderer!.root.find(
      node => node.props?.accessibilityLabel === 'Try again' && typeof node.props?.onPress === 'function',
    );
    act(() => {
      retry.props.onPress();
    });

    expect(JSON.stringify(renderer!.toJSON())).toContain('Recovered screen');
  });

  it('withErrorBoundary isolates wrapped screen components', () => {
    function BrokenScreen(): React.JSX.Element {
      throw new Error('BOOM');
    }
    const Guarded = withErrorBoundary(BrokenScreen, 'announcements');
    expect(Guarded.displayName).toBe('WithErrorBoundary(BrokenScreen)');

    let renderer: ReactTestRenderer;
    act(() => {
      renderer = create(<Guarded />);
    });

    const treeText = JSON.stringify(renderer!.toJSON());
    expect(treeText).toContain('Something went wrong');
    expect(treeText).toContain('announcements view');
    expect(treeText).not.toContain('BOOM');
  });
});
