import { API_BASE_URL as generatedApiBaseUrl } from './config.generated';

export const API_BASE_URL = generatedApiBaseUrl.replace(/\/$/, '');
export const STORAGE_NAMESPACE = `tech-calendar.crm-v2.${encodeURIComponent(API_BASE_URL)}`;
