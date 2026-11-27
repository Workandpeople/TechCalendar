import { PermissionsAndroid, Platform } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { STORAGE_NAMESPACE } from '../config';
import { getApp } from '@react-native-firebase/app';
import {
  AuthorizationStatus,
  hasPermission,
  getInitialNotification,
  getMessaging,
  getToken,
  deleteToken,
  onMessage,
  onNotificationOpenedApp,
  onTokenRefresh,
  registerDeviceForRemoteMessages,
  requestPermission,
  setAutoInitEnabled,
} from '@react-native-firebase/messaging';
import type { RemoteMessage } from '@react-native-firebase/messaging';
import { registerPushToken } from '../api/preferences';
import { getPushOnboardingDecision, setPushOnboardingDecision } from '../storage/cache';

type MessageHandler = (message: RemoteMessage) => void;

export async function registerForPushNotifications(): Promise<boolean> {
  const messaging = getMessagingInstance();

  if (!messaging) {
    return false;
  }

  try {
    if (Platform.OS === 'android' && Number(Platform.Version) >= 33) {
      const permission = await PermissionsAndroid.request(PermissionsAndroid.PERMISSIONS.POST_NOTIFICATIONS);
      if (permission !== PermissionsAndroid.RESULTS.GRANTED) {
        return false;
      }
    }
    const permission = await requestPermission(messaging);
    if (!isPermissionAuthorized(permission)) {
      return false;
    }

    await setPushOnboardingDecision('accepted');
    return await registerCurrentDeviceToken(messaging);
  } catch {
    return false;
  }
}

export async function registerPushTokenIfAuthorized(): Promise<boolean> {
  if (await getPushOnboardingDecision() !== 'accepted') {
    return false;
  }
  const messaging = getMessagingInstance();

  if (!messaging) {
    return false;
  }

  try {
    if (Platform.OS === 'android' && Number(Platform.Version) >= 33
      && !await PermissionsAndroid.check(PermissionsAndroid.PERMISSIONS.POST_NOTIFICATIONS)) {
      return false;
    }
    const permission = await hasPermission(messaging);

    if (!isPermissionAuthorized(permission)) {
      return false;
    }

    return await registerCurrentDeviceToken(messaging);
  } catch {
    return false;
  }
}

export function subscribeToPushTokenRefresh(): () => void {
  const messaging = getMessagingInstance();

  if (!messaging) {
    return () => undefined;
  }

  return onTokenRefresh(messaging, token => {
    registerPushToken(token, Platform.OS === 'ios' || Platform.OS === 'android' ? Platform.OS : 'unknown').catch(() => undefined);
  });
}

export function subscribeToForegroundMessages(handler: MessageHandler): () => void {
  const messaging = getMessagingInstance();

  if (!messaging) {
    return () => undefined;
  }

  return onMessage(messaging, handler);
}

export function subscribeToNotificationOpens(handler: MessageHandler): () => void {
  const messaging = getMessagingInstance();

  if (!messaging) {
    return () => undefined;
  }

  return onNotificationOpenedApp(messaging, handler);
}

export async function getOpeningNotification(): Promise<RemoteMessage | null> {
  const messaging = getMessagingInstance();

  if (!messaging) {
    return null;
  }

  try {
    return await getInitialNotification(messaging);
  } catch {
    return null;
  }
}

function getMessagingInstance() {
  try {
    return getMessaging(getApp());
  } catch {
    return null;
  }
}

function isPermissionAuthorized(permission: number): boolean {
  return permission === AuthorizationStatus.AUTHORIZED
    || permission === AuthorizationStatus.PROVISIONAL;
}

async function registerCurrentDeviceToken(messaging: NonNullable<ReturnType<typeof getMessagingInstance>>): Promise<boolean> {
  const migrationKey = `${STORAGE_NAMESPACE}.firebase-origin-migrated`;
  if (await AsyncStorage.getItem(migrationKey) !== 'true') {
    // Revoke the installation token that may still be registered on the retired CRM.
    await deleteToken(messaging);
    await AsyncStorage.setItem(migrationKey, 'true');
  }
  await setAutoInitEnabled(messaging, true);
  await registerDeviceForRemoteMessages(messaging);
  const token = await getToken(messaging);

  if (!token) {
    return false;
  }

  await registerPushToken(token, Platform.OS === 'ios' || Platform.OS === 'android' ? Platform.OS : 'unknown');

  return true;
}

export async function deactivateDevicePush(): Promise<void> {
  const messaging = getMessagingInstance();
  if (messaging) {
    await setAutoInitEnabled(messaging, false);
    await deleteToken(messaging);
  }
}
