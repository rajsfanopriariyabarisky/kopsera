'use strict';

window.Kopsera = (function () {
  const STATUS_DICTIONARY = {
    // Status Alokasi & Pengiriman
    LOCKED_BY_PRIMER: { label: 'Menunggu Persetujuan Sekunder', tone: 'badge-warning' },
    STANDBY_QUEUE: { label: 'Antrean Cadangan', tone: 'badge-neutral' },
    APPROVED_BY_SEKUNDER: { label: 'Disetujui — Siap H-2', tone: 'badge-info' },
    DISPATCHED: { label: 'Dalam Pengiriman', tone: 'badge-info' },
    DELIVERED: { label: 'Sudah Diterima & BAST', tone: 'badge-success' },
    VETOED: { label: 'Dibatalkan Sekunder', tone: 'badge-danger' },
    REASSIGNED: { label: 'Dialihkan ke Primer Lain', tone: 'badge-warning' },
    DEFAULTED: { label: 'Gagal Konfirmasi H-2', tone: 'badge-danger' },

    // Status Tiket Permintaan
    OPEN: { label: 'Terbuka (Butuh Suplai)', tone: 'badge-success' },
    PARTIALLY_ALLOCATED: { label: 'Terpenuhi Sebagian', tone: 'badge-warning' },
    FULLY_ALLOCATED: { label: 'Kuota Penuh', tone: 'badge-info' },
    IN_DELIVERY: { label: 'Sedang Dikirim', tone: 'badge-info' },
    QC_COMPLETED: { label: 'Lolos QC & BAST', tone: 'badge-success' },
    SETTLED: { label: 'Transaksi Tuntas', tone: 'badge-success' },
    CANCELLED: { label: 'Dibatalkan', tone: 'badge-danger' },

    // Status Kontrak & Pembayaran
    SUBMITTED: { label: 'Menunggu Review', tone: 'badge-warning' },
    PRICE_LOCKED: { label: 'Harga Terkunci', tone: 'badge-info' },
    WAITING_DP: { label: 'Menunggu DP Buyer', tone: 'badge-warning' },
    ACTIVE: { label: 'Kontrak Aktif', tone: 'badge-success' },
    COMPLETED: { label: 'Kontrak Selesai', tone: 'badge-success' },
    UNPAID: { label: 'Belum Dibayar', tone: 'badge-warning' },
    PAYMENT_SUBMITTED: { label: 'Bukti Bayar Diunggah', tone: 'badge-info' },
    PAID_VERIFIED: { label: 'Lunas Terverifikasi', tone: 'badge-success' },
    PENDING_TRANSFER: { label: 'Siap Ditransfer', tone: 'badge-info' },
    PENDING_BANK_DATA: { label: 'Rekening Belum Diisi', tone: 'badge-danger' },
    TRANSFERRED: { label: 'Dana Sudah Cair', tone: 'badge-success' },

    // Jalur Logistik & Kategori
    SEKUNDER_WAREHOUSE: { label: 'Via Gudang Hub Sekunder', tone: 'badge-neutral' },
    DIRECT_DROP_WHITELABEL: { label: 'Kirim Langsung (White-Label)', tone: 'badge-warning' },
    RAW_COMMODITY: { label: 'Bahan Mentah Segar', tone: 'badge-neutral' },
    PROCESSED_GOODS: { label: 'Produk Olahan', tone: 'badge-info' },
    VERIFIED_OPEN: { label: 'Terverifikasi — Aktif', tone: 'badge-success' },
    PARTIALLY_ASSIGNED: { label: 'Dialokasikan Sebagian', tone: 'badge-info' },
    FULLY_ASSIGNED: { label: 'Habis Dialokasikan', tone: 'badge-success' },
    AVAILABLE: { label: 'Stok Tersedia', tone: 'badge-success' },
    DEPLETED: { label: 'Stok Habis', tone: 'badge-neutral' },
    EXPIRED: { label: 'Kedaluwarsa', tone: 'badge-danger' },
    VERIFIED: { label: 'Terverifikasi', tone: 'badge-success' },
    PENDING_VERIFICATION: { label: 'Menunggu Verifikasi', tone: 'badge-warning' },
  };

  function humanizeBadges() {
    document.querySelectorAll('.badge').forEach(function (el) {
      const raw = el.textContent.trim();
      const entry = STATUS_DICTIONARY[raw];
      if (entry) {
        el.setAttribute('title', 'Kode sistem: ' + raw);
        el.textContent = entry.label;
        el.classList.remove('badge-success', 'badge-warning', 'badge-danger', 'badge-info', 'badge-neutral');
        el.classList.add(entry.tone);
      }
    });
  }

  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function formatRupiah(value) {
    const num = Number(value) || 0;
    return 'Rp ' + Math.round(num).toLocaleString('id-ID');
  }

  function formatNumber(value, decimals = 2) {
    const num = Number(value) || 0;
    return num.toLocaleString('id-ID', {
      minimumFractionDigits: 0,
      maximumFractionDigits: decimals,
    });
  }

  function toast(message, type = 'info', duration = 4200) {
    let container = document.getElementById('toastContainer');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toastContainer';
      container.className = 'toast-container';
      document.body.appendChild(container);
    }

    const item = document.createElement('div');
    item.className = 'toast-item ' + type;
    item.textContent = message;
    container.appendChild(item);

    setTimeout(() => {
      item.style.opacity = '0';
      item.style.transition = 'opacity 0.2s ease';
      setTimeout(() => item.remove(), 220);
    }, duration);
  }

  async function request(url, options = {}) {
    const headers = new Headers(options.headers || {});
    headers.set('X-Requested-With', 'XMLHttpRequest');
    headers.set('Accept', 'application/json');

    const token = getCsrfToken();
    if (token) {
      headers.set('X-CSRF-TOKEN', token);
    }

    let body = options.body || null;
    if (body && !(body instanceof FormData) && typeof body === 'object') {
      headers.set('Content-Type', 'application/json; charset=utf-8');
      body = JSON.stringify(body);
    }

    const response = await fetch(url, {
      method: options.method || 'POST',
      headers,
      body,
      credentials: 'same-origin',
    });

    let payload = null;
    try {
      payload = await response.json();
    } catch (err) {
      throw new Error('Respons server tidak valid (HTTP ' + response.status + ').');
    }

    if (response.status === 401 && payload?.data?.redirect) {
      window.location.href = payload.data.redirect;
      return payload;
    }

    if (!response.ok || !payload.success) {
      throw new Error(payload?.message || 'Permintaan gagal diproses.');
    }

    return payload;
  }

  function openModal(modalId) {
    const el = document.getElementById(modalId);
    if (el) el.classList.add('open');
  }

  function closeModal(modalId) {
    const el = document.getElementById(modalId);
    if (el) el.classList.remove('open');
  }

  document.addEventListener('DOMContentLoaded', function () {
    humanizeBadges();

    const menuBtn = document.getElementById('mobileMenuBtn');
    const sidebar = document.getElementById('appSidebar');
    const overlay = document.getElementById('sidebarOverlay');

    if (menuBtn && sidebar && overlay) {
      menuBtn.addEventListener('click', function () {
        sidebar.classList.toggle('open');
        overlay.classList.toggle('open');
      });

      overlay.addEventListener('click', function () {
        sidebar.classList.remove('open');
        overlay.classList.remove('open');
      });
    }

    document.addEventListener('click', function (e) {
      const closeTrigger = e.target.closest('[data-close-modal]');
      if (closeTrigger) {
        closeModal(closeTrigger.getAttribute('data-close-modal'));
      }
      if (e.target.classList.contains('modal-backdrop')) {
        e.target.classList.remove('open');
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        document.querySelectorAll('.modal-backdrop.open').forEach(function (m) {
          m.classList.remove('open');
        });
      }
    });

    // Cegah double-submit saat tombol form ditekan
    document.querySelectorAll('form').forEach(function (form) {
      form.addEventListener('submit', function () {
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn && !submitBtn.disabled) {
          submitBtn.dataset.origText = submitBtn.textContent;
          submitBtn.textContent = 'Memproses...';
          submitBtn.disabled = true;
        }
      });
    });
  });

  return {
    getCsrfToken,
    formatRupiah,
    formatNumber,
    toast,
    request,
    openModal,
    closeModal,
    humanizeBadges,
  };
})();