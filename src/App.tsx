/**
 * @license
 * SPDX-License-Identifier: Apache-2.0
 */

import React, { useState, useEffect, useCallback } from 'react';
import {
  Globe,
  Lock,
  RefreshCw,
  Database,
  Loader2,
  AlertCircle
} from 'lucide-react';
import { initialBuses, initialBlogs, initialBanners, initialStats, initialMessages, initialPhotos, initialHeroBackgrounds } from './data/initialData';
import { BusArmada, BlogPost, AdBanner, VisitorStat, ContactMessage, AppViewMode, VehiclePhoto, HeroBackground } from './types';
import PublicWebsite from './components/PublicWebsite';
import { apiBuses, apiBlogs, apiBanners, apiMessages, apiStats, apiPhotos, apiBackgrounds, apiSystem, ApiError } from './api';

// Dynamic code splitting untuk memperkecil bundle size awal bagi pengunjung publik
const CreatorWorkspace = React.lazy(() => import('./components/CreatorWorkspace'));
const AdminPanel = React.lazy(() => import('./components/AdminPanel'));
const AdminLogin = React.lazy(() => import('./components/AdminLogin'));

// ── Mapper: konversi field snake_case PHP → camelCase TypeScript ─────────────
function mapBus(b: any): BusArmada {
  let fitur: string[] = [];
  if (Array.isArray(b.fitur)) {
    fitur = b.fitur;
  } else if (typeof b.fitur === 'string') {
    try { fitur = JSON.parse(b.fitur); } catch { fitur = []; }
  }
  let galeri: string[] = [];
  if (Array.isArray(b.galeri)) {
    galeri = b.galeri;
  } else if (typeof b.galeri === 'string') {
    try { galeri = JSON.parse(b.galeri); } catch {
      if (b.galeri.trim()) {
        galeri = b.galeri.split(',').map((x: string) => x.trim()).filter(Boolean);
      } else {
        galeri = [];
      }
    }
  }
  return {
    id: b.id,
    nama: b.nama,
    kategori: b.kategori,
    kapasitas: Number(b.kapasitas),
    hargaSewa: Number(b.harga_sewa ?? b.hargaSewa),
    fitur,
    foto: b.foto,
    galeri,
    deskripsi: b.deskripsi,
    status: b.status,
  };
}

function mapBlog(b: any): BlogPost {
  let galeri: string[] = [];
  if (Array.isArray(b.galeri)) {
    galeri = b.galeri;
  } else if (typeof b.galeri === 'string') {
    try { galeri = JSON.parse(b.galeri); } catch {
      if (b.galeri.trim()) {
        galeri = b.galeri.split(',').map((x: string) => x.trim()).filter(Boolean);
      } else {
        galeri = [];
      }
    }
  }
  return {
    id: b.id,
    judul: b.judul,
    ringkasan: b.ringkasan,
    konten: b.konten,
    tanggal: b.tanggal,
    penulis: b.penulis,
    foto: b.foto,
    galeri,
    status: b.status,
    views: Number(b.views),
  };
}

function mapBanner(b: any): AdBanner {
  return {
    id: b.id,
    judul: b.judul,
    deskripsi: b.deskripsi,
    foto: b.foto,
    link: b.link,
    posisi: b.posisi,
    status: b.status,
    klikCount: Number(b.klik_count ?? b.klikCount ?? 0),
  };
}

function mapMessage(m: any): ContactMessage {
  return {
    id: m.id,
    nama: m.nama,
    email: m.email,
    telepon: m.telepon,
    subjek: m.subjek,
    pesan: m.pesan,
    tanggal: m.tanggal,
    dibaca: m.dibaca === 1 || m.dibaca === true,
  };
}

function mapStat(s: any): VisitorStat {
  return {
    tanggal: s.tanggal,
    views: Number(s.views),
    pengunjungUtama: Number(s.pengunjung_utama ?? s.pengunjungUtama ?? 0),
    bookingDirect: Number(s.booking_direct ?? s.bookingDirect ?? 0),
    kontakFormSubmit: Number(s.kontak_form_submit ?? s.kontakFormSubmit ?? 0),
  };
}

function mapPhoto(p: any): VehiclePhoto {
  return {
    id: p.id,
    foto: p.foto,
    created_at: p.created_at
  };
}

function mapBackground(bg: any): HeroBackground {
  return {
    id: bg.id,
    foto: bg.foto,
    isActive: bg.is_active === 1 || bg.is_active === true || bg.isActive === true,
    created_at: bg.created_at
  };
}

// ── Mapper balik: camelCase → snake_case untuk dikirim ke PHP ─────────────────
function busToAPI(bus: Partial<BusArmada>) {
  return {
    nama: bus.nama,
    kategori: bus.kategori,
    kapasitas: bus.kapasitas,
    hargaSewa: bus.hargaSewa,
    fitur: bus.fitur,
    foto: bus.foto,
    galeri: bus.galeri,
    deskripsi: bus.deskripsi,
    status: bus.status,
  };
}

// ── Cache helper (Stale-While-Revalidate untuk instant loading) ────────────
function getCachedData<T extends unknown[]>(key: string, fallback: T, storage: Storage = localStorage): T {
  try {
    const cached = storage.getItem(key);
    if (cached) {
      const parsed: unknown = JSON.parse(cached);
      if (Array.isArray(parsed) && parsed.length > 0) return parsed as T;
    }
  } catch (e) {
    console.warn(`[Cache] Error reading ${key}:`, e);
  }
  return fallback;
}

function setCachedData(key: string, data: unknown, storage: Storage = localStorage) {
  try {
    storage.setItem(key, JSON.stringify(data));
  } catch (e) {
    console.warn(`[Cache] Storage quota exceeded for ${key}:`, e);
  }
}

function getLocalISODate(d: Date = new Date()): string {
  const year = d.getFullYear();
  const month = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

export default function App() {
  const [viewMode, setViewMode] = useState<AppViewMode>('PUBLIC_SITE');
  const [isLoggedIn, setIsLoggedIn] = useState<boolean>(() =>
    sessionStorage.getItem('admin_logged_in') === 'true' && Boolean(sessionStorage.getItem('admin_session_id'))
  );
  const [adminUsername, setAdminUsername] = useState<string>(() =>
    sessionStorage.getItem('admin_username') || 'Unknown Admin'
  );
  const [adminSessionId, setAdminSessionId] = useState<string>(() =>
    sessionStorage.getItem('admin_session_id') || ''
  );

  // Data states (diisi langsung dari cache / initialData agar render INSTAN 0ms)
  // Data sensitif admin (messages, stats, photos) disimpan di sessionStorage agar tidak menetap di localStorage
  const [buses, setBuses] = useState<BusArmada[]>(() => getCachedData('cache_buses', initialBuses));
  const [blogs, setBlogs] = useState<BlogPost[]>(() => getCachedData('cache_blogs', initialBlogs));
  const [banners, setBanners] = useState<AdBanner[]>(() => getCachedData('cache_banners', initialBanners));
  const [stats, setStats] = useState<VisitorStat[]>(() => getCachedData('cache_stats', initialStats, sessionStorage));
  const [messages, setMessages] = useState<ContactMessage[]>(() => getCachedData('cache_messages', initialMessages, sessionStorage));
  const [photos, setPhotos] = useState<VehiclePhoto[]>(() => getCachedData('cache_photos', initialPhotos, sessionStorage));
  const [heroBackgrounds, setHeroBackgrounds] = useState<HeroBackground[]>(() =>
    getCachedData('hero_backgrounds', initialHeroBackgrounds)
  );

  // Loading & error state untuk API
  // default loading = false agar render INSTAN 0ms tanpa tertahan spinner
  const [loading, setLoading] = useState<boolean>(false);
  const [isSyncing, setIsSyncing] = useState<boolean>(false);
  const [adminLoading, setAdminLoading] = useState(false);
  const [apiError, setApiError] = useState<string | null>(null);

  useEffect(() => {
    setCachedData('hero_backgrounds', heroBackgrounds);
  }, [heroBackgrounds]);

  // ── Hash router ────────────────────────────────────────────────────────────
  useEffect(() => {
    const sync = () => {
      const hash = window.location.hash;
      if (hash === '#/admin-abdi-transindo') setViewMode('ADMIN_PANEL');
      else if (hash === '#/workspace') setViewMode('WORKSPACE');
      else setViewMode('PUBLIC_SITE');
    };
    sync();
    window.addEventListener('hashchange', sync);
    return () => window.removeEventListener('hashchange', sync);
  }, []);

  // Bersihkan sisa cache PII lama dari localStorage jika pernah tersimpan sebelumnya
  useEffect(() => {
    try {
      localStorage.removeItem('cache_messages');
      localStorage.removeItem('cache_stats');
      localStorage.removeItem('cache_photos');
    } catch {
      // ignore
    }
  }, []);

  const clearClientAdminSession = useCallback(() => {
    sessionStorage.removeItem('admin_logged_in');
    sessionStorage.removeItem('admin_username');
    sessionStorage.removeItem('admin_session_id');
    sessionStorage.removeItem('cache_messages');
    sessionStorage.removeItem('cache_stats');
    sessionStorage.removeItem('cache_photos');
    setIsLoggedIn(false);
    setAdminSessionId('');
    setAdminUsername('Unknown Admin');
  }, []);

  // ── Load data publik dari API secara Non-blocking SWR ───────────────────────
  const loadPublicData = useCallback(async () => {
    setIsSyncing(true);
    setApiError(null);

    try {
      // Gunakan Promise.allSettled agar API yang cepat langsung ter-render tanpa menunggu API yang lambat
      const [busesRes, blogsRes, bannersRes, bgRes] = await Promise.allSettled([
        apiBuses.getAll(),
        apiBlogs.getPublished(),
        apiBanners.getActive(),
        apiBackgrounds.getActive(),
      ]);

      if (busesRes.status === 'fulfilled' && Array.isArray(busesRes.value)) {
        const mapped = busesRes.value.map(mapBus);
        setBuses(mapped);
        setCachedData('cache_buses', mapped);
      }

      if (blogsRes.status === 'fulfilled' && Array.isArray(blogsRes.value)) {
        const mapped = blogsRes.value.map(mapBlog);
        setBlogs(mapped);
        setCachedData('cache_blogs', mapped);
      }

      if (bannersRes.status === 'fulfilled' && Array.isArray(bannersRes.value)) {
        const mapped = bannersRes.value.map(mapBanner);
        setBanners(mapped);
        setCachedData('cache_banners', mapped);
      }

      if (bgRes.status === 'fulfilled' && Array.isArray(bgRes.value) && bgRes.value.length > 0) {
        const mapped = bgRes.value.map(mapBackground);
        setHeroBackgrounds(mapped);
        setCachedData('hero_backgrounds', mapped);
      }

      if (
        busesRes.status === 'rejected' &&
        blogsRes.status === 'rejected' &&
        bannersRes.status === 'rejected'
      ) {
        setApiError('API backend tidak merespon, menggunakan data cache lokal.');
      }
    } catch (err: any) {
      console.warn('Gagal memuat data publik dari API, menggunakan data cache lokal:', err.message);
    } finally {
      setIsSyncing(false);
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadPublicData();
  }, [loadPublicData]);

  // ── Load data admin secara Non-blocking ────────────────────────────────────
  const loadAdminData = useCallback(async () => {
    if (!sessionStorage.getItem('cache_messages')) {
      setAdminLoading(true);
    }
    try {
      try {
        const verified = await apiSystem.verify();
        if (verified.username) {
          setAdminUsername(verified.username);
          sessionStorage.setItem('admin_username', verified.username);
        }
      } catch (verifyErr: any) {
        if (verifyErr instanceof ApiError && verifyErr.status === 401) {
          clearClientAdminSession();
          return;
        }
      }

      const [messagesRes, statsRes, photosRes, allBlogsRes, allBannersRes, allBgRes] = await Promise.allSettled([
        apiMessages.getAll(),
        apiStats.getAll(),
        apiPhotos.getAll(),
        apiBlogs.getAll(),
        apiBanners.getAll(),
        apiBackgrounds.getAll(),
      ]);

      if (messagesRes.status === 'fulfilled' && Array.isArray(messagesRes.value)) {
        const mapped = messagesRes.value.map(mapMessage);
        setMessages(mapped);
        setCachedData('cache_messages', mapped, sessionStorage);
      }
      if (statsRes.status === 'fulfilled' && Array.isArray(statsRes.value)) {
        const mapped = statsRes.value.map(mapStat);
        setStats(mapped);
        setCachedData('cache_stats', mapped, sessionStorage);
      }
      if (photosRes.status === 'fulfilled' && Array.isArray(photosRes.value)) {
        const mapped = photosRes.value.map(mapPhoto);
        setPhotos(mapped);
        setCachedData('cache_photos', mapped, sessionStorage);
      }
      if (allBlogsRes.status === 'fulfilled' && Array.isArray(allBlogsRes.value)) {
        const mapped = allBlogsRes.value.map(mapBlog);
        setBlogs(mapped);
      }
      if (allBannersRes.status === 'fulfilled' && Array.isArray(allBannersRes.value)) {
        const mapped = allBannersRes.value.map(mapBanner);
        setBanners(mapped);
      }
      if (allBgRes.status === 'fulfilled' && Array.isArray(allBgRes.value) && allBgRes.value.length > 0) {
        const mapped = allBgRes.value.map(mapBackground);
        setHeroBackgrounds(mapped);
        setCachedData('hero_backgrounds', mapped);
      }
    } catch (err: any) {
      console.warn('Gagal memuat data admin dari API, pakai data cache lokal:', err.message);
    } finally {
      setAdminLoading(false);
    }
  }, [clearClientAdminSession]);

  useEffect(() => {
    if (isLoggedIn) {
      loadAdminData();
    }
  }, [isLoggedIn, loadAdminData]);

  const handleRefreshData = async () => {
    await Promise.allSettled([loadPublicData(), loadAdminData()]);
  };

  // ── Login / Logout ─────────────────────────────────────────────────────────
  const handleLoginSuccess = (username: string, sessionId: string) => {
    sessionStorage.setItem('admin_logged_in', 'true');
    sessionStorage.setItem('admin_username', username);
    sessionStorage.setItem('admin_session_id', sessionId);
    setAdminUsername(username);
    setAdminSessionId(sessionId);
    setIsLoggedIn(true);
  };

  const handleLogout = async () => {
    try {
      await apiSystem.logout();
    } catch (err) {
      console.warn('Gagal mencatat logout ke DB:', err);
    } finally {
      clearClientAdminSession();
      window.location.hash = '#/';
    }
  };

  // Heartbeat to update active status
  useEffect(() => {
    if (!isLoggedIn || !adminSessionId || !adminUsername) return;

    const interval = setInterval(async () => {
      try {
        await apiSystem.heartbeat();
      } catch (err: any) {
        if (err instanceof ApiError && err.status === 401) {
          clearClientAdminSession();
        } else {
          console.warn('Failed heartbeat ping:', err);
        }
      }
    }, 30000); // 30 seconds

    return () => clearInterval(interval);
  }, [isLoggedIn, adminSessionId, adminUsername, clearClientAdminSession]);

  // ── CRUD Buses ─────────────────────────────────────────────────────────────
  const handleUpdateBuses = async (newBuses: BusArmada[]) => {
    const prev = buses;
    let syncedBuses = [...newBuses];
    setBuses(syncedBuses); // optimistic update
    setCachedData('cache_buses', syncedBuses);

    try {
      // Cari yang ditambah & sinkronkan ID asli dari server
      const added = newBuses.filter(n => !prev.find(p => p.id === n.id));
      for (const b of added) {
        const res = await apiBuses.create(busToAPI(b));
        const finalId = res?.id || b.id;
        if (res?.id && res.id !== b.id) {
          syncedBuses = syncedBuses.map(item => item.id === b.id ? { ...item, id: res.id } : item);
          setBuses(syncedBuses);
          setCachedData('cache_buses', syncedBuses);
        }
        await apiSystem.logAction(adminUsername, 'ADD', `Menambahkan armada bus baru: ${b.nama} (ID: ${finalId})`).catch(() => {});
      }
      // Cari yang diupdate
      const updated = newBuses.filter(n => {
        const old = prev.find(p => p.id === n.id);
        return old && JSON.stringify(old) !== JSON.stringify(n);
      });
      for (const b of updated) {
        await apiBuses.update(b.id, busToAPI(b));
        await apiSystem.logAction(adminUsername, 'UPDATE', `Memperbarui armada bus: ${b.nama} (ID: ${b.id})`).catch(() => {});
      }
      // Cari yang dihapus
      const removed = prev.filter(p => !newBuses.find(n => n.id === p.id));
      for (const b of removed) {
        await apiBuses.remove(b.id);
        await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus armada bus: ${b.nama} (ID: ${b.id})`).catch(() => {});
      }
    } catch (err: any) {
      console.error('Gagal sync buses ke API:', err.message);
      setBuses(prev);
      setCachedData('cache_buses', prev);
      if (err instanceof ApiError && err.status === 401) {
        clearClientAdminSession();
        alert('Sesi admin telah berakhir. Silakan login kembali.');
        return;
      }
      alert('Gagal sinkronisasi data bus ke server: ' + err.message + '\n\nSilakan coba lagi.');
    }
  };

  // ── CRUD Blogs ─────────────────────────────────────────────────────────────
  const handleUpdateBlogs = async (newBlogs: BlogPost[]) => {
    const prev = blogs;
    let syncedBlogs = [...newBlogs];
    setBlogs(syncedBlogs);
    setCachedData('cache_blogs', syncedBlogs);

    try {
      const added = newBlogs.filter(n => !prev.find(p => p.id === n.id));
      for (const b of added) {
        const res = await apiBlogs.create({ ...b });
        const finalId = res?.id || b.id;
        if (res?.id && res.id !== b.id) {
          syncedBlogs = syncedBlogs.map(item => item.id === b.id ? { ...item, id: res.id } : item);
          setBlogs(syncedBlogs);
          setCachedData('cache_blogs', syncedBlogs);
        }
        await apiSystem.logAction(adminUsername, 'ADD', `Menambahkan artikel blog baru: ${b.judul} (ID: ${finalId})`).catch(() => {});
      }
      const updated = newBlogs.filter(n => {
        const old = prev.find(p => p.id === n.id);
        return old && JSON.stringify(old) !== JSON.stringify(n);
      });
      for (const b of updated) {
        await apiBlogs.update(b.id, { ...b });
        await apiSystem.logAction(adminUsername, 'UPDATE', `Memperbarui artikel blog: ${b.judul} (ID: ${b.id})`).catch(() => {});
      }
      const removed = prev.filter(p => !newBlogs.find(n => n.id === p.id));
      for (const b of removed) {
        await apiBlogs.remove(b.id);
        await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus artikel blog: ${b.judul} (ID: ${b.id})`).catch(() => {});
      }
    } catch (err: any) {
      console.error('Gagal sync blogs ke API:', err.message);
      setBlogs(prev);
      setCachedData('cache_blogs', prev);
      if (err instanceof ApiError && err.status === 401) {
        clearClientAdminSession();
        alert('Sesi admin telah berakhir. Silakan login kembali.');
        return;
      }
      alert('Gagal sinkronisasi data blog ke server: ' + err.message + '\n\nSilakan coba lagi.');
    }
  };

  // ── CRUD Banners ───────────────────────────────────────────────────────────
  const handleUpdateBanners = async (newBanners: AdBanner[]) => {
    const prev = banners;
    let syncedBanners = [...newBanners];
    setBanners(syncedBanners);
    setCachedData('cache_banners', syncedBanners);

    try {
      const added = newBanners.filter(n => !prev.find(p => p.id === n.id));
      for (const b of added) {
        const res = await apiBanners.create({ ...b });
        if (res?.id && res.id !== b.id) {
          syncedBanners = syncedBanners.map(item => item.id === b.id ? { ...item, id: res.id } : item);
          setBanners(syncedBanners);
          setCachedData('cache_banners', syncedBanners);
        }
        await apiSystem.logAction(adminUsername, 'ADD', `Menambahkan banner promo baru: ${b.judul} (Posisi: ${b.posisi})`).catch(() => {});
      }
      const updated = newBanners.filter(n => {
        const old = prev.find(p => p.id === n.id);
        return old && JSON.stringify(old) !== JSON.stringify(n);
      });
      for (const b of updated) {
        // Deteksi toggle status saja
        const old = prev.find(p => p.id === b.id);
        if (old && old.status !== b.status &&
            old.judul === b.judul && old.deskripsi === b.deskripsi) {
          await apiBanners.toggleStatus(b.id);
          await apiSystem.logAction(adminUsername, 'UPDATE', `Mengubah status banner: ${b.judul} menjadi ${b.status}`).catch(() => {});
        } else {
          await apiBanners.update(b.id, { ...b });
          await apiSystem.logAction(adminUsername, 'UPDATE', `Memperbarui banner promo: ${b.judul}`).catch(() => {});
        }
      }
      const removed = prev.filter(p => !newBanners.find(n => n.id === p.id));
      for (const b of removed) {
        await apiBanners.remove(b.id);
        await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus banner promo: ${b.judul}`).catch(() => {});
      }
    } catch (err: any) {
      console.error('Gagal sync banners ke API:', err.message);
      setBanners(prev);
      setCachedData('cache_banners', prev);
      if (err instanceof ApiError && err.status === 401) {
        clearClientAdminSession();
        alert('Sesi admin telah berakhir. Silakan login kembali.');
        return;
      }
      alert('Gagal sinkronisasi data banner ke server: ' + err.message + '\n\nSilakan coba lagi.');
    }
  };

  // ── CRUD Messages ──────────────────────────────────────────────────────────
  const handleUpdateMessages = async (newMessages: ContactMessage[]) => {
    const prev = messages;
    setMessages(newMessages);
    setCachedData('cache_messages', newMessages, sessionStorage);

    try {
      const removed = prev.filter(p => !newMessages.find(n => n.id === p.id));
      for (const m of removed) {
        await apiMessages.remove(m.id);
        await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus pesan masuk dari: ${m.nama} (Email: ${m.email})`).catch(() => {});
      }
      const toggled = newMessages.filter(n => {
        const old = prev.find(p => p.id === n.id);
        return old && old.dibaca !== n.dibaca;
      });
      for (const m of toggled) {
        await apiMessages.toggleDibaca(m.id);
        await apiSystem.logAction(adminUsername, 'UPDATE', `Menandai pesan masuk dari: ${m.nama} sebagai ${m.dibaca ? 'Sudah Dibaca' : 'Belum Dibaca'}`).catch(() => {});
      }
    } catch (err: any) {
      console.error('Gagal sync messages ke API:', err.message);
      setMessages(prev);
      setCachedData('cache_messages', prev, sessionStorage);
      if (err instanceof ApiError && err.status === 401) {
        clearClientAdminSession();
        alert('Sesi admin telah berakhir. Silakan login kembali.');
      }
    }
  };

  // Helper to format date like PHP's date('d M')
  const getTodayPHPFormat = () => {
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const d = new Date();
    const day = String(d.getDate()).padStart(2, '0');
    const month = months[d.getMonth()];
    return `${day} ${month}`;
  };

  // ── Analytics ─────────────────────────────────────────────────────────────
  const handleIncrementAnalytics = useCallback((type: 'views' | 'bookingDirect' | 'kontakFormSubmit') => {
    setStats(prev => {
      const todayISO = getLocalISODate();
      const todayEng = getTodayPHPFormat();
      const todayId = new Date().toLocaleDateString('id-ID', { day: '2-digit', month: 'short' }).replace('.', '');
      
      const index = prev.findIndex(s => {
        if (!s || !s.tanggal) return false;
        const t = s.tanggal.trim().toLowerCase();
        return t === todayISO ||
               t === todayEng.toLowerCase() || 
               t === todayId.toLowerCase();
      });

      if (index !== -1) {
        return prev.map((s, idx) => {
          if (idx === index) {
            return {
              ...s,
              views:              type === 'views'            ? s.views + 1            : s.views,
              bookingDirect:      type === 'bookingDirect'    ? s.bookingDirect + 1    : s.bookingDirect,
              kontakFormSubmit:   type === 'kontakFormSubmit' ? s.kontakFormSubmit + 1 : s.kontakFormSubmit,
            };
          }
          return s;
        });
      }
      return prev;
    });
    // Kirim ke API (fire and forget)
    apiStats.increment(type).catch(() => {});
  }, []);

  const handleIncrementBannerClick = (bannerId: string) => {
    setBanners(prev => prev.map(b => b.id === bannerId ? { ...b, klikCount: b.klikCount + 1 } : b));
    apiBanners.incrementKlik(bannerId).catch(() => {});
    handleIncrementAnalytics('bookingDirect');
  };

  const handleIncrementBlogViews = async (blogId: string) => {
    try {
      await apiBlogs.incrementView(blogId);
      setBlogs(prev => prev.map(b => b.id === blogId ? { ...b, views: b.views + 1 } : b));
    } catch (err: any) {
      console.error('Failed to increment blog views:', err.message);
    }
  };

  const handleAddMessage = async (newMsg: ContactMessage) => {
    setMessages(prev => [newMsg, ...prev]);
    try {
      const res = await apiMessages.create({ ...newMsg });
      if (res?.id && res.id !== newMsg.id) {
        setMessages(prev => prev.map(m => m.id === newMsg.id ? { ...m, id: res.id } : m));
      }
    } catch (err: any) {
      console.error('Gagal kirim pesan ke API:', err.message);
    }
  };

  const handleAddPhoto = async (fotoStr: string) => {
    const tempId = `photo-${Date.now()}`;
    const newPhoto: VehiclePhoto = { id: tempId, foto: fotoStr };
    setPhotos(prev => [newPhoto, ...prev]);

    try {
      const res = await apiPhotos.create({ foto: fotoStr });
      if (res && res.id) {
        setPhotos(prev => prev.map(p => p.id === tempId ? { ...p, id: res.id } : p));
        await apiSystem.logAction(adminUsername, 'ADD', `Mengunggah foto baru ke Pustaka Foto (ID: ${res.id})`).catch(() => {});
        return res.id;
      }
    } catch (err: any) {
      console.error('Gagal simpan foto ke API:', err.message);
    }
    return tempId;
  };

  const handleDeletePhoto = async (id: string) => {
    setPhotos(prev => prev.filter(p => p.id !== id));
    try {
      await apiPhotos.remove(id);
      await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus foto dari Pustaka Foto (ID: ${id})`).catch(() => {});
    } catch (err: any) {
      console.error('Gagal hapus foto dari API:', err.message);
    }
  };

  const handleAddBackground = async (fotoStr: string) => {
    const tempId = `bg-${Date.now()}`;
    const newBg: HeroBackground = { id: tempId, foto: fotoStr, isActive: true };
    setHeroBackgrounds(prev => [newBg, ...prev]);

    try {
      const res = await apiBackgrounds.create({ foto: fotoStr, isActive: true });
      if (res && res.id) {
        setHeroBackgrounds(prev => prev.map(bg => bg.id === tempId ? { ...bg, id: res.id } : bg));
        await apiSystem.logAction(adminUsername, 'ADD', `Mengunggah gambar latar belakang Hero baru (ID: ${res.id})`).catch(() => {});
        return res.id;
      }
    } catch (err: any) {
      console.error('Gagal simpan background ke API:', err.message);
    }
    return tempId;
  };

  const handleToggleBackgroundActive = async (id: string) => {
    const item = heroBackgrounds.find(bg => bg.id === id);
    const newStatus = item ? !item.isActive : false;
    setHeroBackgrounds(prev => prev.map(bg => bg.id === id ? { ...bg, isActive: !bg.isActive } : bg));
    try {
      await apiBackgrounds.toggleActive(id);
      await apiSystem.logAction(adminUsername, 'UPDATE', `Mengubah status aktif gambar latar belakang Hero (ID: ${id}) menjadi ${newStatus ? 'Aktif' : 'Nonaktif'}`).catch(() => {});
    } catch (err: any) {
      console.error('Gagal toggle status background:', err.message);
    }
  };

  const handleDeleteBackground = async (id: string) => {
    setHeroBackgrounds(prev => prev.filter(bg => bg.id !== id));
    try {
      await apiBackgrounds.remove(id);
      await apiSystem.logAction(adminUsername, 'DELETE', `Menghapus gambar latar belakang Hero (ID: ${id})`).catch(() => {});
    } catch (err: any) {
      console.error('Gagal hapus background dari API:', err.message);
    }
  };

  const handleResetDatabase = async () => {
    if (confirm('Reset database ke data awal? Seluruh data kustom akan hilang.')) {
      setBuses(initialBuses);
      setBlogs(initialBlogs);
      setBanners(initialBanners);
      setStats(initialStats);
      setMessages(initialMessages);
      await apiSystem.logAction(adminUsername, 'UPDATE', 'Melakukan reset database ke data bawaan awal (seed)').catch(() => {});
      alert('Database direset ke data awal.');
    }
  };

  // ── Loading screen ─────────────────────────────────────────────────────────
  return (
    <div className="bg-slate-50 text-slate-800 min-h-screen flex flex-col font-sans" id="main-application-shell">

      {/* API error banner — hanya muncul kalau gagal konek */}
      {apiError && (
        <div className="bg-amber-50 border-b border-amber-200 px-4 py-2 flex items-center gap-2 text-xs text-amber-800 font-sans">
          <AlertCircle className="w-4 h-4 text-amber-500 flex-shrink-0" />
          <span>Mode offline — API belum terhubung. Data menggunakan data lokal. ({apiError})</span>
        </div>
      )}

      {/* Workspace Header */}
      {viewMode === 'WORKSPACE' && (
        <header className="h-20 bg-white border-b border-slate-200 px-6 sm:px-8 flex items-center justify-between gap-4 shrink-0 z-[9999] shadow-sm overflow-x-auto">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 bg-orange-500 rounded-lg flex items-center justify-center text-white font-bold text-xl">B</div>
            <div>
              <h1 className="text-xl font-bold text-slate-900 leading-tight">BusWisata Blueprint</h1>
              <p className="text-[10px] text-slate-500 font-semibold uppercase tracking-wider mt-0.5">Developer Workspace Alur Web</p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <button onClick={() => { window.location.hash = '#/'; }} className="px-4 py-2.5 rounded-xl text-xs font-bold uppercase text-slate-600 bg-slate-50 hover:bg-slate-100 border border-slate-200 flex items-center gap-1.5 cursor-pointer">
              <Globe className="w-3.5 h-3.5" /><span>Web Publik</span>
            </button>
            <button onClick={() => { window.location.hash = '#/admin-abdi-transindo'; }} className="px-4 py-2.5 rounded-xl text-xs font-bold uppercase text-slate-600 bg-slate-50 hover:bg-slate-100 border border-slate-200 flex items-center gap-1.5 cursor-pointer">
              <Lock className="w-3.5 h-3.5" /><span>Admin Portal</span>
            </button>
          </div>
          <button onClick={handleResetDatabase} className="text-slate-500 hover:text-slate-950 px-3 py-2 text-xs font-mono border border-slate-200 hover:border-slate-300 bg-white rounded-xl flex items-center gap-1.5 transition-all shadow-sm shrink-0">
            <RefreshCw className="w-3.5 h-3.5" /><span>Reset Database</span>
          </button>
        </header>
      )}

      <div className="flex-1 flex flex-col">
        <React.Suspense
          fallback={
            <div className="min-h-[500px] flex flex-col items-center justify-center gap-3 p-8">
              <Loader2 className="w-8 h-8 text-brand-500 animate-spin" />
              <p className="text-xs text-slate-500 font-sans font-semibold">Memuat modul halaman...</p>
            </div>
          }
        >
          {viewMode === 'WORKSPACE' && <CreatorWorkspace />}

          {viewMode === 'PUBLIC_SITE' && (
            <PublicWebsite
              buses={buses}
              blogs={blogs}
              banners={banners}
              heroBackgrounds={heroBackgrounds}
              onAddMessage={handleAddMessage}
              onIncrementBannerClick={handleIncrementBannerClick}
              onIncrementAnalytics={handleIncrementAnalytics}
              onIncrementBlogViews={handleIncrementBlogViews}
            />
          )}

          {viewMode === 'ADMIN_PANEL' && (
            isLoggedIn ? (
              <AdminPanel
                buses={buses}
                blogs={blogs}
                banners={banners}
                stats={stats}
                messages={messages}
                photos={photos}
                heroBackgrounds={heroBackgrounds}
                isLoadingAdminData={adminLoading}
                onRefreshData={handleRefreshData}
                onUpdateBuses={handleUpdateBuses}
                onUpdateBlogs={handleUpdateBlogs}
                onUpdateBanners={handleUpdateBanners}
                onUpdateMessages={handleUpdateMessages}
                onAddPhoto={handleAddPhoto}
                onDeletePhoto={handleDeletePhoto}
                onAddBackground={handleAddBackground}
                onToggleBackgroundActive={handleToggleBackgroundActive}
                onDeleteBackground={handleDeleteBackground}
                onLogout={handleLogout}
              />
            ) : (
              <AdminLogin onLoginSuccess={handleLoginSuccess} />
            )
          )}
        </React.Suspense>
      </div>
    </div>
  );
}
