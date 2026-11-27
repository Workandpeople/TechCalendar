import AsyncStorage from '@react-native-async-storage/async-storage';
import { deleteToken, getToken } from '@react-native-firebase/messaging';
import { registerPushTokenIfAuthorized } from '../src/notifications/push';
import { registerPushToken } from '../src/api/preferences';

jest.mock('@react-native-async-storage/async-storage', () => {
  const values = new Map<string, string>();
  return { getItem: jest.fn(async (key: string) => values.get(key) ?? null),
    setItem: jest.fn(async (key: string, value: string) => { values.set(key, value); }),
    clear: jest.fn(async () => { values.clear(); }) };
});
jest.mock('../src/storage/cache', () => ({ getPushOnboardingDecision: jest.fn().mockResolvedValue('accepted') }));
jest.mock('../src/api/preferences', () => ({ registerPushToken: jest.fn().mockResolvedValue(undefined) }));
jest.mock('@react-native-firebase/app', () => ({ getApp: jest.fn(() => ({})) }));
jest.mock('@react-native-firebase/messaging', () => ({
  AuthorizationStatus: { AUTHORIZED: 1, PROVISIONAL: 2 }, getMessaging: jest.fn(() => ({})),
  hasPermission: jest.fn().mockResolvedValue(1), setAutoInitEnabled: jest.fn().mockResolvedValue(undefined),
  registerDeviceForRemoteMessages: jest.fn().mockResolvedValue(undefined),
  deleteToken: jest.fn().mockResolvedValue(undefined), getToken: jest.fn().mockResolvedValue('new-crm-token'),
}));

beforeEach(async () => { jest.clearAllMocks(); await AsyncStorage.clear(); });

it('revokes the old CRM installation token once before registering with the current CRM', async () => {
  expect(await registerPushTokenIfAuthorized()).toBe(true);
  expect(deleteToken).toHaveBeenCalledTimes(1);
  expect((deleteToken as jest.Mock).mock.invocationCallOrder[0]).toBeLessThan((getToken as jest.Mock).mock.invocationCallOrder[0]);
  expect(registerPushToken).toHaveBeenCalledWith('new-crm-token', 'ios');
  expect(await registerPushTokenIfAuthorized()).toBe(true);
  expect(deleteToken).toHaveBeenCalledTimes(1);
});

it('does not register the old token if token migration fails', async () => {
  (deleteToken as jest.Mock).mockRejectedValueOnce(new Error('offline'));
  expect(await registerPushTokenIfAuthorized()).toBe(false);
  expect(registerPushToken).not.toHaveBeenCalled();
  expect(await registerPushTokenIfAuthorized()).toBe(true);
});
