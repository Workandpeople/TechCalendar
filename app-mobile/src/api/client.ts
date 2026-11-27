import { API_BASE_URL } from '../config';
import { getToken } from '../storage/secure';

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string[]>;

  constructor(message: string, status: number, errors?: Record<string, string[]>) {
    super(message);
    this.status = status;
    this.errors = errors;
  }
}

export class NetworkError extends Error {
  constructor(message = 'Connexion réseau indisponible.') {
    super(message);
  }
}

type ApiOptions = Omit<RequestInit, 'headers'> & {
  auth?: boolean;
  headers?: Record<string, string>;
};

export async function apiFetch<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const { auth = false, headers, ...rest } = options;
  const isMultipart = rest.body instanceof FormData;
  const mergedHeaders: Record<string, string> = {
    Accept: 'application/json',
    ...headers,
  };

  if (!isMultipart) {
    mergedHeaders['Content-Type'] = 'application/json';
  }

  if (auth) {
    const token = await getToken();
    if (token) {
      mergedHeaders.Authorization = `Bearer ${token}`;
    }
  }

  let response: Response;
  let text: string;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 30000);

  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      ...rest,
      headers: mergedHeaders,
      signal: rest.signal ?? controller.signal,
    });
    text = await response.text();
  } catch {
    throw new NetworkError();
  } finally {
    clearTimeout(timeout);
  }
  if (auth && mergedHeaders.Authorization !== `Bearer ${await getToken()}`) {
    throw new ApiError('La session a changé. Reconnecte-toi au CRM.', 401);
  }
  let data: any = null;
  if (text) {
    try {
      data = JSON.parse(text);
    } catch {
      throw new ApiError('Le serveur est momentanément indisponible.', response.status || 502);
    }
  }

  if (!response.ok) {
    throw new ApiError(
      data?.message || 'Une erreur est survenue.',
      response.status,
      data?.errors,
    );
  }

  return data as T;
}

export function isNetworkError(exception: unknown): boolean {
  return exception instanceof NetworkError;
}
