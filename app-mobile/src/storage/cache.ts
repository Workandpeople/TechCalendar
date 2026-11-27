import AsyncStorage from '@react-native-async-storage/async-storage';
import { MobileUser, PlanningCacheInfo, PlanningPayload } from '../types/api';
import { STORAGE_NAMESPACE } from '../config';

const USER_CACHE_KEY = `${STORAGE_NAMESPACE}.cached-user`;
const USER_CACHE_TIME_KEY = `${STORAGE_NAMESPACE}.cached-user-at`;
const MAX_OFFLINE_AGE_MS = 24 * 60 * 60 * 1000;
const PLANNING_CACHE_KEY = `${STORAGE_NAMESPACE}.cached-planning`;
const PLANNING_CACHE_INFO_KEY = `${STORAGE_NAMESPACE}.cached-planning-info`;
const BIOMETRIC_ONBOARDING_ASKED_KEY = `${STORAGE_NAMESPACE}.biometric-onboarding-asked`;
const PUSH_ONBOARDING_DECISION_KEY = `${STORAGE_NAMESPACE}.push-onboarding-decision`;

export type PushOnboardingDecision = 'accepted' | 'declined';

export async function setCachedUser(user: MobileUser): Promise<void> {
  await Promise.all([AsyncStorage.setItem(USER_CACHE_KEY, JSON.stringify(user)), AsyncStorage.setItem(USER_CACHE_TIME_KEY, String(Date.now()))]);
}

export async function getCachedUser(): Promise<MobileUser | null> {
  const cachedAt = Number(await AsyncStorage.getItem(USER_CACHE_TIME_KEY));
  if (!cachedAt || Date.now() - cachedAt > MAX_OFFLINE_AGE_MS || cachedAt > Date.now() + 60000) {
    return null;
  }
  const user = await readJson<MobileUser>(USER_CACHE_KEY);

  return user ? normalizeCachedUser(user) : null;
}

export async function setCachedPlanning(planning: PlanningPayload): Promise<void> {
  const cacheInfo: PlanningCacheInfo = {
    cached_at: new Date().toISOString(),
    generated_at: planning.generated_at ?? null,
  };

  await Promise.all([
    AsyncStorage.setItem(PLANNING_CACHE_KEY, JSON.stringify(planning)),
    AsyncStorage.setItem(PLANNING_CACHE_INFO_KEY, JSON.stringify(cacheInfo)),
  ]);
}

export async function getCachedPlanning(): Promise<PlanningPayload | null> {
  const info = await readJson<PlanningCacheInfo>(PLANNING_CACHE_INFO_KEY);
  const cachedAt = Date.parse(info?.cached_at || '');
  if (!Number.isFinite(cachedAt) || Date.now() - cachedAt > MAX_OFFLINE_AGE_MS || cachedAt > Date.now() + 60000) {
    return null;
  }
  return readJson<PlanningPayload>(PLANNING_CACHE_KEY);
}

export async function getCachedPlanningInfo(): Promise<PlanningCacheInfo | null> {
  const cachedInfo = await readJson<PlanningCacheInfo>(PLANNING_CACHE_INFO_KEY);

  if (cachedInfo) {
    return cachedInfo;
  }

  const planning = await getCachedPlanning();

  return planning
    ? { cached_at: planning.generated_at ?? new Date(0).toISOString(), generated_at: planning.generated_at ?? null }
    : null;
}

export async function clearCachedSession(): Promise<void> {
  await Promise.all([
    AsyncStorage.removeItem(USER_CACHE_KEY),
    AsyncStorage.removeItem(USER_CACHE_TIME_KEY),
    AsyncStorage.removeItem(PLANNING_CACHE_KEY),
    AsyncStorage.removeItem(PLANNING_CACHE_INFO_KEY),
  ]);
}

export async function wasBiometricOnboardingAsked(): Promise<boolean> {
  return await AsyncStorage.getItem(BIOMETRIC_ONBOARDING_ASKED_KEY) === 'true';
}

export async function markBiometricOnboardingAsked(): Promise<void> {
  await AsyncStorage.setItem(BIOMETRIC_ONBOARDING_ASKED_KEY, 'true');
}

export async function getPushOnboardingDecision(): Promise<PushOnboardingDecision | null> {
  const decision = await AsyncStorage.getItem(PUSH_ONBOARDING_DECISION_KEY);

  return decision === 'accepted' || decision === 'declined' ? decision : null;
}

export async function setPushOnboardingDecision(decision: PushOnboardingDecision): Promise<void> {
  await AsyncStorage.setItem(PUSH_ONBOARDING_DECISION_KEY, decision);
}

async function readJson<T>(key: string): Promise<T | null> {
  const raw = await AsyncStorage.getItem(key);

  if (!raw) {
    return null;
  }

  try {
    return JSON.parse(raw) as T;
  } catch {
    await AsyncStorage.removeItem(key);
    return null;
  }
}

function normalizeCachedUser(user: MobileUser): MobileUser {
  return {
    ...user,
    notification_mail_enabled: user.notification_mail_enabled ?? true,
    notification_push_enabled: user.notification_push_enabled ?? true,
  };
}
