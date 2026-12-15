/**
 * API Client — menghubungkan React ke PHP backend di Rumahweb
 * Dilengkapi header autentikasi Bearer/X-Admin-Token & same-origin credentials
 */

export const BASE_URL = (import.meta as any).env?.VITE_API_URL ?? '/api';

function getStoredAdminToken(): string {
  try {
    return sessionStorage.getItem('admin_session_id') || '';
  } catch {
    return '';
  }
}

function buildAuthHeaders(extra?: Record<string, string>): Record<string, string> {
  const headers: Record<string, string> = { ...(extra || {}) };
  const token = getStoredAdminToken();
  if (token) {
    headers['Authorization'] = `Bearer ${token}`;
    headers['X-Admin-Token'] = token;
  }
  return headers;
}

export class ApiError extends Error {
  status: number;
  constructor(message: string, status: number) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
  }
}

async function request<T>(
  endpoint: string,
  method: 'GET' | 'POST' | 'PUT' | 'DELETE' = 'GET',
  body?: object,
  params?: Record<string, string>,
  timeoutMs: number = 20000
): Promise<T> {
  const base = BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL;
  const url = new URL(`${base}/${endpoint}`);
  if (params) {
    Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);

  try {
    const res = await fetch(url.toString(), {
      method,
      headers: buildAuthHeaders({ 'Content-Type': 'application/json' }),
      credentials: 'same-origin',
      body: body ? JSON.stringify(body) : undefined,
      signal: controller.signal,
    });

    clearTimeout(timer);

    const contentType = res.headers.get('content-type') ?? '';
    if (!contentType.includes('application/json')) {
      throw new ApiError('API return non-JSON format (HTML/text). Make sure PHP server is running.', res.status);
    }

    if (!res.ok) {
      const err = await res.json().catch(() => ({ error: 'Unknown error' }));
      throw new ApiError(err.error ?? `HTTP ${res.status}`, res.status);
    }

    return res.json() as Promise<T>;
  } catch (err: any) {
    clearTimeout(timer);
    if (err.name === 'AbortError') {
      throw new ApiError(`API request timeout (${timeoutMs}ms) to ${endpoint}`, 408);
    }
    throw err;
  }
}

// ── UPLOAD IMAGE ───────────────────────────────────────────────
/**
 * Upload gambar ke server via multipart/form-data
 * Return URL path gambar yang tersimpan di server
 * Fallback ke base64 jika upload gagal (mis. mode offline)
 */
export async function uploadImage(
  file: File,
  options?: { maxWidth?: number; quality?: number }
): Promise<string> {
  const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
  if (file.type && !allowedTypes.includes(file.type)) {
    throw new Error('Tipe file tidak diizinkan. Gunakan gambar JPEG, PNG, WebP, atau GIF.');
  }
  if (file.size > 10 * 1024 * 1024) {
    throw new Error('Ukuran file terlalu besar. Maksimum 10MB.');
  }

  const base = BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL;
  const url = `${base}/upload.php`;

  const formData = new FormData();
  formData.append('image', file);
  if (options?.maxWidth) formData.append('maxWidth', String(options.maxWidth));
  if (options?.quality) formData.append('quality', String(options.quality));

  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: buildAuthHeaders(),
      credentials: 'same-origin',
      body: formData,
      // Jangan set Content-Type header agar browser set boundary otomatis
    });

    const contentType = res.headers.get('content-type') ?? '';
    if (!contentType.includes('application/json')) {
      throw new Error('Upload API returned non-JSON response');
    }

    const data = await res.json();
    if (!res.ok) {
      throw new ApiError(data.error ?? `Upload failed (HTTP ${res.status})`, res.status);
    }

    return data.url;
  } catch (err) {
    if (err instanceof ApiError && (err.status === 401 || err.status === 422 || err.status === 429)) {
      throw err;
    }
    console.warn('File upload gagal, fallback ke base64:', err);
    return fileToBase64(file);
  }
}

/**
 * Upload gambar base64 ke server (untuk foto yang sudah di-compress di browser)
 */
export async function uploadBase64Image(
  base64: string,
  options?: { maxWidth?: number; quality?: number }
): Promise<string> {
  if (!base64.startsWith('data:image/')) {
    return base64;
  }

  const base = BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL;
  const url = `${base}/upload.php`;

  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: buildAuthHeaders({ 'Content-Type': 'application/json' }),
      credentials: 'same-origin',
      body: JSON.stringify({
        base64,
        maxWidth: options?.maxWidth ?? 1200,
        quality: options?.quality ?? 80,
      }),
    });

    const contentType = res.headers.get('content-type') ?? '';
    if (!contentType.includes('application/json')) {
      throw new Error('Upload API returned non-JSON response');
    }

    const data = await res.json();
    if (!res.ok) {
      throw new ApiError(data.error ?? `Upload failed (HTTP ${res.status})`, res.status);
    }

    return data.url;
  } catch (err) {
    if (err instanceof ApiError && (err.status === 401 || err.status === 422 || err.status === 429)) {
      throw err;
    }
    console.warn('Base64 upload gagal, gunakan base64 asli:', err);
    return base64;
  }
}

function fileToBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onloadend = () => resolve(reader.result as string);
    reader.onerror = reject;
    reader.readAsDataURL(file);
  });
}

// ── BUSES ──────────────────────────────────────────────────
export const apiBuses = {
  getAll: ()                    => request<any[]>('buses.php'),
  create: (data: object)        => request<{ success: boolean; id: string }>('buses.php', 'POST', data, undefined, 12000),
  update: (id: string, data: object) => request<any>('buses.php', 'PUT', data, { id }, 12000),
  remove: (id: string)          => request<any>('buses.php', 'DELETE', undefined, { id }),
};

// ── BLOGS ──────────────────────────────────────────────────
export const apiBlogs = {
  getAll:        ()                    => request<any[]>('blogs.php', 'GET', undefined, { all: '1' }),
  getPublished:  ()                    => request<any[]>('blogs.php'),
  create:        (data: object)        => request<{ success: boolean; id: string }>('blogs.php', 'POST', data, undefined, 12000),
  update:        (id: string, data: object) => request<any>('blogs.php', 'PUT', data, { id }, 12000),
  remove:        (id: string)          => request<any>('blogs.php', 'DELETE', undefined, { id }),
  incrementView: (id: string)          => request<any>('blogs.php', 'PUT', { incrementViews: true }, { id }),
};

// ── BANNERS ────────────────────────────────────────────────
export const apiBanners = {
  getAll:         ()                    => request<any[]>('banners.php', 'GET', undefined, { all: '1' }),
  getActive:      ()                    => request<any[]>('banners.php'),
  create:         (data: object)        => request<{ success: boolean; id: string }>('banners.php', 'POST', data, undefined, 12000),
  update:         (id: string, data: object) => request<any>('banners.php', 'PUT', data, { id }, 12000),
  remove:         (id: string)          => request<any>('banners.php', 'DELETE', undefined, { id }),
  toggleStatus:   (id: string)          => request<any>('banners.php', 'PUT', { toggleStatus: true }, { id }),
  incrementKlik:  (id: string)          => request<any>('banners.php', 'PUT', { incrementKlik: true }, { id }),
};

// ── MESSAGES ───────────────────────────────────────────────
export const apiMessages = {
  getAll:       ()              => request<any[]>('messages.php'),
  create:       (data: object)  => request<{ success: boolean; id: string }>('messages.php', 'POST', data),
  toggleDibaca: (id: string)    => request<any>('messages.php', 'PUT', { toggleDibaca: true }, { id }),
  remove:       (id: string)    => request<any>('messages.php', 'DELETE', undefined, { id }),
};

// ── PHOTOS ─────────────────────────────────────────────────
export const apiPhotos = {
  getAll: ()                    => request<any[]>('photos.php'),
  create: (data: object)        => request<{ success: boolean; id: string; foto: string }>('photos.php', 'POST', data, undefined, 12000),
  update: (id: string, data: object) => request<any>('photos.php', 'PUT', data, { id }, 12000),
  remove: (id: string)          => request<any>('photos.php', 'DELETE', undefined, { id }),
};

// ── BACKGROUNDS ────────────────────────────────────────────
export const apiBackgrounds = {
  getAll: ()                    => request<any[]>('backgrounds.php', 'GET', undefined, { all: '1' }),
  getActive: ()                 => request<any[]>('backgrounds.php'),
  create: (data: object)        => request<{ success: boolean; id: string; foto: string; is_active: number }>('backgrounds.php', 'POST', data, undefined, 12000),
  update: (id: string, data: object) => request<any>('backgrounds.php', 'PUT', data, { id }, 12000),
  toggleActive: (id: string)    => request<any>('backgrounds.php', 'PUT', { toggleActive: true }, { id }),
  remove: (id: string)          => request<any>('backgrounds.php', 'DELETE', undefined, { id }),
};

// ── STATS ──────────────────────────────────────────────────
export const apiStats = {
  getAll:    ()                                                           => request<any[]>('stats.php'),
  increment: (type: 'views' | 'bookingDirect' | 'kontakFormSubmit')     => request<any>('stats.php', 'POST', { type }),
};

// ── SYSTEM ─────────────────────────────────────────────────
export const apiSystem = {
  login: (username: string, password: string) =>
    request<{ status: string; session_id: string; username: string }>('system.php?action=login', 'POST', { username, password }, undefined, 10000),
  verify: () =>
    request<{ authenticated: boolean; username: string }>('system.php?action=verify', 'GET', undefined, undefined, 6000),
  logout: () =>
    request<any>('system.php?action=logout', 'POST', {}),
  heartbeat: () =>
    request<any>('system.php?action=heartbeat', 'POST', {}),
  logAction: (_username: string, action: string, details: string) =>
    request<any>('system.php?action=log', 'POST', { action, details }),
  getLogs: () =>
    request<any[]>('system.php?action=logs'),
  getActiveUsers: () =>
    request<any[]>('system.php?action=active_users'),
  downloadBackup: async () => {
    const base = BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL;
    const url = `${base}/system.php?action=backup`;
    const res = await fetch(url, {
      method: 'GET',
      headers: buildAuthHeaders(),
      credentials: 'same-origin',
    });
    if (!res.ok) {
      const contentType = res.headers.get('content-type') ?? '';
      if (contentType.includes('application/json')) {
        const err = await res.json().catch(() => ({ error: 'Gagal mengunduh backup' }));
        throw new ApiError(err.error ?? `HTTP ${res.status}`, res.status);
      }
      throw new ApiError(`Gagal mengunduh backup (HTTP ${res.status})`, res.status);
    }
    const blob = await res.blob();
    const disposition = res.headers.get('content-disposition') ?? '';
    const match = disposition.match(/filename="?([A-Za-z0-9_.\-]+)"?/);
    const filename = match ? match[1] : `backup_db_${new Date().toISOString().slice(0, 10)}.sql`;

    const blobUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = blobUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(blobUrl), 10000);
  },
};
