import Share from 'react-native-share';
import { Platform } from 'react-native';
import { API_BASE_URL } from '../config';
import { getToken } from '../storage/secure';
import { ApiError, NetworkError } from './client';
import { PlanningAppointmentDocument } from '../types/api';

export async function openSecureDocument(document: PlanningAppointmentDocument): Promise<void> {
  const url = document.url;
  const prefix = `${API_BASE_URL}/mobile/`;
  if (!url || !url.startsWith(prefix) || [...url].some(character => character.charCodeAt(0) <= 32 || character === '\\')) {
    throw new Error('Ce document doit être actualisé depuis le CRM.');
  }
  const token = await getToken();
  if (!token) {
    throw new ApiError('Reconnecte-toi pour ouvrir ce document.', 401);
  }
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 60000);
  let data: string;
  let type: string;
  let downloadName = document.name;
  try {
    const options: RequestInit & { redirect: 'error' } = {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/octet-stream' },
      redirect: 'error', signal: controller.signal,
    };
    const response = await fetch(`${url}${url.includes('?') ? '&' : '?'}preview=1`, options);
    if (!response.ok) {
      throw new ApiError('Ce document est indisponible ou ton affectation a changé.', response.status);
    }
    if (response.url && !response.url.startsWith(prefix)) {
      throw new Error('Le document a été redirigé vers une adresse non autorisée.');
    }
    if (Number(response.headers.get('content-length')) > 30 * 1024 * 1024) {
      throw new Error('Ce document dépasse 30 Mo. Consulte-le depuis le CRM.');
    }
    const blob = await response.blob();
    if (blob.size > 30 * 1024 * 1024) {
      throw new Error('Ce document dépasse 30 Mo. Consulte-le depuis le CRM.');
    }
    type = response.headers.get('content-type')?.split(';')[0].trim() || blob.type || 'application/octet-stream';
    const disposition = response.headers.get('content-disposition') || '';
    const encodedName = disposition.match(/filename\*=utf-8''([^;]+)/i)?.[1];
    const plainName = disposition.match(/filename="([^"]+)"/i)?.[1];
    try { downloadName = encodedName ? decodeURIComponent(encodedName) : plainName || document.name; } catch { /* Keep the displayed name if the header is malformed. */ }
    data = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result).replace(/^data:[^;,]*;/, `data:${type};`));
      reader.onerror = () => reject(new Error('Lecture du document impossible.'));
      reader.readAsDataURL(blob);
    });
  } catch (error) {
    if (controller.signal.aborted) {
      throw new NetworkError('Le téléchargement a pris trop de temps. Réessaie.');
    }
    throw error;
  } finally {
    clearTimeout(timeout);
  }
  if (await getToken() !== token) {
    throw new ApiError('La session a changé. Rouvre le document après connexion.', 401);
  }
  const filename = [...downloadName].map(character => character.charCodeAt(0) < 32 || ['/', '\\'].includes(character) ? '-' : character).join('');
  await Share.open({ url: data, type, filename: Platform.OS === 'android' ? filename.replace(/\.[^.]+$/, '') : filename,
    useInternalStorage: true, failOnCancel: false });
}
