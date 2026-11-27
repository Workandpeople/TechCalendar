import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Keychain from 'react-native-keychain';
import Share from 'react-native-share';
import { Platform } from 'react-native';
import { API_BASE_URL, STORAGE_NAMESPACE } from '../src/config';
import { apiFetch, ApiError, NetworkError } from '../src/api/client';
import { openSecureDocument } from '../src/api/documents';
import { getToken } from '../src/storage/secure';
import { discardLegacyServerSession } from '../src/storage/migrate';
import { getCachedPlanning, getCachedUser, setCachedUser } from '../src/storage/cache';
import type { MobileUser, PlanningAppointmentDocument } from '../src/types/api';

jest.mock('@react-native-async-storage/async-storage', () => {
  const values = new Map<string, string>();
  return {
    getItem: jest.fn(async (key: string) => values.get(key) ?? null),
    setItem: jest.fn(async (key: string, value: string) => { values.set(key, value); }),
    removeItem: jest.fn(async (key: string) => { values.delete(key); }),
    clear: jest.fn(async () => { values.clear(); }),
  };
});
jest.mock('../src/storage/secure', () => ({ getToken: jest.fn().mockResolvedValue('session-token') }));
jest.mock('react-native-keychain', () => ({ resetGenericPassword: jest.fn().mockResolvedValue(true) }));
jest.mock('react-native-share', () => ({ open: jest.fn().mockResolvedValue({ success: true }) }));
const originalFileReader = globalThis.FileReader;

beforeEach(async () => {
  jest.clearAllMocks();
  await AsyncStorage.clear();
  (getToken as jest.Mock).mockResolvedValue('session-token');
  globalThis.fetch = jest.fn();
});

afterEach(() => {
  jest.restoreAllMocks();
  globalThis.FileReader = originalFileReader;
});

it('uses only the current HTTPS CRM endpoint', () => {
  expect(API_BASE_URL).toBe('https://cofrac.geniuscontrole.com/api');
  expect(STORAGE_NAMESPACE).toContain(encodeURIComponent(API_BASE_URL));
});

it('does not use a response from a session that changed while the request was running', async () => {
  (getToken as jest.Mock).mockResolvedValueOnce('old-token').mockResolvedValueOnce('new-token');
  (globalThis.fetch as jest.Mock).mockResolvedValue({ ok: true, status: 200, text: async () => '{"private":"old user"}' });
  await expect(apiFetch('/mobile/planning', { auth: true })).rejects.toMatchObject({ status: 401 });
});

it('preserves the HTTP status for an HTML maintenance error', async () => {
  (globalThis.fetch as jest.Mock).mockResolvedValue({ ok: false, status: 503, text: async () => '<html>maintenance</html>' });
  await expect(apiFetch('/mobile/planning', { auth: true })).rejects.toMatchObject({ status: 503 });
});

it('distinguishes a network failure from a revoked API session', async () => {
  (globalThis.fetch as jest.Mock).mockRejectedValue(new TypeError('network'));
  await expect(apiFetch('/mobile/planning', { auth: true })).rejects.toBeInstanceOf(NetworkError);
  (globalThis.fetch as jest.Mock).mockResolvedValue({ ok: false, status: 401, text: async () => '{"message":"Session expiree"}' });
  await expect(apiFetch('/mobile/planning', { auth: true })).rejects.toBeInstanceOf(ApiError);
});

it.each([
  'https://example.invalid/stolen.pdf',
  'https://cofrac.geniuscontrole.com.evil.invalid/api/mobile/document',
  'https://cofrac.geniuscontrole.com/v2/documents/1',
  `${API_BASE_URL}/mobile/\\example.invalid/document`,
])('never sends a bearer token to an untrusted document URL: %s', async url => {
  await expect(openSecureDocument({ url, name: 'test.pdf' } as PlanningAppointmentDocument)).rejects.toThrow();
  expect(globalThis.fetch).not.toHaveBeenCalled();
});

function mockPdfDownload() {
  const url = `${API_BASE_URL}/mobile/review/documents/1`;
  (globalThis.fetch as jest.Mock).mockResolvedValue({
    ok: true,
    url,
    headers: { get: (name: string) => ({
      'content-type': 'application/pdf; charset=binary',
      'content-disposition': 'inline; filename="demonstration.pdf"',
    }[name] ?? null) },
    blob: async () => ({ size: 4, type: 'application/octet-stream' }),
  });
  const reader = {
    result: 'data:application/octet-stream;base64,JVBERg==',
    onload: null as null | (() => void),
    readAsDataURL() { this.onload?.(); },
  };
  globalThis.FileReader = jest.fn(() => reader) as unknown as typeof FileReader;
  return { url, name: 'demonstration.pdf' } as PlanningAppointmentDocument;
}

it('opens Android PDFs from the private cache with the server MIME type and one extension', async () => {
  jest.replaceProperty(Platform, 'OS', 'android');
  await openSecureDocument(mockPdfDownload());
  expect(Share.open).toHaveBeenCalledWith(expect.objectContaining({
    url: 'data:application/pdf;base64,JVBERg==',
    type: 'application/pdf',
    filename: 'demonstration',
    useInternalStorage: true,
    failOnCancel: false,
  }));
});

it('keeps the PDF extension for the iOS document viewer', async () => {
  jest.replaceProperty(Platform, 'OS', 'ios');
  await openSecureDocument(mockPdfDownload());
  expect(Share.open).toHaveBeenCalledWith(expect.objectContaining({ filename: 'demonstration.pdf' }));
});

it('does not open a downloaded document after the session has changed', async () => {
  const document = mockPdfDownload();
  (getToken as jest.Mock).mockResolvedValueOnce('old-token').mockResolvedValueOnce('new-token');
  await expect(openSecureDocument(document)).rejects.toMatchObject({ status: 401 });
  expect(Share.open).not.toHaveBeenCalled();
});

it('removes legacy credentials and data once without deleting the new CRM namespace', async () => {
  await AsyncStorage.setItem('tech-calendar.cached-user', '{"id":1}');
  await AsyncStorage.setItem(`${STORAGE_NAMESPACE}.cached-user`, '{"id":99}');
  await discardLegacyServerSession();
  expect(Keychain.resetGenericPassword).toHaveBeenCalledTimes(3);
  expect(await AsyncStorage.getItem('tech-calendar.cached-user')).toBeNull();
  expect(await AsyncStorage.getItem(`${STORAGE_NAMESPACE}.cached-user`)).toBe('{"id":99}');
  await discardLegacyServerSession();
  expect(Keychain.resetGenericPassword).toHaveBeenCalledTimes(3);
});

it('expires offline identity and planning after 24 hours', async () => {
  const user = { id: 1, notification_mail_enabled: false, notification_push_enabled: false } as MobileUser;
  await setCachedUser(user);
  expect((await getCachedUser())?.id).toBe(1);
  await AsyncStorage.setItem(`${STORAGE_NAMESPACE}.cached-user-at`, String(Date.now() - 25 * 3600000));
  await AsyncStorage.setItem(`${STORAGE_NAMESPACE}.cached-planning-info`, JSON.stringify({ cached_at: new Date(Date.now() - 25 * 3600000).toISOString() }));
  await AsyncStorage.setItem(`${STORAGE_NAMESPACE}.cached-planning`, '{"appointments":[{"id":123}]}');
  expect(await getCachedUser()).toBeNull();
  expect(await getCachedPlanning()).toBeNull();
});
