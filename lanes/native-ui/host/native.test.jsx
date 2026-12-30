// Real installed package only: no source alias, component mock, or release fallback.
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync, realpathSync } from 'node:fs';
import { join } from 'node:path';
import { useState } from 'react';
import { AccessibilityInfo, StyleSheet } from 'react-native';
import { act, fireEvent, render, screen, userEvent } from '@testing-library/react-native';
import { Button, Card, Input, List, Sheet, Text, Textarea, ThemeProvider, useTheme } from '@particle-academy/react-native-fancy';

const loaded = realpathSync(require.resolve('@particle-academy/react-native-fancy'));
writeFileSync(join(process.env.NATIVE_FIXTURE, 'native-loaded.json'), JSON.stringify({ path: loaded, sha256: createHash('sha256').update(readFileSync(loaded)).digest('hex') }));
const hidden = { includeHiddenElements: true };
const part = id => screen.getByTestId(id, hidden);
const style = id => StyleSheet.flatten(part(id).props.style);
// fireEvent.press can walk back to a composite's original onPress even when
// that component forgot to put the handler on its native Pressable.
const tap = element => userEvent.setup().press(element);
const tokens = { light: { surface: '#112233', text: '#223344' }, dark: { surface: '#ddeeff', text: '#eeddcc' } };

beforeEach(() => {
  jest.useFakeTimers();
  jest.mocked(AccessibilityInfo.isReduceMotionEnabled).mockResolvedValue(true);
});
afterEach(() => jest.useRealTimers());

function ControlledField({ multiline = false }) {
  const [value, setValue] = useState('before');
  const Field = multiline ? Textarea : Input;
  return <Field testID="field" label="Example field" value={value} onChange={setValue} />;
}
function ControlledList() {
  const [value, setValue] = useState('one');
  return <List testID="list" items={[{ id: 'one', title: 'First' }, { id: 'two', title: 'Second' }, { id: 'locked', title: 'Locked', disabled: true }]} value={value} onChange={setValue} />;
}
function ThemedCard() {
  const theme = useTheme();
  return <Card testID="card"><Text testID="text">{theme.mode}</Text></Card>;
}
const sheet = close => <Sheet testID="sheet" open onOpenChange={close}><Sheet.Header>Details</Sheet.Header><Sheet.Body>Body</Sheet.Body></Sheet>;

// Drive the native responder protocol, including claiming the first touch.
async function swipe() {
  const props = part('sheet-handle').props;
  const touch = { touchActive: true, startPageX: 0, startPageY: 0, startTimeStamp: 1, previousPageX: 0, previousPageY: 0,
    previousTimeStamp: 1, currentPageX: 0, currentPageY: 0, currentTimeStamp: 1 };
  const event = (active = true) => ({ nativeEvent: { touches: active ? [{}] : [] },
    touchHistory: { touchBank: [touch], numberActiveTouches: active ? 1 : 0, indexOfSingleActiveTouch: 0, mostRecentTimeStamp: touch.currentTimeStamp } });
  await act(async () => {
    props.onStartShouldSetResponderCapture(event());
    expect(props.onStartShouldSetResponder(event())).toBe(true);
    props.onResponderGrant(event());
    for (let index = 1; index <= 10; index++) {
      touch.previousPageY = touch.currentPageY; touch.previousTimeStamp = touch.currentTimeStamp;
      touch.currentPageY = 20 * index; touch.currentTimeStamp = 1 + 40 * index;
      props.onResponderMove(event());
    }
    touch.touchActive = false;
    props.onResponderRelease(event(false));
  });
}

for (const mode of ['light', 'dark']) describe(`native ${mode}`, () => {
  const show = element => render(<ThemeProvider mode={mode} tokens={tokens}>{element}</ThemeProvider>);
  test('Button', async () => {
    const press = jest.fn();
    const view = await show(<Button testID="button" onPress={press}>Apply</Button>);
    await tap(screen.getByRole('button', { name: 'Apply' }));
    expect(press).toHaveBeenCalledTimes(1);
    await view.rerender(<ThemeProvider mode={mode}><Button testID="button" disabled onPress={press}>Apply</Button></ThemeProvider>);
    expect(part('button')).toBeDisabled();
    await tap(part('button'));
    expect(press).toHaveBeenCalledTimes(1);
  });
  test('Input', async () => {
    await show(<ControlledField />);
    expect(part('field').props.value).toBe('before');
    await fireEvent.changeText(part('field'), 'after');
    expect(part('field').props.value).toBe('after');
    expect(part('field').props.multiline).toBe(false);
  });
  test('Textarea', async () => {
    await show(<ControlledField multiline />);
    await fireEvent.changeText(part('field'), 'first\nsecond');
    expect(part('field').props.value).toBe('first\nsecond');
    expect(part('field').props.multiline).toBe(true);
  });
  test('List', async () => {
    await show(<ControlledList />);
    expect(part('list-item-one').props.accessibilityState.selected).toBe(true);
    await tap(part('list-item-two'));
    expect(part('list-item-two').props.accessibilityState.selected).toBe(true);
    expect(part('list-item-one').props.accessibilityState.selected).toBe(false);
    await tap(part('list-item-locked'));
    expect(part('list-item-two').props.accessibilityState.selected).toBe(true);
  });
  test('Sheet button', async () => {
    const close = jest.fn(); await show(sheet(close));
    await tap(part('sheet-close'));
    expect(close.mock.calls).toEqual([[false]]);
  });
  test('Sheet backdrop', async () => {
    const close = jest.fn(); await show(sheet(close));
    await tap(part('sheet-backdrop'));
    expect(close.mock.calls).toEqual([[false]]);
  });
  test('Sheet swipe', async () => {
    const close = jest.fn(); await show(sheet(close));
    await swipe();
    expect(close.mock.calls).toEqual([[false]]);
  });
  test('Theme', async () => {
    await show(<ThemedCard />);
    expect(style('card').backgroundColor).toBe(tokens[mode].surface);
    expect(style('text').color).toBe(tokens[mode].text);
    expect(part('text')).toHaveTextContent(mode);
  });
  test('Accessibility', async () => {
    await show(<><Button accessibilityLabel="Save changes" loading>Save</Button><Input testID="named" label="Person" disabled value="Example" /><List testID="roles" items={[{ id: 'one', title: 'Selected row' }]} value="one" onChange={() => {}} /></>);
    expect(screen.getByRole('button', { name: 'Save changes' }).props.accessibilityState).toMatchObject({ busy: true, disabled: true });
    expect(screen.getByLabelText('Person').props.accessibilityState.disabled).toBe(true);
    expect(screen.getByRole('button', { name: 'Selected row' }).props.accessibilityState.selected).toBe(true);
  });
});
