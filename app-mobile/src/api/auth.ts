import { ApiError, apiFetch, isNetworkError } from './client';
import { ChangePasswordPayload, ForgotPasswordPayload, LoginPayload, MobileUser } from '../types/api';
import { clearCachedSession, getCachedUser, setCachedUser } from '../storage/cache';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { STORAGE_NAMESPACE } from '../config';
import { deactivateDevicePush } from '../notifications/push';
import {
  clearToken,
  clearOfflineCredentials,
  clearBiometricCredentials,
  getOfflineCredentials,
  setOfflineCredentials,
  setToken,
} from '../storage/secure';

export async function login(email: string, password: string): Promise<MobileUser> {
  const payload = await apiFetch<LoginPayload>('/mobile/login', {
    method: 'POST',
    body: JSON.stringify({
      email,
      password,
      device_name: 'Tech Calendar mobile',
    }),
  });

  const cached = await getCachedUser();
  if (!cached || cached.id !== payload.user.id) {
    await clearCachedSession();
    if (cached) { await clearBiometricCredentials(); }
  }
  await setToken(payload.token);
  await setOfflineCredentials(email, password);
  await setCachedUser(payload.user);

  return payload.user;
}

export async function requestPasswordReset(email: string): Promise<string> {
  const payload = await apiFetch<ForgotPasswordPayload>('/mobile/forgot-password', {
    method: 'POST',
    body: JSON.stringify({
      email,
    }),
  });

  return payload.message;
}

export async function offlineLogin(email: string, password: string): Promise<MobileUser | null> {
  const credentials = await getOfflineCredentials();
  const cachedUser = await getCachedUser();

  if (!credentials || !cachedUser) {
    return null;
  }

  const normalizedEmail = email.trim().toLowerCase();

  if (credentials.email !== normalizedEmail || credentials.password !== password) {
    return null;
  }

  return cachedUser;
}

export async function restoreOnlineSessionFromOfflineCredentials(): Promise<MobileUser> {
  const credentials = await getOfflineCredentials();

  if (!credentials) {
    throw new Error('Aucune session hors ligne disponible sur ce téléphone.');
  }

  return login(credentials.email, credentials.password);
}

export async function me(): Promise<MobileUser> {
  const payload = await apiFetch<{ user: MobileUser }>('/mobile/me', {
    auth: true,
  });

  await setCachedUser(payload.user);

  return payload.user;
}

export async function changeFirstPassword(password: string, passwordConfirmation: string): Promise<MobileUser> {
  const payload = await apiFetch<ChangePasswordPayload>('/mobile/first-password', {
    auth: true,
    method: 'POST',
    body: JSON.stringify({
      password,
      password_confirmation: passwordConfirmation,
    }),
  });

  await setCachedUser(payload.user);
  await setOfflineCredentials(payload.user.email, password);

  return payload.user;
}

export async function logout(): Promise<void> {
  try {
    const pushToken = await AsyncStorage.getItem(`${STORAGE_NAMESPACE}.registered-push-token`);
    await apiFetch('/mobile/logout', {
      auth: true,
      method: 'POST',
      body: JSON.stringify({ push_token: pushToken }),
    });
  } catch (exception) {
    if (!isNetworkError(exception) && !(exception instanceof ApiError && exception.status === 401)) {
      throw exception;
    }
  } finally {
    await clearLocalSession();
  }
}

export async function clearLocalSession(): Promise<void> {
  deactivateDevicePush().catch(() => undefined);
  await Promise.all([clearToken(), clearOfflineCredentials(), clearBiometricCredentials(), clearCachedSession(),
    AsyncStorage.removeItem(`${STORAGE_NAMESPACE}.registered-push-token`)]);
}
