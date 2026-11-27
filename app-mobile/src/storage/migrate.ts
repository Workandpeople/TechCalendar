import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Keychain from 'react-native-keychain';
import { STORAGE_NAMESPACE } from '../config';

export async function discardLegacyServerSession(): Promise<void> {
  const marker = `${STORAGE_NAMESPACE}.migration-complete`;
  if (await AsyncStorage.getItem(marker) === 'true') {
    return;
  }

  // Old user IDs and tokens must never be reused against a different CRM database.
  await Promise.all([
    ...['cached-user', 'cached-planning', 'cached-planning-info', 'biometric-onboarding-asked', 'push-onboarding-decision']
      .map(key => AsyncStorage.removeItem(`tech-calendar.${key}`)),
    ...['mobile-token', 'offline-credentials', 'biometric-credentials']
      .map(key => Keychain.resetGenericPassword({ service: `tech-calendar.${key}` })),
  ]);
  await AsyncStorage.setItem(marker, 'true');
}
