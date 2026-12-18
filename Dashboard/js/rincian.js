(() => {
const $ = id => document.getElementById(id);
const alertListView = $('alert-list-view') || (() => {
  const view = document.createElement('div');
  view.id = 'alert-list-view';
  view.className = 'view';
  view.hidden = true;
  const anchor = $('view-one') || $('view-all');
  if (anchor) anchor.insertAdjacentElement('afterend', view);
  return view;
})();
const endpointRincian = new URL('../api/rincian_data.php', document.baseURI);
const endpointExportData = new URL('../api/export_data.php', document.baseURI);
const parameterURL = new URLSearchParams(location.search);
const kunciFilterRincian = 'filter_rincian';
const kunciZoomRincian = 'zoom_rincian';
const kunciRentangDipilihRincian = 'rentang_rincian_dipilih';
const rentangTersedia = ['1jam', '24jam', '7hari', '30hari', 'custom'];
const timeoutPermintaanRincianJamPendekMs = 15000;
const timeoutPermintaanRincianPanjangMs = 60000;

function tanggalISOValid(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const [year, month, day] = value.split('-').map(Number);
  const date = new Date(Date.UTC(year, month - 1, day));
  return date.getUTCFullYear() === year
    && date.getUTCMonth() === month - 1
    && date.getUTCDate() === day;
}

function bacaFilterRincian() {
  try {
    const stored = sessionStorage.getItem(kunciFilterRincian);
    if (stored) {
      const parsed = JSON.parse(stored);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
        const urlHasMachineFilter = parameterURL.has('gedung') || parameterURL.has('mesin');
        const urlRange = parameterURL.get('rentang')
          || (parameterURL.has('tanggal_mulai') ? 'custom' : null);
        let range = rentangTersedia.includes(urlRange)
          ? urlRange
          : sessionStorage.getItem(kunciRentangDipilihRincian) === '1'
            && rentangTersedia.includes(parsed.rentang)
            ? parsed.rentang
            : '1jam';
        let start = parameterURL.has('tanggal_mulai')
          ? parameterURL.get('tanggal_mulai') || ''
          : typeof parsed.tanggal_mulai === 'string' ? parsed.tanggal_mulai : '';
        let end = parameterURL.has('tanggal_akhir')
          ? parameterURL.get('tanggal_akhir') || ''
          : typeof parsed.tanggal_akhir === 'string' ? parsed.tanggal_akhir : '';
        if (range === 'custom' && (!tanggalISOValid(start) || !tanggalISOValid(end) || start > end)) {
          range = '1jam';
          start = '';
          end = '';
        }
        return {
          gedung: urlHasMachineFilter
            ? (parameterURL.get('gedung') || '').slice(0, 120)
            : typeof parsed.gedung === 'string' && parsed.gedung.length <= 120 ? parsed.gedung : '',
          mesin: urlHasMachineFilter
            ? (parameterURL.get('mesin') || '').slice(0, 160)
            : typeof parsed.mesin === 'string' && parsed.mesin.length <= 160 ? parsed.mesin : '',
          id_komponen: parameterURL.has('id_komponen')
            ? (/^[1-9]\d*$/.test(parameterURL.get('id_komponen') || '')
              ? parameterURL.get('id_komponen') : '')
            : urlHasMachineFilter ? ''
              : typeof parsed.id_komponen === 'string'
              && /^[1-9]\d*$/.test(parsed.id_komponen) ? parsed.id_komponen : '',
          nama_komponen: parameterURL.has('komponen')
            ? (parameterURL.get('komponen') || '')
            : urlHasMachineFilter ? '' : '',
          rentang: range,
          tanggal_mulai: start,
          tanggal_akhir: end
        };
      }
    }
  } catch (error) {
    console.error('Gagal membaca filter rincian dari sessionStorage:', error);
  }

  const legacyKeys = ['gedung', 'mesin', 'id_komponen', 'komponen', 'rentang', 'tanggal_mulai', 'tanggal_akhir'];
  if (!legacyKeys.some(key => parameterURL.has(key))) return null;
  let range = parameterURL.get('rentang') || (parameterURL.has('tanggal_mulai') ? 'custom' : '1jam');
  let start = parameterURL.get('tanggal_mulai') || '';
  let end = parameterURL.get('tanggal_akhir') || '';
  if (range === 'custom' && (!tanggalISOValid(start) || !tanggalISOValid(end) || start > end)) {
    range = '1jam';
    start = '';
    end = '';
  }
  return {
    gedung: (parameterURL.get('gedung') || '').slice(0, 120),
    mesin: (parameterURL.get('mesin') || '').slice(0, 160),
    id_komponen: /^[1-9]\d*$/.test(parameterURL.get('id_komponen') || '')
      ? parameterURL.get('id_komponen')
      : '',
    nama_komponen: parameterURL.get('komponen') || '',
    rentang: rentangTersedia.includes(range) ? range : '1jam',
    tanggal_mulai: start,
    tanggal_akhir: end
  };
}

let filterTersimpan = bacaFilterRincian();
const metrik = {
  suhu: { nama: 'Suhu', satuan: '°C', desimal: 1, minimum: 0 },
  suhu_panel: { nama: 'Suhu Panel', satuan: '°C', desimal: 1, minimum: 0 },
  suhu_motor: { nama: 'Suhu Motor', satuan: '°C', desimal: 1, minimum: 0 },
  getaran: { nama: 'Getaran Resultan', satuan: 'mm/s', desimal: 2, minimum: 0 },
  getaran_x: { nama: 'Getaran Sumbu X', satuan: 'mm/s', desimal: 2, minimum: 0 },
  getaran_y: { nama: 'Getaran Sumbu Y', satuan: 'mm/s', desimal: 2, minimum: 0 },
  getaran_z: { nama: 'Getaran Sumbu Z', satuan: 'mm/s', desimal: 2, minimum: 0 },
  perpindahan: { nama: 'Perpindahan Resultan', satuan: 'µm', desimal: 3, minimum: 0 },
  perpindahan_x: { nama: 'Perpindahan Sumbu X', satuan: 'µm', desimal: 3, minimum: 0 },
  perpindahan_y: { nama: 'Perpindahan Sumbu Y', satuan: 'µm', desimal: 3, minimum: 0 },
  perpindahan_z: { nama: 'Perpindahan Sumbu Z', satuan: 'µm', desimal: 3, minimum: 0 },
  kelembapan: { nama: 'Kelembapan', satuan: '% RH', desimal: 1, minimum: 0 }
};
const indikatorSemuaMesin = [
  {
    key: 'suhu_panel',
    label: 'Suhu Panel',
    title: 'Tren Suhu Panel per Komponen',
    unit: '°C',
    description: 'Nilai maksimum pada setiap interval ditampilkan sebagai garis terpisah per komponen.'
  },
  {
    key: 'suhu_motor',
    label: 'Suhu Motor',
    title: 'Tren Suhu Motor per Komponen',
    unit: '°C',
    description: 'Nilai maksimum pada setiap interval ditampilkan sebagai garis terpisah per komponen.'
  },
  {
    key: 'kelembapan',
    label: 'Kelembapan',
    title: 'Tren Kelembapan per Komponen',
    unit: '%',
    description: 'Nilai maksimum pada setiap interval ditampilkan sebagai garis terpisah per komponen.'
  },
  {
    key: 'getaran',
    label: 'Getaran',
    title: 'Tren Getaran per Komponen',
    unit: 'mm/s',
    description: 'Pilih sumbu untuk menampilkan nilai getaran per komponen tanpa mencampur sumber sensor.'
  },
  {
    key: 'perpindahan',
    label: 'Perpindahan',
    title: 'Tren Perpindahan per Komponen',
    unit: 'µm',
    description: 'Pilih sumbu untuk menampilkan nilai perpindahan per komponen tanpa mencampur sumber sensor.'
  }
];
const kunciIndikatorSemuaMesin = 'indikator_rincian_semua_v1';
const kunciSumbuSemuaMesin = 'sumbu_rincian_semua_v1';
const sumbuTersedia = ['x', 'y', 'z'];

function muatSumbuSemuaMesin() {
  const defaults = { getaran: [...sumbuTersedia], perpindahan: [...sumbuTersedia] };
  try {
    const stored = localStorage.getItem(kunciSumbuSemuaMesin);
    if (stored === null) return defaults;
    const parsed = JSON.parse(stored);
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      throw new TypeError('Format pilihan sumbu rincian tidak valid');
    }
    return Object.fromEntries(Object.keys(defaults).map(category => [
      category,
      Array.isArray(parsed[category])
        ? sumbuTersedia.filter(axis => parsed[category].includes(axis))
        : defaults[category]
    ]));
  } catch (error) {
    console.error('Gagal membaca pilihan sumbu rincian dari localStorage:', error);
    return defaults;
  }
}

function muatIndikatorSemuaMesin() {
  const defaults = indikatorSemuaMesin.map(indicator => indicator.key);
  try {
    const stored = localStorage.getItem(kunciIndikatorSemuaMesin);
    if (stored === null) return defaults;
    const parsed = JSON.parse(stored);
    if (!Array.isArray(parsed)) {
      throw new TypeError('Format pilihan indikator rincian tidak valid');
    }
    const migrated = parsed.flatMap(key => key === 'suhu'
      ? ['suhu_panel', 'suhu_motor']
      : [key]);
    return [...new Set(migrated.filter(key =>
      indikatorSemuaMesin.some(indicator => indicator.key === key)))];
  } catch (error) {
    console.error('Gagal membaca pilihan indikator rincian dari localStorage:', error);
    return defaults;
  }
}

let indikatorTerpilih = muatIndikatorSemuaMesin();
let sumbuTerpilih = muatSumbuSemuaMesin();

function simpanIndikatorSemuaMesin() {
  try {
    localStorage.setItem(kunciIndikatorSemuaMesin, JSON.stringify(indikatorTerpilih));
  } catch (error) {
    console.error('Gagal menyimpan pilihan indikator rincian ke localStorage:', error);
  }
}

function simpanSumbuSemuaMesin() {
  try {
    localStorage.setItem(kunciSumbuSemuaMesin, JSON.stringify(sumbuTerpilih));
  } catch (error) {
    console.error('Gagal menyimpan pilihan sumbu rincian ke localStorage:', error);
  }
}

function toggleIndikatorSemuaMesin(key) {
  const selected = new Set(indikatorTerpilih);
  if (selected.has(key)) selected.delete(key);
  else selected.add(key);
  indikatorTerpilih = indikatorSemuaMesin
    .filter(indicator => selected.has(indicator.key))
    .map(indicator => indicator.key);
  simpanIndikatorSemuaMesin();
  renderSemua();
}

function toggleSumbuSemuaMesin(category, axis) {
  const selected = new Set(sumbuTerpilih[category]);
  if (selected.has(axis)) selected.delete(axis);
  else selected.add(axis);
  sumbuTerpilih = {
    ...sumbuTerpilih,
    [category]: sumbuTersedia.filter(value => selected.has(value))
  };
  simpanSumbuSemuaMesin();
  renderSemua();
}

let dataRincian = null;
let permintaanAktif = 0;
let permintaanRincianBerjalan = false;
let permintaanRincianSilent = false;
let abortControllerRincian = null;
let filterOptionsReady = false;
let rentangAktif = '1jam';
let halamanAlert = 1;
let chartClipCounter = 0;
let chartMarkupVersion = 0;
const chartMarkupCache = new Map();
const trendZoomState = bacaZoomTren();
const alertPageSize = 10;
const intervalPembaruanRincian = 15000;
let formatExportTerpilih = '';
let rentangExportTerpilih = '7hari';
let metadataExport = null;
let metadataExportFilterKey = '';
let metadataExportController = null;
let permintaanMetadataExport = 0;

const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, karakter => ({
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;'
})[karakter]);

function bacaZoomTren() {
  const state = new Map();
  try {
    const stored = sessionStorage.getItem(kunciZoomRincian);
    if (!stored) return state;
    const parsed = JSON.parse(stored);
    if (!Array.isArray(parsed)) {
      throw new TypeError('Format state zoom rincian tidak valid');
    }

    parsed.forEach(entry => {
      if (!Array.isArray(entry) || entry.length !== 2 || typeof entry[0] !== 'string') return;
      const [chartId, saved] = entry;
      if (!/^(?:overview|detail)-[a-z0-9_-]+$/i.test(chartId)
        || !saved || typeof saved !== 'object') return;

      const zoom = {
        isZoomed: saved.isZoomed === true,
        xMin: Number(saved.xMin),
        xMax: Number(saved.xMax),
        yMin: Number(saved.yMin),
        yMax: Number(saved.yMax),
        domainStart: Number(saved.domainStart),
        domainEnd: Number(saved.domainEnd)
      };
      if (      Object.values(zoom).some(value => typeof value === 'number' && !Number.isFinite(value))
        || zoom.xMin >= zoom.xMax || zoom.yMin >= zoom.yMax
        || zoom.domainStart >= zoom.domainEnd) return;
      state.set(chartId, zoom);
    });
  } catch (error) {
    console.error('Gagal membaca state zoom rincian dari sessionStorage:', error);
  }
  return state;
}

function simpanZoomTren() {
  try {
    if (trendZoomState.size) {
      sessionStorage.setItem(kunciZoomRincian, JSON.stringify([...trendZoomState.entries()]));
    } else {
      sessionStorage.removeItem(kunciZoomRincian);
    }
  } catch (error) {
    console.error('Gagal menyimpan state zoom rincian ke sessionStorage:', error);
  }
}

function angka(value, digits = 1) {
  if (value === null || value === undefined || !Number.isFinite(Number(value))) return '-';
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: digits }).format(Number(value));
}

function judulKomponen(value) {
  return String(value || '').replace(/_/g, ' ').toLocaleLowerCase('id-ID')
    .replace(/(^|[\s-])([a-z])/g, (match, prefix, letter) =>
      prefix + letter.toLocaleUpperCase('id-ID'));
}

function formatJamMenitDetik(date) {
  const pad = value => String(value).padStart(2, '0');
  return `${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

function formatTanggalSingkat(date) {
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  }).format(date);
}

function waktu(value) {
  if (!value) return '-';
  const parsed = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(parsed.getTime())
    ? String(value)
    : `${formatTanggalSingkat(parsed)}, ${formatJamMenitDetik(parsed)}`;
}

function waktuTooltip(value) {
  const parsed = new Date(String(value || '').replace(' ', 'T'));
  if (Number.isNaN(parsed.getTime())) return String(value || '-');
  const periodStart = timestamp(dataRincian?.period?.from);
  const periodEnd = timestamp(dataRincian?.period?.to);
  const showDate = periodStart !== null && periodEnd !== null
    && Math.abs(periodEnd - periodStart) > 24 * 60 * 60 * 1000;
  const time = formatJamMenitDetik(parsed);
  return showDate ? `${formatTanggalSingkat(parsed)}, ${time}` : time;
}

function formatTickRincian(value, duration, isZoomed = false) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const periodStart = timestamp(dataRincian?.period?.from);
  const periodEnd = timestamp(dataRincian?.period?.to);
  const includeDate = duration >= 24 * 60 * 60 * 1000
    || (periodStart !== null && periodEnd !== null
      && Math.abs(periodEnd - periodStart) >= 24 * 60 * 60 * 1000);
  const includeSeconds = isZoomed || duration <= 5 * 60 * 1000;
  const time = includeSeconds
    ? formatJamMenitDetik(date)
    : `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
  const fullDate = `${String(date.getDate()).padStart(2, '0')}/${String(date.getMonth() + 1).padStart(2, '0')}`;
  return includeDate ? `${fullDate} ${time}` : time;
}

function durasiElapsed(seconds) {
  if (!Number.isFinite(Number(seconds))) return 'durasi tidak diketahui';
  const total = Math.max(0, Math.floor(Number(seconds)));
  if (total < 60) return `${total} dtk`;
  if (total < 3600) return `${Math.floor(total / 60)} mnt`;
  if (total < 86400) return `${Math.floor(total / 3600)} jam`;
  return `${Math.floor(total / 86400)} hari`;
}

function badgeKoneksi(component) {
  if (component.offline) {
    return `<span class="power is-off"><i></i>Mati ${escapeHtml(durasiElapsed(component.offline_seconds))} lalu</span>`;
  }
  return '<span class="power is-on"><i></i>Menyala</span>';
}

function infoWaktuKomponen(component) {
  if (!component.waktu_terbaru) return '';
  const label = component.offline ? 'Terakhir aktif' : 'Data terakhir';
  return `<small class="component-last-reading">${label}: ${escapeHtml(waktu(component.waktu_terbaru))}</small>`;
}

function kelasStatus(status) {
  if (status === 'critical') return 'critical';
  if (status === 'warning' || status === 'alert') return 'warning';
  if (status === 'mati') return 'info';
  return 'normal';
}

function labelStatus(component) {
  if (component.alert_active) {
    const handling = statusTiket(component.status_penanganan);
    return `Alert · ${handling}${component.offline ? ' · Sensor Mati' : ''}`;
  }
  if (component.status_kondisi === 'warning' || component.status_kondisi === 'critical'
    || component.status_kondisi === 'alert') {
    return `Alert ${String(component.level || component.status_kondisi).toLocaleUpperCase('id-ID')}`;
  }
  return component.status_kondisi === 'mati' ? 'Mati' : 'Normal';
}

function statusTiket(status) {
  const normalized = String(status || '').toLocaleLowerCase('id-ID').replace(/[\s_-]/g, '');
  if (normalized === 'sedangditangani') return 'Sedang Ditangani';
  if (normalized === 'telahditangani') return 'Telah Ditangani';
  if (normalized === 'belumditangani') return 'Belum Ditangani';
  return 'Tidak Ada Alert';
}

function renderHaiwellAccess(ipAddress) {
  const element = $('haiwell-access');
  if (!element) return;

  const ip = String(ipAddress || '').trim();
  if (!$('filter-mesin').value || !/^[\da-f:.]+$/i.test(ip)) {
    element.hidden = true;
    element.replaceChildren();
    return;
  }

  const host = ip.includes(':') ? `[${ip}]` : ip;
  const markup = `IP Haiwell:
    <a href="http://${escapeHtml(host)}" target="_blank" rel="noopener noreferrer">
      ${escapeHtml(ip)} <span aria-hidden="true">↗</span>
    </a>`;
  if (element.innerHTML !== markup) element.innerHTML = markup;
  element.hidden = false;
}

function alertSeverity(level) {
  const normalized = String(level || '').toLocaleLowerCase('id-ID');
  if (normalized === 'critical') return 2;
  if (normalized === 'warning' || normalized === 'alert') return 1;
  return 0;
}

function kelasPenanganan(status) {
  const normalized = String(status || '').toLocaleLowerCase('id-ID').replace(/[\s_-]/g, '');
  if (normalized === 'telahditangani') return 'is-completed';
  if (normalized === 'sedangditangani') return 'is-progress';
  return 'is-pending';
}

function renderAlertSection() {
  const alerts = Array.isArray(dataRincian.alerts) ? dataRincian.alerts : [];
  const alertSummary = dataRincian.alert_summary || {
    total: alerts.length,
    critical: alerts.filter(alert => alertSeverity(alert.status_terakhir) === 2).length,
    warning: alerts.filter(alert => alertSeverity(alert.status_terakhir) !== 2).length
  };
  const total = Number(alertSummary.total) || 0;
  const critical = Number(alertSummary.critical) || 0;
  const warning = Number(alertSummary.warning) || 0;
  return `<section class="card alert-list-section">
    <div class="section-heading">
      <div><p class="section-eyebrow">RINGKASAN KEJADIAN</p><h2>Alert dalam periode</h2></div>
      <span class="alert-count">${total} alert</span>
    </div>
    ${total ? `<article class="alert-period-summary">
      <div class="alert-period-summary-copy">
        <span class="alert-period-icon" aria-hidden="true">!</span>
        <div><strong>${total} alert tercatat</strong>
          <span>${critical} Critical · ${warning} Warning pada ${escapeHtml(dataRincian.period.label)}</span></div>
      </div>
      <a class="alert-period-open" href="${escapeHtml(urlDaftarAlert())}">Lihat daftar alert <span aria-hidden="true">→</span></a>
    </article>` :
      '<div class="alert-list-empty"><strong>Tidak ada alert pada periode ini</strong><span>Ubah rentang waktu atau pilih gedung lain untuk melihat kejadian.</span></div>'}
  </section>`;
}

function renderAlertListPage() {
  const alerts = (Array.isArray(dataRincian.alerts) ? dataRincian.alerts : [])
    .slice()
    .sort((left, right) => {
      const leftActive = alertHandling(left.status_penanganan) !== 'Telah Ditangani';
      const rightActive = alertHandling(right.status_penanganan) !== 'Telah Ditangani';
      if (leftActive !== rightActive) return leftActive ? -1 : 1;
      return (timestamp(right.waktu_mulai) || 0) - (timestamp(left.waktu_mulai) || 0);
    });
  const pageCount = Math.max(1, Math.ceil(alerts.length / alertPageSize));
  halamanAlert = Math.min(Math.max(1, halamanAlert), pageCount);
  const start = (halamanAlert - 1) * alertPageSize;
  const visibleAlerts = alerts.slice(start, start + alertPageSize);
  const cards = visibleAlerts.map(alert => {
    const severity = alertSeverity(alert.status_terakhir) === 2 ? 'critical' : 'warning';
    const active = alertHandling(alert.status_penanganan) !== 'Telah Ditangani';
    const startedAt = timestamp(alert.waktu_mulai);
    const elapsed = startedAt === null ? null : Math.max(0, Date.now() - startedAt);
    const relativeStart = active && elapsed !== null
      ? (() => {
        const unit = elapsed < 60000 ? 'second'
          : elapsed < 3600000 ? 'minute'
            : elapsed < 86400000 ? 'hour' : 'day';
        const divisor = unit === 'second' ? 1000
          : unit === 'minute' ? 60000
            : unit === 'hour' ? 3600000 : 86400000;
        const amount = Math.max(1, Math.floor(elapsed / divisor));
        return new Intl.RelativeTimeFormat('id-ID', { numeric: 'auto' }).format(-amount, unit);
      })()
      : null;
    return `<article class="alert-summary-card is-${severity}">
      <div class="alert-severity-marker" aria-hidden="true"></div>
      <div class="alert-summary-main">
        <div class="alert-summary-topline">
          <span class="alert-level-badge is-${severity}">${severity === 'critical' ? 'CRITICAL' : 'WARNING'}</span>
          <time>${active ? `Aktif sejak ${escapeHtml(waktu(alert.waktu_mulai))}${relativeStart ? ` · ${escapeHtml(relativeStart)}` : ''}` : escapeHtml(waktu(alert.waktu_mulai))}</time>
        </div>
        <h3>${escapeHtml(String(alert.nama_mesin || '').toLocaleUpperCase('id-ID'))}
          <span>· ${escapeHtml(alert.gedung || '')}</span></h3>
        <p class="alert-component-name">${escapeHtml(judulKomponen(alert.nama_komponen))} · ID ${escapeHtml(alert.id_komponen)}</p>
        <div class="alert-event-heading">
          <div><strong>Alert #${escapeHtml(alert.id_alert)} · ${escapeHtml(sensorLabel(alert.indikator))}</strong></div>
          <span class="handling-badge ${kelasPenanganan(alert.status_penanganan)}">${escapeHtml(alertHandling(alert.status_penanganan))}</span>
          <a class="alert-detail-link" href="${escapeHtml(urlDetailAlert(alert.id_alert))}"
            aria-label="Lihat detail alert #${escapeHtml(alert.id_alert)}">Lihat detail</a>
        </div>
      </div>
    </article>`;
  }).join('');
  const pagination = alerts.length > alertPageSize ? `<nav class="alert-pagination" aria-label="Halaman daftar alert">
    <span>Menampilkan ${start + 1}–${Math.min(start + alertPageSize, alerts.length)} dari ${alerts.length} alert</span>
    <div>
      <button type="button" data-alert-page="${halamanAlert - 1}" ${halamanAlert === 1 ? 'disabled' : ''}>Sebelumnya</button>
      <strong>Halaman ${halamanAlert} / ${pageCount}</strong>
      <button type="button" data-alert-page="${halamanAlert + 1}" ${halamanAlert === pageCount ? 'disabled' : ''}>Berikutnya</button>
    </div>
  </nav>` : '';
  return `<section class="card alert-list-section">
    <div class="section-heading">
      <div><p class="section-eyebrow">RIWAYAT KEJADIAN</p><h2>Daftar Alert Periode</h2></div>
      <a class="alert-period-back" href="${escapeHtml(urlKembaliAnalisis())}">Kembali ke analisis</a>
    </div>
    <p class="alert-list-description">${alerts.length} alert representatif · satu baris per komponen per jam, diprioritaskan Critical. Periode: ${escapeHtml(dataRincian.period.label)}.</p>
    ${alerts.length ? `<div class="alert-summary-list">${cards}</div>${pagination}` :
      '<div class="alert-list-empty"><strong>Tidak ada alert pada filter ini</strong><span>Ubah filter atau periode untuk mencari kejadian.</span></div>'}
  </section>`;
}

function bindAlertInteractions(root) {
  root.addEventListener('click', event => {
    const pageButton = event.target.closest('[data-alert-page]');
    if (pageButton && !pageButton.disabled) {
      halamanAlert = Number(pageButton.dataset.alertPage) || 1;
      if (root === alertListView) {
        root.innerHTML = renderAlertListPage();
      } else {
        root === $('view-one') ? renderMesin() : renderSemua();
      }
    }
  });
}

function parameterNavigasiRincian() {
  const query = new URLSearchParams();
  if (parameterURL.get('alert') === '1') query.set('alert', '1');
  return query;
}

function urlDaftarAlert() {
  const query = parameterNavigasiRincian();
  query.set('daftar_alert', '1');
  const suffix = query.toString();
  return `rincian.html${suffix ? `?${suffix}` : ''}`;
}

function urlKembaliAnalisis() {
  const suffix = parameterNavigasiRincian().toString();
  return `rincian.html${suffix ? `?${suffix}` : ''}`;
}

function urlDetailAlert(idAlert) {
  const query = parameterNavigasiRincian();
  query.set('id', String(idAlert));
  query.set('kembali', 'rincian');
  if (parameterURL.get('daftar_alert') === '1') query.set('daftar_alert', '1');
  query.set('v', '20261208-1');
  return `alert.html?${query.toString()}`;
}

function machineColor(index) {
  return `hsl(${(index * 137.508 + 222).toFixed(2)} 62% 42%)`;
}

function timestamp(value) {
  const parsed = new Date(String(value || '').replace(' ', 'T')).getTime();
  return Number.isFinite(parsed) ? parsed : null;
}

function sidikTren(value) {
  const serialized = JSON.stringify(value);
  let hash = 2166136261;
  for (let index = 0; index < serialized.length; index += 1) {
    hash = Math.imul(hash ^ serialized.charCodeAt(index), 16777619);
  }
  return `${hash >>> 0}:${serialized.length}`;
}

function sinkronkanViewportZoom(chartId, domain) {
  const saved = trendZoomState.get(chartId);
  if (!saved) return null;

  if (saved.isZoomed) {
    const fullDuration = Math.max(1, domain.end - domain.start);
    const duration = Math.min(fullDuration, Math.max(1, saved.xMax - saved.xMin));
    const previousDomainEnd = Number.isFinite(saved.domainEnd) ? saved.domainEnd : domain.end;
    const followThreshold = Math.max(duration * 0.1, 2000);
    let start = saved.xMin;
    if (previousDomainEnd - saved.xMax <= followThreshold) {
      start += domain.end - previousDomainEnd;
    }
    start = Math.max(domain.start, Math.min(start, domain.end - duration));
    saved.xMin = start;
    saved.xMax = start + duration;
  } else {
    saved.xMin = domain.start;
    saved.xMax = domain.end;
  }

  saved.domainStart = domain.start;
  saved.domainEnd = domain.end;
  trendZoomState.set(chartId, saved);
  return saved;
}

function grafikSemua(seriesList, key, seriesType = 'mesin', chartId = `${seriesType}-${key}`) {
  const info = metrik[key];
  const unit = seriesType === 'mesin' && key === 'kelembapan' ? '%' : info.satuan;
  const lists = seriesList.map(item => ({
    ...item,
    points: (Array.isArray(item.points) ? item.points : []).map(point => ({
      ...point,
      time: timestamp(point.waktu || point.waktu_bucket),
      value: point.avg === null || point.avg === undefined
        ? point.nilai === null || point.nilai === undefined ? NaN : Number(point.nilai)
        : Number(point.avg),
      minimum: point.min === null || point.min === undefined ? null : Number(point.min),
      maximum: point.max === null || point.max === undefined ? null : Number(point.max),
      warning: point.warning === null || point.warning === undefined ? null : Number(point.warning),
      critical: point.critical === null || point.critical === undefined ? null : Number(point.critical)
    })).filter(point => point.time !== null && (point.gap || Number.isFinite(point.value)))
  })).filter(item => item.points.some(point => Number.isFinite(point.value)));
  if (!lists.length) return '<div class="no-sensor">Tidak ada log pada periode ini</div>';

  const chartSignature = sidikTren(lists.map(item => [
    dataRincian.period.rentang,
    dataRincian.period.from,
    dataRincian.period.to,
    dataRincian.period.bucket_seconds,
    item.id,
    item.name,
    item.building,
    item.color,
    item.points.map(point => [
      point.time,
      point.value,
      point.minimum,
      point.maximum,
      point.count,
      point.gap,
      point.warning,
      point.critical,
      point.status,
      point.peak_component,
      point.waktu
    ])
  ]));
  const cachedChart = chartMarkupCache.get(chartId);
  if (cachedChart?.signature === chartSignature
    && document.querySelector(`.chart[data-chart-id="${chartId}"]`)) {
    return cachedChart.markup;
  }
  const markupVersion = String(++chartMarkupVersion);

  let dataMin = Infinity;
  let maxData = -Infinity;
  let firstTime = Infinity;
  let lastTime = -Infinity;
  lists.forEach(item => item.points.forEach(point => {
    if (Number.isFinite(point.value)) {
      dataMin = Math.min(dataMin, point.value);
      maxData = Math.max(maxData, point.value);
    }
    if (Number.isFinite(point.minimum)) dataMin = Math.min(dataMin, point.minimum);
    if (Number.isFinite(point.maximum)) maxData = Math.max(maxData, point.maximum);
    if (Number.isFinite(point.value)) {
      firstTime = Math.min(firstTime, point.time);
      lastTime = Math.max(lastTime, point.time);
    }
  }));
  const periodStart = timestamp(dataRincian.period.from);
  const periodEnd = timestamp(dataRincian.period.to);
  const dataDuration = Math.max(0, lastTime - firstTime);
  const periodDuration = periodStart !== null && periodEnd !== null
    ? Math.max(0, periodEnd - periodStart)
    : 0;
  const xPadding = Math.max(
    Number(dataRincian.period.bucket_seconds || 0) * 500,
    dataDuration * 0.025,
    Math.min(60000, periodDuration * 0.02)
  );
  const domain = dataRincian.period?.rentang !== '1jam'
    && Number.isFinite(periodStart) && Number.isFinite(periodEnd)
    ? { start: periodStart, end: periodEnd }
    : Number.isFinite(firstTime) && Number.isFinite(lastTime)
    ? {
      start: Math.max(periodStart ?? firstTime - xPadding, firstTime - xPadding),
      end: Math.min(periodEnd ?? lastTime + xPadding, lastTime + xPadding)
    }
    : PMChartTime.domain([firstTime, lastTime], periodStart, periodEnd);
  if (domain.end <= domain.start) {
    const fallback = PMChartTime.domain([firstTime, lastTime], periodStart, periodEnd);
    domain.start = fallback.start;
    domain.end = fallback.end;
  }
  const { start, end } = domain;
  const savedZoom = sinkronkanViewportZoom(chartId, domain);
  const width = 770, height = 300, left = 58, right = 750, top = 20, bottom = 210;

  const dataRange = maxData - dataMin;
  const yPadding = key.startsWith('suhu')
    ? Math.max(2, dataRange * 0.1)
    : Math.max(dataRange * 0.1, 0.1);
  const autoMin = key.startsWith('suhu')
    ? dataMin - yPadding
    : Math.max(info.minimum, dataMin - yPadding);
  const autoMax = maxData + yPadding;
  const min = savedZoom?.isZoomed ? savedZoom.yMin : autoMin;
  const max = savedZoom?.isZoomed ? savedZoom.yMax : Math.max(autoMax, autoMin + 0.1);
  const y = value => bottom - (value - min) / (max - min) * (bottom - top);
  const x = time => left + (time - start) / Math.max(1, end - start) * (right - left);

  const grid = Array.from({ length: 5 }, (_, index) => {
    const value = min + (max - min) * index / 4;
    const position = y(value).toFixed(1);
    return `<line class="grid" x1="${left}" x2="${right}" y1="${position}" y2="${position}"></line>
      <text class="ax" x="${left - 6}" y="${Number(position) + 4}" text-anchor="end">${angka(value, info.desimal)}</text>`;
  }).join('');

  const duration = end - start;
  const clipId = `chart-plot-${++chartClipCounter}`;
  const timeTicks = PMChartTime.ticks(start, end, kepadatanTickRentang(duration));
  const verticalGrid = timeTicks.values.map(time => {
    const position = x(time);
    return `<line class="grid time-grid" x1="${position.toFixed(1)}" x2="${position.toFixed(1)}"
      y1="${top}" y2="${bottom}"></line>`;
  }).join('');

  const ticks = timeTicks.values.map((time, index) => {
    const position = x(time);
    const label = formatTickRincian(time, end - start);
    const baseline = height - 6;
    return `<text class="ax time-tick" x="${position.toFixed(1)}" y="${baseline}"
      transform="rotate(-45 ${position.toFixed(1)} ${baseline})" text-anchor="end">${escapeHtml(label)}</text>`;
  }).join('');

  const lines = lists.map(item => {
    const points = item.points.slice().sort((a, b) => a.time - b.time);
    const usesRawResolution = item.points.some(point => point.high_resolution);
    const pointResolution = item.points.map(point => Number(point.resolution_seconds))
      .filter(value => Number.isFinite(value) && value > 0);
    const gapInterval = usesRawResolution ? 0 : pointResolution.length
      ? Math.min(...pointResolution) * 1000
      : Number(dataRincian.period.bucket_seconds) * 1000;
    const segments = PMChartTime.splitSegments(points, gapInterval);
    const envelopes = segments
      .filter(segment => segment.length > 1
        && segment.some(point => Number.isFinite(point.minimum) && Number.isFinite(point.maximum)))
      .map(segment => {
        const upper = segment.map((point, index) =>
          `${index ? 'L' : 'M'}${x(point.time).toFixed(1)},${y(point.maximum ?? point.value).toFixed(1)}`);
        const lower = segment.slice().reverse().map(point =>
          `L${x(point.time).toFixed(1)},${y(point.minimum ?? point.value).toFixed(1)}`);
        return `<path class="trend-envelope-band" d="${upper.join(' ')} ${lower.join(' ')} Z"
          fill="${item.color}"></path>`;
      }).join('');
    const paths = segments
      .filter(segment => segment.length > 1)
      .map(segment => {
        const path = segment.map((point, index) =>
          `${index ? 'L' : 'M'}${x(point.time).toFixed(1)},${y(point.value).toFixed(1)}`).join(' ');
        return `<path class="trend-line" d="${path}" stroke="${item.color}"></path>`;
      }).join('');
    const maximumPaths = segments
      .filter(segment => segment.length > 1
        && segment.some(point => Number.isFinite(point.maximum) && point.maximum !== point.value))
      .map(segment => {
        const path = segment.map((point, index) =>
          `${index ? 'L' : 'M'}${x(point.time).toFixed(1)},${y(point.maximum ?? point.value).toFixed(1)}`).join(' ');
        return `<path class="trend-envelope-max" d="${path}" stroke="${item.color}"></path>`;
      }).join('');

    // Threshold digambar sebagai garis horizontal penuh (bukan path berkelok).
    const thresholds = ['warning', 'critical'].map(level => {
      const refPoints = points.filter(point => Number.isFinite(point[level]));
      if (!refPoints.length) return '';
      const val = refPoints[0][level];
      if (val < min || val > max) return '';
      return `<line class="trend-reference th-${level}"
        x1="${left}" x2="${right}" y1="${y(val).toFixed(1)}" y2="${y(val).toFixed(1)}"
        stroke="${item.color}"></line>`;
    }).join('');

    const markers = points.filter(point => Number.isFinite(point.value)).map(point => {
      const cx = x(point.time).toFixed(1);
      const cy = y(point.value).toFixed(1);
      return `<circle class="trend-point trend-point-hit" data-series="${item.id}"
          data-time="${escapeHtml(point.waktu)}"
          data-time-ms="${point.time}"
          data-y="${cy}"
          data-machine="${escapeHtml((item.machineName || item.name).toLocaleUpperCase('id-ID'))}"
          data-component="${escapeHtml(point.peak_component || item.name)}"
          data-status="${escapeHtml(point.status)}"
          data-value="${point.value}"
          data-average="${point.value}"
          data-maximum="${point.maximum ?? point.value}"
          data-minimum="${point.minimum ?? point.value}"
          data-warning="${point.warning ?? ''}"
          data-critical="${point.critical ?? ''}"
          cx="${cx}" cy="${cy}" r="1.5" fill="${item.color}"></circle>`;
    }).join('');

    return `<g data-series-group="${item.id}" data-series-color="${item.color}"
      data-gap-interval-ms="${gapInterval}"
      clip-path="url(#${clipId})">${envelopes}${thresholds}${maximumPaths}${paths}${markers}</g>`;
  }).join('');

  const labelSeries = 'komponen';
  const legend = lists.map(item => `<button type="button" class="lg-m" data-series-toggle="${item.id}"
    aria-pressed="true" style="--c:${item.color}"
    title="Klik untuk toggle · Shift+klik untuk solo satu komponen">${escapeHtml(item.name.toLocaleUpperCase('id-ID'))}
    <small>${escapeHtml(item.building)}</small></button>`).join('');

  const markup = `<div class="trend-chart">
    <div class="trend-legend" aria-label="Tampilkan atau sembunyikan garis ${labelSeries}">${legend}</div>
    <div class="chart-zoom-toolbar" role="group" aria-label="Kontrol zoom grafik">
      <span class="chart-zoom-help">Tarik untuk zoom, Shift+tarik untuk geser</span>
      <button type="button" data-chart-zoom="in" aria-label="Perbesar rentang waktu">+</button>
      <button type="button" data-chart-zoom="out" aria-label="Perkecil rentang waktu" disabled>−</button>
      <button type="button" data-chart-zoom="reset" hidden>Reset zoom</button>
      <span class="chart-zoom-range" aria-live="polite"></span>
    </div>
    <svg class="chart${savedZoom?.isZoomed ? ' is-zoomed' : ''}" viewBox="0 0 ${width} ${height}"
      data-domain-start="${start}" data-domain-end="${end}"
      data-domain-y-min="${min}" data-domain-y-max="${max}" data-chart-id="${escapeHtml(chartId)}"
      data-series-signature="${markupVersion}"
      data-span-gaps="false"
      data-gap-limit-ms="${Math.max(120000, Number(dataRincian.period.bucket_seconds) * 2000)}"
      data-plot-left="${left}" data-plot-right="${right}"
      data-plot-top="${top}" data-plot-bottom="${bottom}"
      data-chart-width="${width}" data-chart-height="${height}" role="img"
      aria-label="Tren ${info.nama} antar komponen dan mesin">
      <defs><clipPath id="${clipId}"><rect x="${left}" y="${top}"
        width="${right - left}" height="${bottom - top}"></rect></clipPath></defs>
      ${grid}${verticalGrid}${lines}
      ${ticks}
      <text class="ax" x="${right}" y="${top + 8}" text-anchor="end">${escapeHtml(unit)}</text>
      <rect class="chart-zoom-selection" x="${left}" y="${top}" width="0"
        height="${bottom - top}" style="display:none"></rect>
    </svg>
  </div>`;
  chartMarkupCache.set(chartId, {
    signature: chartSignature,
    markup
  });
  if (chartMarkupCache.size > 24) {
    chartMarkupCache.delete(chartMarkupCache.keys().next().value);
  }
  return markup;
}

function kepadatanTickRentang(duration) {
  return duration <= 5 * 60 * 1000 ? 8
    : duration <= 2 * 60 * 60 * 1000 ? 10
      : duration >= 24 * 60 * 60 * 1000 && duration < 3 * 24 * 60 * 60 * 1000 ? 8 : 10;
}

function gambarUlangSumbuWaktu(svg, start, end, isZoomed) {
  const left = Number(svg.dataset.plotLeft);
  const right = Number(svg.dataset.plotRight);
  const top = Number(svg.dataset.plotTop);
  const bottom = Number(svg.dataset.plotBottom);
  const height = Number(svg.dataset.chartHeight);
  const duration = Math.max(1, end - start);
  const ticks = PMChartTime.ticks(start, end, kepadatanTickRentang(duration));
  svg.querySelectorAll('.time-grid, .time-tick').forEach(node => node.remove());
  const firstSeries = svg.querySelector('[data-series-group]');
  ticks.values.forEach(time => {
    const position = left + (time - start) / duration * (right - left);
    const grid = document.createElementNS('http://www.w3.org/2000/svg', 'line');
    grid.setAttribute('class', 'grid time-grid');
    grid.setAttribute('x1', position.toFixed(1));
    grid.setAttribute('x2', position.toFixed(1));
    grid.setAttribute('y1', String(top));
    grid.setAttribute('y2', String(bottom));
    const label = document.createElementNS('http://www.w3.org/2000/svg', 'text');
    const baseline = height - 6;
    label.setAttribute('class', 'ax time-tick');
    label.setAttribute('x', position.toFixed(1));
    label.setAttribute('y', String(baseline));
    label.setAttribute('transform', `rotate(-45 ${position.toFixed(1)} ${baseline})`);
    label.setAttribute('text-anchor', 'end');
    label.textContent = formatTickRincian(time, duration, isZoomed);
    svg.insertBefore(grid, firstSeries);
    svg.insertBefore(label, firstSeries);
  });
}

function renderZoomRentang(svg, start, end, isZoomed, reset = false, persist = true) {
  const fullStart = Number(svg.dataset.domainStart);
  const fullEnd = Number(svg.dataset.domainEnd);
  const fullDuration = Math.max(1, fullEnd - fullStart);
  const duration = Math.max(1, end - start);
  const chartId = svg.dataset.chartId;
  if (reset) {
    trendZoomState.delete(chartId);
  } else {
    trendZoomState.set(chartId, {
      isZoomed,
      xMin: start,
      xMax: end,
      yMin: Number(svg.dataset.domainYMin),
      yMax: Number(svg.dataset.domainYMax),
      domainStart: fullStart,
      domainEnd: fullEnd
    });
  }
  const left = Number(svg.dataset.plotLeft);
  const right = Number(svg.dataset.plotRight);
  const top = Number(svg.dataset.plotTop);
  const bottom = Number(svg.dataset.plotBottom);
  const yMinimum = Number(svg.dataset.domainYMin);
  const yMaximum = Number(svg.dataset.domainYMax);
  const visibleY = value => bottom - (value - yMinimum) / Math.max(0.1, yMaximum - yMinimum) * (bottom - top);
  const visibleX = time => left + (time - start) / duration * (right - left);

  svg.dataset.zoomStart = String(start);
  svg.dataset.zoomEnd = String(end);
  svg.classList.toggle('is-zoomed', isZoomed);
  svg.querySelectorAll('[data-series-group]').forEach(group => {
    const hits = [...group.querySelectorAll('.trend-point-hit')];
    const points = hits.map(hit => ({
      time: Number(hit.dataset.timeMs),
      x: visibleX(Number(hit.dataset.timeMs)),
      y: Number(hit.dataset.y),
      average: Number(hit.dataset.average),
      maximum: Number(hit.dataset.maximum),
      minimum: Number(hit.dataset.minimum),
      hit
    })).sort((a, b) => a.time - b.time);

    points.forEach(point => {
      const cx = point.x.toFixed(1);
      point.hit.setAttribute('cx', cx);
    });

    group.querySelectorAll('.trend-line, .trend-envelope-band, .trend-envelope-max').forEach(path => path.remove());
    const firstHit = group.querySelector('.trend-point-hit');
    const segments = PMChartTime.splitSegments(points, Number(group.dataset.gapIntervalMs));
    segments.filter(segment => segment.length > 1).forEach(segment => {
      if (segment.some(point => point.maximum !== point.average || point.minimum !== point.average)) {
        const upper = segment.map((point, index) =>
          `${index ? 'L' : 'M'}${point.x.toFixed(1)},${visibleY(point.maximum).toFixed(1)}`);
        const lower = segment.slice().reverse().map(point =>
          `L${point.x.toFixed(1)},${visibleY(point.minimum).toFixed(1)}`);
        const band = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        band.setAttribute('class', 'trend-envelope-band');
        band.setAttribute('fill', group.dataset.seriesColor);
        band.setAttribute('d', `${upper.join(' ')} ${lower.join(' ')} Z`);
        group.insertBefore(band, firstHit);
      }
      if (segment.some(point => point.maximum !== point.average)) {
        const maximumPath = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        maximumPath.setAttribute('class', 'trend-envelope-max');
        maximumPath.setAttribute('stroke', group.dataset.seriesColor);
        maximumPath.setAttribute('d', segment.map((point, index) =>
          `${index ? 'L' : 'M'}${point.x.toFixed(1)},${visibleY(point.maximum).toFixed(1)}`).join(' '));
        group.insertBefore(maximumPath, firstHit);
      }
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('class', 'trend-line');
        path.setAttribute('stroke', group.dataset.seriesColor);
        path.setAttribute('d', segment.map((point, index) =>
          `${index ? 'L' : 'M'}${point.x.toFixed(1)},${point.y.toFixed(1)}`).join(' '));
        group.insertBefore(path, firstHit);
    });
  });

  gambarUlangSumbuWaktu(svg, start, end, isZoomed);
  const toolbar = svg.closest('.trend-chart').querySelector('.chart-zoom-toolbar');
  const resetButton = toolbar.querySelector('[data-chart-zoom="reset"]');
  const range = toolbar.querySelector('.chart-zoom-range');
  resetButton.hidden = !isZoomed;
  toolbar.querySelector('[data-chart-zoom="out"]').disabled = !isZoomed;
  toolbar.querySelector('[data-chart-zoom="in"]').disabled = duration <= Math.max(1000, fullDuration / 10000);
  range.textContent = isZoomed
    ? `Tampilan: ${formatTickRincian(start, duration, true)} – ${formatTickRincian(end, duration, true)}`
    : '';
  if (persist) simpanZoomTren();
}

function terapkanRentangZoom(svg, start, end, reset = false, persist = true) {
  const fullStart = Number(svg.dataset.domainStart);
  const fullEnd = Number(svg.dataset.domainEnd);
  const fullDuration = Math.max(1, fullEnd - fullStart);
  const minimumDuration = Math.min(fullDuration, Math.max(1000, fullDuration / 10000));
  const duration = Math.min(fullDuration, Math.max(minimumDuration, end - start));
  const center = (start + end) / 2;
  let nextStart = center - duration / 2;
  let nextEnd = center + duration / 2;
  if (nextStart < fullStart) {
    nextEnd += fullStart - nextStart;
    nextStart = fullStart;
  }
  if (nextEnd > fullEnd) {
    nextStart -= nextEnd - fullEnd;
    nextEnd = fullEnd;
  }
  renderZoomRentang(
    svg,
    nextStart,
    nextEnd,
    !reset && nextEnd - nextStart < fullDuration - 1,
    reset,
    persist
  );
}

function pulihkanZoomTren(root) {
  root.querySelectorAll('.trend-chart .chart[data-chart-id]').forEach(svg => {
    const savedZoom = trendZoomState.get(svg.dataset.chartId);
    if (savedZoom?.isZoomed) {
      renderZoomRentang(svg, savedZoom.xMin, savedZoom.xMax, true);
    }
  });
}

function resetZoomTren() {
  trendZoomState.clear();
  simpanZoomTren();
  chartMarkupCache.clear();
}

function resetStateFilterRincian() {
  abortControllerRincian?.abort();
  dataRincian = null;
  halamanAlert = 1;
  resetZoomTren();
}

function posisiPointerChart(svg, event) {
  const matrix = svg.getScreenCTM();
  if (!matrix) return null;
  const point = svg.createSVGPoint();
  point.x = event.clientX;
  point.y = event.clientY;
  const position = point.matrixTransform(matrix.inverse());
  return { x: position.x, y: position.y };
}

function ringkasanKpi(items) {
  return `<section class="kpi-grid" aria-label="Ringkasan periode">${items.map(([label, value, style, note]) =>
    `<article class="kpi-card ${style || ''}"><span>${label}</span><strong>${value}</strong>${note ? `<small>${note}</small>` : ''}</article>`
  ).join('')}</section>`;
}

function renderViewDenganGrafikTetap(view, markup) {
  const charts = new Map([...view.querySelectorAll('.trend-chart .chart[data-chart-id]')]
    .map(svg => [svg.dataset.chartId, svg]));
  view.innerHTML = markup;
  view.querySelectorAll('.trend-chart .chart[data-chart-id]').forEach(newSvg => {
    const existingSvg = charts.get(newSvg.dataset.chartId);
    if (!existingSvg) return;
    if (existingSvg.dataset.seriesSignature === newSvg.dataset.seriesSignature) {
      newSvg.replaceWith(existingSvg);
      return;
    }
    [...existingSvg.attributes].forEach(attribute => existingSvg.removeAttribute(attribute.name));
    [...newSvg.attributes].forEach(attribute => existingSvg.setAttribute(attribute.name, attribute.value));
    existingSvg.replaceChildren(...[...newSvg.childNodes]);
    newSvg.replaceWith(existingSvg);
  });
}

function renderSemua() {
  const machines = dataRincian.machines || [];
  if (!machines.length) {
    $('view-all').innerHTML = '<section class="card empty-state">Belum ada data mesin untuk gedung dan periode ini.</section>';
    return;
  }
  const allComponents = machines.flatMap(machine => machine.komponen || []);
  const activeComponents = allComponents.filter(component => component.nyala);
  const offlineComponents = allComponents.filter(component => !component.nyala);
  const activeAlerts = allComponents.filter(component => component.alert_active);
  const kpis = [
    ['Mesin dibandingkan', machines.length, ''],
    ['Komponen aktif', `${activeComponents.length}/${allComponents.length}`, 'is-normal'],
    ['Komponen mati', offlineComponents.length, offlineComponents.length ? 'is-critical' : 'is-normal'],
    ['Alert belum ditangani', activeAlerts.length, activeAlerts.length ? 'is-critical' : 'is-normal']
  ];
  const selectedIndicators = new Set(indikatorTerpilih);
  const indicatorPicker = `<div class="indicator-picker" role="group" aria-label="Pilih indikator tren semua mesin">
    ${indikatorSemuaMesin.map(indicator => `<button type="button"
      class="indicator-picker-button${selectedIndicators.has(indicator.key) ? ' is-selected' : ''}"
      data-overview-indicator="${indicator.key}"
      aria-pressed="${selectedIndicators.has(indicator.key)}">${indicator.label}</button>`).join('')}
  </div>`;
  const axisPicker = ['getaran', 'perpindahan'].filter(category =>
    selectedIndicators.has(category)).map(category => `
      <div class="indicator-axis-group" role="group" aria-label="Pilih sumbu ${category}">
        <span>${category === 'getaran' ? 'Getaran' : 'Perpindahan'}</span>
        ${sumbuTersedia.map(axis => {
          const selected = sumbuTerpilih[category].includes(axis);
          return `<button type="button"
            class="indicator-axis-button${selected ? ' is-selected' : ''}"
            data-overview-axis-category="${category}" data-overview-axis="${axis}"
            aria-pressed="${selected}">Sumbu ${axis.toUpperCase()}</button>`;
        }).join('')}
      </div>`).join('');
  const metrics = [];
  indikatorSemuaMesin.filter(metric => selectedIndicators.has(metric.key)).forEach(metric => {
    if (metric.key === 'getaran' || metric.key === 'perpindahan') {
      sumbuTerpilih[metric.key].forEach(axis => {
        const axisName = axis.toUpperCase();
        const vibration = metric.key === 'getaran';
        metrics.push({
          key: `${metric.key}_${axis}`,
          title: `${vibration ? 'Tren Getaran' : 'Tren Perpindahan'} Sumbu ${axisName} per Komponen`,
          unit: metric.unit,
          description: `Setiap garis mewakili komponen sensor yang berbeda; garis tidak mencampur nilai antar komponen.`
        });
      });
    } else {
      metrics.push(metric);
    }
  });
  const charts = metrics.map(metric => {
    let seriesIndex = 0;
    const series = machines.flatMap(machine => (machine.component_trends || []).map(component => {
      const index = seriesIndex++;
      return {
        id: String(component.id_komponen),
        name: `${machine.nama} · ${component.nama}`,
        machineName: machine.nama,
        building: `${machine.gedung} · ID ${component.id_komponen}`,
        color: machineColor(index),
        points: component.trends && component.trends[metric.key]
      };
    })).filter(item => Array.isArray(item.points) && item.points.length);
    return series.length ? `<figure class="trend-figure" data-metric="${metric.key}"
      data-chart-mode="overview" data-unit="${escapeHtml(metric.unit)}">
      <figcaption>${metric.title} <span>(${escapeHtml(metric.unit)})</span></figcaption>
      <p class="trend-figure-description">${metric.description}</p>
      ${grafikSemua(series, metric.key, 'mesin', `overview-${metric.key}`)}
    </figure>` : '';
  }).join('');
  const peakCell = (machine, metric) => {
    const peak = machine.period_peaks && machine.period_peaks[metric];
    if (!peak) return '<td class="num">-</td><td>-</td>';
    return `<td class="num">${angka(peak.nilai, metrik[metric].desimal)}</td>
      <td>${escapeHtml(judulKomponen(peak.peak_component))}</td>`;
  };
  const rows = machines.map((machine, index) => {
    const total = (machine.komponen || []).length;
    const online = Number(machine.komponen_nyala) || 0;
    const offline = Math.max(0, total - online);
    const statusClass = kelasStatus(machine.s);
    return `<tr>
      <td><strong>${escapeHtml(String(machine.nama).toLocaleUpperCase('id-ID'))}</strong><small>${escapeHtml(machine.gedung)} · ${total} komponen</small></td>
      <td><span class="status-badge is-${statusClass}">${escapeHtml(String(machine.s).toLocaleUpperCase('id-ID'))}</span></td>
      <td class="num">${online} aktif / ${offline} mati</td>
      <td class="num">${Number(machine.komponen_alert_aktif) || 0}</td>
      ${peakCell(machine, 'suhu_panel')}${peakCell(machine, 'suhu_motor')}
      ${peakCell(machine, 'getaran')}
      ${peakCell(machine, 'perpindahan')}${peakCell(machine, 'kelembapan')}
      <td><button type="button" class="detail-machine-button" data-detail-machine="${index}">Lihat Detail Mesin</button></td>
    </tr>`;
  }).join('');
  renderViewDenganGrafikTetap($('view-all'), `
    ${ringkasanKpi(kpis)}
    ${renderAlertSection()}
    <section class="card analysis-section">
      <div class="section-heading"><div><p class="section-eyebrow">POLA SENSOR</p><h2>Perbandingan tren</h2></div>
        <span class="section-context">${escapeHtml(dataRincian.period.label)} · ${machines.length} mesin</span></div>
      <p class="trend-note">Garis menunjukkan AVG per komponen; pita menunjukkan rentang MIN–MAX. Zoom ke rentang di bawah 3 jam untuk memuat sampel detail. Arahkan kursor untuk melihat AVG, MAX, dan MIN. Klik legenda untuk toggle; <kbd>Shift</kbd>+klik untuk solo satu garis.</p>
    <div class="trend-indicator-row"><span>Indikator</span>
      <div class="indicator-picker-controls">${indicatorPicker}${axisPicker
        ? `<div class="indicator-axis-groups">${axisPicker}</div>` : ''}</div>
    </div>
    <div class="trend-grid">${charts || `<p class="empty">${metrics.length
      ? 'Tidak ada data indikator terpilih pada periode ini.'
      : 'Pilih setidaknya satu indikator untuk menampilkan grafik.'}</p>`}</div>
    </section>
    <section class="card analysis-section">
      <div class="section-heading"><div><p class="section-eyebrow">RINGKASAN PER ASET</p><h2>Perbandingan kondisi mesin</h2></div>
        <span class="section-context">${machines.length} mesin</span></div>
      <div class="table-scroll"><table class="analysis-table comparison-table">
        <thead>
          <tr>
            <th rowspan="2">Mesin / Gedung</th>
            <th rowspan="2">Status</th>
            <th rowspan="2">Aktif / Mati</th>
            <th rowspan="2">Alert aktif</th>
            <th colspan="2" class="is-metric-group">Suhu Panel (°C)</th>
            <th colspan="2" class="is-metric-group">Suhu Motor (°C)</th>
            <th colspan="2" class="is-metric-group">Getaran (mm/s)</th>
            <th colspan="2" class="is-metric-group">Perpindahan (µm)</th>
            <th colspan="2" class="is-metric-group">Kelembapan (% RH)</th>
            <th rowspan="2">Aksi</th>
          </tr>
          <tr>
            <th class="is-sub">Puncak</th><th class="is-sub">Komponen</th>
            <th class="is-sub">Puncak</th><th class="is-sub">Komponen</th>
            <th class="is-sub">Puncak</th><th class="is-sub">Komponen</th>
            <th class="is-sub">Puncak</th><th class="is-sub">Komponen</th>
            <th class="is-sub">Puncak</th><th class="is-sub">Komponen</th>
          </tr>
        </thead>
        <tbody>${rows}</tbody>
      </table></div>
    </section>`);
  pulihkanZoomTren($('view-all'));
}

function renderMesin() {
  const machineName = $('filter-mesin').value;
  const machine = (dataRincian.machines || []).find(item => item.nama === machineName);
  const selectedComponentId = $('filter-komponen').value;
  const allComponents = (dataRincian.components || []).filter(component =>
    !selectedComponentId || String(component.id_komponen) === selectedComponentId);
  if (!machine || !allComponents.length) {
    $('view-one').innerHTML = '<section class="card empty-state">Tidak ditemukan komponen untuk mesin dan periode yang dipilih.</section>';
    return;
  }

  const enabledSensors = [...new Set(allComponents.flatMap(component =>
    (component.sensors || []).map(sensor => sensor.key)))];
  const latestValues = key => allComponents.map(component => {
    const reading = component.offline
      ? component.last_recorded?.[key]?.value
      : component.current?.[key];
    return reading === null || reading === undefined ? null : Number(reading);
  }).filter(value => Number.isFinite(value));
  const maxOf = key => {
    const values = latestValues(key);
    return values.length ? Math.max(...values) : null;
  };
  const activeComponentCount = allComponents.filter(component => component.nyala).length;
  const alertCount = allComponents.filter(component => component.alert_active).length;
  const statusClass = kelasStatus(machine.s);
  const kpis = [
    ['Status mesin',
      `<span class="status-badge is-${statusClass}">${escapeHtml(String(machine.s).toLocaleUpperCase('id-ID'))}</span>`,
      '', machine.nyala ? 'Menyala' : 'Mati'],
    ['Alert aktif', alertCount, ''],
    ['Komponen', allComponents.length, '', `${activeComponentCount} aktif`],
    ...enabledSensors.map(key => {
      const sensor = allComponents.flatMap(component => component.sensors || []).find(item => item.key === key);
      const value = maxOf(key);
      return [
        `${sensor ? escapeHtml(sensor.label) : key} terakhir`,
        value === null ? 'Tidak tersedia' : `${angka(value, key.startsWith('perpindahan_') ? 3 : 1)} <small>${escapeHtml(sensor.unit)}</small>`,
        '',
        'Dalam rentang terpilih; nilai tersimpan jika offline'
      ];
    }),
    ['Waktu aktif', escapeHtml(machine.waktuAktif), 'is-normal']
  ];
  const componentStatus = component => {
    const systemStatus = String(component.status || 'UNKNOWN').toUpperCase();
    const operationalStatus = String(component.status_operasional || systemStatus).toUpperCase();
    const systemClass = operationalStatus === 'MACHINE_ERROR' || operationalStatus === 'SENSOR_ERROR'
      ? 'critical'
      : ['SENSOR_OFFLINE', 'HAIWELL_OFFLINE', 'STANDBY'].includes(operationalStatus)
        ? 'info'
        : 'normal';
    const labels = {
      NORMAL: 'Mesin ON · Sistem Normal',
      WARNING: 'Mesin ON · Warning',
      CRITICAL: 'Mesin ON · Critical',
      STANDBY: 'Mesin IDLE / STANDBY',
      MACHINE_ERROR: 'MACHINE_ERROR · Trip PLC',
      SENSOR_OFFLINE: 'SENSOR_OFFLINE · RS485 timeout',
      SENSOR_ERROR: 'SENSOR_ERROR · Nilai anomali',
      HAIWELL_OFFLINE: 'HAIWELL_OFFLINE · Perangkat terputus'
    };
    const operationalLabels = {
      NORMAL: 'Operasional Mesin: ON',
      WARNING: 'Operasional Mesin: ON · Warning',
      CRITICAL: 'Operasional Mesin: ON · Critical',
      STANDBY: 'Operasional Mesin: IDLE / STANDBY',
      MACHINE_ERROR: 'Operasional Mesin: MACHINE_ERROR · Trip PLC',
      SENSOR_OFFLINE: 'Status Sensor: SENSOR_OFFLINE',
      SENSOR_ERROR: 'Status Sensor: SENSOR_ERROR'
    };
    const haiwellBadge = systemStatus === operationalStatus
      ? ''
      : `<span class="status-badge is-info">${escapeHtml(labels[systemStatus] || systemStatus)}</span>`;
    const seen = component.last_seen
      ? `Haiwell terakhir terlihat: ${waktu(component.last_seen)}${component.haiwell_offline
        ? ` · Offline ${escapeHtml(durasiElapsed(component.last_seen_age_seconds))}`
        : ''}`
      : 'Haiwell belum pernah terdeteksi';
    const descriptions = [
      component.deskripsi_operasional,
      systemStatus !== operationalStatus ? component.deskripsi : ''
    ].filter((description, index, list) => description && list.indexOf(description) === index);
    return `<span class="status-badge is-${systemClass}">${escapeHtml(operationalLabels[operationalStatus] || operationalStatus)}</span>
      ${haiwellBadge}
      <span class="status-badge is-${kelasStatus(component.status_kondisi)}">${escapeHtml(labelStatus(component))}</span>
      ${descriptions.map(description =>
        `<small class="component-system-description">${escapeHtml(description)}</small>`
      ).join('') || '<small class="component-system-description">Tidak ada deskripsi status.</small>'}
      <small class="component-last-reading">${escapeHtml(seen)}</small>`;
  };
  const componentConnection = component =>
    `${badgeKoneksi(component)}${infoWaktuKomponen(component)}`;
  const metricValue = (component, sensor) => {
    const reading = component.offline
      ? component.last_recorded?.[sensor.key]?.value
      : component.current?.[sensor.key];
    if (reading === null || reading === undefined || !Number.isFinite(Number(reading))) {
      return component.offline ? 'Tidak ada nilai tersimpan' : 'Tidak ada data dalam rentang';
    }
    return `${angka(reading, sensor.key.startsWith('perpindahan_') ? 3 : sensor.key.startsWith('getaran_') ? 2 : 1)} ${sensor.unit}`;
  };
  const recapValue = (component, sensor) => {
    const reading = component.offline
      ? component.last_recorded?.[sensor.key]?.value
      : component.current?.[sensor.key];
    if (reading === null || reading === undefined || !Number.isFinite(Number(reading))) {
      return `<span class="metric-unavailable">${component.offline ? 'Nilai tidak tersimpan' : 'Tidak ada data dalam rentang'}</span>`;
    }
    return `<span class="num">${escapeHtml(metricValue(component, sensor))}</span>
      ${component.offline ? '<small class="metric-context">Sebelum offline</small>' : ''}`;
  };
  const sensorsByKey = new Map();
  const seriesBySensorKey = new Map();
  allComponents.forEach(component => {
    const componentSeries = new Map();
    (component.sensors || []).forEach(sensor => {
      sensorsByKey.set(sensor.key, sensor);
      const series = {
        id: component.id_komponen,
        name: judulKomponen(component.nama),
        building: `ID ${component.id_komponen}`,
        color: machineColor(component.id_komponen),
        points: [],
        buckets: new Map()
      };
      componentSeries.set(sensor.key, { sensor, series });
      if (!seriesBySensorKey.has(sensor.key)) seriesBySensorKey.set(sensor.key, []);
      seriesBySensorKey.get(sensor.key).push(series);
    });
    (component.history || []).forEach(record => {
      Object.entries(record.values || {}).forEach(([key, rawValue]) => {
        const definition = componentSeries.get(key);
        const value = Number(rawValue);
        if (!definition || !Number.isFinite(value)) return;
        const sensor = definition.sensor;
        const extremum = record.extremum || 'sample';
        const bucketed = record.bucket_slot !== null && record.bucket_slot !== undefined
          && ['avg', 'max', 'min'].includes(extremum);
        const identity = bucketed
          ? `bucket:${record.bucket_slot}`
          : `point:${record.waktu}:${definition.series.buckets.size}`;
        let point = definition.series.buckets.get(identity);
        if (!point) {
          point = {
            waktu: record.waktu,
            bucket_slot: bucketed ? Number(record.bucket_slot) : null,
            avg: null,
            max: null,
            min: null,
            count: 1,
            resolution_seconds: Number(record.resolution_seconds)
              || (bucketed ? Number(dataRincian.period?.bucket_seconds) || 1 : 0),
            high_resolution: record.high_resolution === true
          };
          definition.series.buckets.set(identity, point);
        }
        if (extremum === 'avg') {
          point.avg = value;
          point.count = Math.max(1, Number(record.counts?.[key]) || 1);
        } else if (extremum === 'max') {
          point.max = value;
        } else if (extremum === 'min') {
          point.min = value;
        } else {
          point.avg = value;
          point.max = value;
          point.min = value;
          point.latest_observation = extremum === 'latest';
        }
        const statusValue = point.avg === null ? value : point.avg;
        point.warning = sensor.warning;
        point.critical = sensor.critical;
        point.peak_component = component.nama;
        point.status = sensor.critical !== null && statusValue >= sensor.critical
          ? 'critical'
          : sensor.warning !== null && statusValue >= sensor.warning
            ? 'warning'
            : 'normal';
      });
    });
    componentSeries.forEach(({ sensor, series }) => {
      const points = [...series.buckets.values()].map(point => {
        const average = point.avg;
        return {
          ...point,
          avg: average,
          max: point.max ?? average,
          min: point.min ?? average,
          nilai: average
        };
      }).sort((left, right) => left.waktu.localeCompare(right.waktu));
      const bucketSeconds = Number(dataRincian.period?.bucket_seconds) || 0;
      const withGaps = [];
      points.forEach((point, index) => {
        if (index && bucketSeconds > 0
          && point.bucket_slot !== null && points[index - 1].bucket_slot !== null
        ) {
          for (let slot = points[index - 1].bucket_slot + 1; slot < point.bucket_slot; slot += 1) {
            const gapDate = new Date(slot * bucketSeconds * 1000);
            const pad = value => String(value).padStart(2, '0');
            const gapTime = `${gapDate.getFullYear()}-${pad(gapDate.getMonth() + 1)}-${pad(gapDate.getDate())}`
              + ` ${pad(gapDate.getHours())}:${pad(gapDate.getMinutes())}:${pad(gapDate.getSeconds())}`;
            withGaps.push({
              waktu: gapTime,
              bucket_slot: slot,
              avg: null,
              nilai: null,
              min: null,
              max: null,
              gap: true,
              warning: sensor.warning,
              critical: sensor.critical,
              peak_component: component.nama
            });
          }
        }
        withGaps.push(point);
      });
      series.points = withGaps;
      delete series.buckets;
    });
  });
  const sensorKeys = [...sensorsByKey.keys()];
  const sensorCharts = sensorKeys.map(key => {
    const sensor = sensorsByKey.get(key);
    const metric = key.startsWith('suhu_') ? 'suhu'
      : key.startsWith('getaran_') ? 'getaran'
        : key.startsWith('perpindahan_') ? 'perpindahan'
          : 'kelembapan';
    const series = (seriesBySensorKey.get(key) || []).filter(item => item.points.length);
    return series.length ? `<figure class="trend-figure detail-trend-figure" data-metric="${metric}">
      <figcaption>${escapeHtml(sensor.label)} <span>${escapeHtml(sensor.unit)}</span></figcaption>
      ${grafikSemua(series, metric, 'komponen', `detail-${key}`)}
    </figure>` : '';
  }).join('');
  const columns = sensorKeys.map(key => `<th>${escapeHtml(sensorsByKey.get(key).label)} (${escapeHtml(sensorsByKey.get(key).unit)})</th>`).join('');
  const tableRows = allComponents.map(component => `<tr>
    <td><strong>${escapeHtml(judulKomponen(component.nama))}</strong><small>ID ${component.id_komponen}</small></td>
    <td><div class="status-stack">${componentStatus(component)}${componentConnection(component)}</div></td>
    ${sensorKeys.map(key => {
      const sensor = sensorsByKey.get(key);
      const present = (component.sensors || []).some(item => item.key === key);
      return `<td>${present ? recapValue(component, sensor) : '<span class="metric-unavailable">-</span>'}</td>`;
    }).join('')}
  </tr>`).join('');
  renderViewDenganGrafikTetap($('view-one'), `
    ${ringkasanKpi(kpis)}
    ${renderAlertSection()}
    <section class="card analysis-section">
      <div class="section-heading"><div><p class="section-eyebrow">PERGERAKAN NILAI</p><h2>Tren sensor</h2></div>
        <span class="section-context">${escapeHtml(dataRincian.period.label)}</span></div>
      <p class="trend-note">Garis menunjukkan AVG; pita menunjukkan MIN–MAX. Celah tanpa data dipisahkan. Arahkan kursor untuk melihat AVG, MAX, dan MIN.</p>
      <div class="detail-trend-grid">${sensorCharts || '<p class="empty">Belum ada riwayat pembacaan sensor untuk periode ini.</p>'}</div>
    </section>
    <section class="card analysis-section">
      <div class="section-heading"><div><p class="section-eyebrow">KONDISI TERKINI</p><h2>Rekap per komponen</h2></div>
        <span class="section-context">${escapeHtml(String(machine.nama).toLocaleUpperCase('id-ID'))} · ${escapeHtml(machine.gedung)}</span></div>
      <div class="table-scroll"><table class="analysis-table">
        <thead><tr><th>Komponen</th><th>Status saat ini</th>${columns}</tr></thead>
        <tbody>${tableRows}</tbody>
      </table></div>
    </section>`);
  pulihkanZoomTren($('view-one'));
}

function sensorLabel(key) {
  const aliases = { suhu: 'Suhu', getaran: 'Getaran', kelembapan: 'Kelembapan' };
  for (const component of dataRincian.components || []) {
    const found = (component.sensors || []).find(sensor => sensor.key === key);
    if (found) return found.label;
  }
  const definition = typeof INDIKATOR !== 'undefined' ? INDIKATOR[key] : null;
  return definition?.nama || aliases[key] || judulKomponen(key);
}

function alertHandling(status) {
  const normalized = String(status || '').trim().toLowerCase().replace(/[\s_-]/g, '');
  if (normalized === 'sedangditangani') return 'Sedang Ditangani';
  if (normalized === 'telahditangani') return 'Telah Ditangani';
  return 'Belum Ditangani';
}

function isiSelect(select, values, placeholder, current, componentOption = false) {
  const first = document.createElement('option');
  first.value = '';
  first.textContent = placeholder;
  select.replaceChildren(first);
  values.forEach(item => {
    const option = document.createElement('option');
    option.value = componentOption ? String(item.id_komponen) : String(item);
    option.textContent = componentOption
      ? judulKomponen(item.nama)
      : String(item).toLocaleUpperCase('id-ID');
    select.append(option);
  });
  select.value = [...select.options].some(option => option.value === String(current || ''))
    ? String(current || '')
    : '';
}

function updateFilterIndicators() {
  const componentGroup = $('komponen-group');
  const buildingSelect = $('filter-gedung');
  const machineSelect = $('filter-mesin');
  const componentSelect = $('filter-komponen');
  const filters = [
    { select: buildingSelect, active: Boolean(buildingSelect?.value) },
    { select: machineSelect, active: Boolean(machineSelect?.value) },
    {
      select: componentSelect,
      active: Boolean(componentGroup && !componentGroup.hidden && componentSelect?.value)
    }
  ];
  filters.forEach(filter => {
    const select = filter.select;
    if (!select) return;
    select.classList.toggle('has-selection', filter.active);
    select.style.backgroundColor = filter.active ? '#e3edf8' : '';
    select.style.borderColor = filter.active ? '#334e6b' : '';
    select.style.borderWidth = filter.active ? '2px' : '';
    select.style.boxShadow = filter.active ? 'inset 4px 0 #243b53' : '';
    select.style.fontWeight = filter.active ? '750' : '';
  });
}

function setActiveRange(activeRange) {
  document.querySelectorAll('[data-range]').forEach(button => {
    const active = button.dataset.range === activeRange;
    button.classList.toggle('is-active', active);
    button.setAttribute('aria-pressed', String(active));
    button.style.backgroundColor = active ? '#33445d' : '';
    button.style.borderColor = active ? '#33445d' : '';
    button.style.color = active ? '#fff' : '';
    button.style.boxShadow = active ? '0 2px 5px rgb(25 39 61 / 18%)' : '';
  });

  const picker = $('date-picker');
  if (!picker) return;
  const customActive = activeRange === 'custom';
  picker.classList.toggle('is-active', customActive);
  const summary = picker.querySelector('summary');
  if (!summary) return;
  summary.style.backgroundColor = customActive ? '#33445d' : '';
  summary.style.borderColor = customActive ? '#33445d' : '';
  summary.style.color = customActive ? '#fff' : '';
}

function labelGedung(value) {
  const building = String(value || '').trim().toLocaleUpperCase('id-ID');
  const numberedBuilding = building.match(/^(?:GEDUNG\s*)?N?(\d+)$/i);
  return numberedBuilding ? `N${numberedBuilding[1]}` : building;
}

function syncFilters(payload) {
  const building = labelGedung(
    $('filter-gedung').value ||
    filterTersimpan?.gedung ||
    payload.filters.gedung_terpilih ||
    (payload.filters.gedung || [])[0] ||
    ''
  );
  const machine = $('filter-mesin').value || filterTersimpan?.mesin || '';
  const component = $('filter-komponen').value || filterTersimpan?.id_komponen || '';
  isiSelect($('filter-gedung'), payload.filters.gedung || [], 'Pilih Gedung', building);
  isiSelect($('filter-mesin'), payload.filters.mesin || [], 'Semua Mesin', machine);
  isiSelect($('filter-komponen'), payload.filters.komponen || [], 'Semua Komponen', component, true);
  const componentName = filterTersimpan?.nama_komponen || parameterURL.get('komponen');
  if (!$('filter-komponen').value && componentName) {
    const found = [...$('filter-komponen').options].find(option =>
      option.textContent.toLowerCase() === judulKomponen(componentName).toLowerCase());
    if (found) $('filter-komponen').value = found.value;
  }
  const detailMode = Boolean($('filter-mesin').value);
  $('filter-komponen').hidden = !detailMode;
  const komponenGroup = $('komponen-group');
  if (komponenGroup) komponenGroup.hidden = !detailMode;
  if (!detailMode) $('filter-komponen').value = '';
  filterOptionsReady = true;
  updateFilterIndicators();
}

function koreksiFilterTersimpan() {
  if (!filterTersimpan) return false;
  let changed = false;
  let needsReload = false;
  if (filterTersimpan.mesin && $('filter-mesin').value !== filterTersimpan.mesin) {
    $('filter-mesin').value = '';
    $('filter-komponen').value = '';
    changed = true;
    needsReload = true;
  } else if (filterTersimpan.id_komponen
    && $('filter-komponen').value !== filterTersimpan.id_komponen) {
    $('filter-komponen').value = '';
    changed = true;
    needsReload = true;
  }
  if (filterTersimpan.nama_komponen && !$('filter-komponen').value) {
    filterTersimpan.nama_komponen = '';
    changed = true;
  }
  if (changed) {
    resetStateFilterRincian();
    simpanFilterRincian();
  }
  return needsReload;
}

function activeRangeDates(range) {
  const end = new Date();
  const start = new Date(end);
  if (range === '7hari') start.setDate(start.getDate() - 6);
  if (range === '30hari') start.setDate(start.getDate() - 29);
  const dateValue = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  $('tanggal-mulai').value = dateValue(start);
  $('tanggal-akhir').value = dateValue(end);
}

function timestampCursorRincian() {
  if (!dataRincian) return '';
  const latestPerSeries = new Map();
  const record = (key, time) => {
    if (typeof time !== 'string' || !time) return;
    if (!latestPerSeries.has(key) || time > latestPerSeries.get(key)) {
      latestPerSeries.set(key, time);
    }
  };
  if (dataRincian.mode === 'detail') {
    (dataRincian.components || []).forEach(component => {
      (component.history || []).forEach(point => {
        Object.keys(point.values || {}).forEach(key => {
          record(`${component.id_komponen}:${key}`, point.waktu);
        });
      });
    });
  } else {
    (dataRincian.machines || []).forEach(machine => {
      Object.entries(machine.trends || {}).forEach(([metric, points]) => {
        (points || []).forEach(point => {
          record(`${machine.gedung}:${machine.nama}:${metric}`, point.waktu);
        });
      });
      (machine.component_trends || []).forEach(component => {
        Object.entries(component.trends || {}).forEach(([metric, points]) => {
          (points || []).forEach(point => {
            record(`${component.id_komponen}:${metric}`, point.waktu);
          });
        });
      });
    });
  }
  return [...latestPerSeries.values()].sort().pop() || dataRincian.period?.to || '';
}

function gabungkanRefreshRincian(payload) {
  if (!dataRincian || payload.mode !== dataRincian.mode) return payload;
  if (payload.mode === 'detail') {
    const periodFrom = payload.period?.from || '';
    const periodTo = payload.period?.to || '';
    const sebelumnya = new Map((dataRincian.components || [])
      .map(component => [String(component.id_komponen), component]));
    (payload.components || []).forEach(component => {
      const oldComponent = sebelumnya.get(String(component.id_komponen));
      if (!oldComponent) return;
      const history = new Map();
      const addPoint = (point, incoming) => {
        if ((periodFrom && point.waktu < periodFrom) || (periodTo && point.waktu > periodTo)) return;
        Object.entries(point.values || {}).forEach(([key, value]) => {
          const bucketed = point.bucket_slot !== null && point.bucket_slot !== undefined;
          const identity = bucketed
            ? `bucket:${point.bucket_slot}:${point.extremum}:${key}`
            : `point:${key}:${point.waktu}`;
          const current = history.get(identity);
          const isMinimum = point.extremum === 'min';
          const sampleCount = Math.max(1, Number(point.counts?.[key]) || 1);
          const previousCount = Math.max(1, Number(current?.counts?.[key]) || 1);
          const isAverage = point.extremum === 'avg';
          const betterValue = !current
            || (isMinimum ? Number(value) < Number(current.values[key])
              : point.extremum === 'max' ? Number(value) > Number(current.values[key])
                : !isAverage && Number(value) > Number(current.values[key]));
          const sameValueLater = current && Number(value) === Number(current.values[key])
            && point.waktu > current.waktu;
          if (betterValue || sameValueLater || (current && isAverage)) {
            const mergedValue = current && isAverage
              ? ((Number(current.values[key]) * previousCount) + (Number(value) * sampleCount))
                / (previousCount + sampleCount)
              : Number(value);
            history.set(identity, {
              waktu: point.waktu,
              bucket_slot: point.bucket_slot ?? null,
              extremum: point.extremum || 'sample',
              counts: {
                [key]: current && isAverage ? previousCount + sampleCount : sampleCount
              },
              values: { [key]: mergedValue }
            });
          }
        });
      };
      (oldComponent.history || []).forEach(point => addPoint(point, false));
      (component.history || []).forEach(point => addPoint(point, true));
      component.history = [...history.values()]
        .sort((left, right) => left.waktu.localeCompare(right.waktu));
    });
    return payload;
  }

  const sebelumnya = new Map((dataRincian.machines || [])
    .map(machine => [`${machine.gedung}\u001f${machine.nama}`, machine]));
  const periodFrom = payload.period?.from || '';
  const periodTo = payload.period?.to || '';
  const mergeTrendPoints = (previousPoints, incomingPoints) => {
    const points = new Map();
    const addPoint = (point, incoming) => {
      if ((periodFrom && point.waktu < periodFrom) || (periodTo && point.waktu > periodTo)) return;
      const key = point.latest_observation
        ? 'latest'
        : point.bucket_slot !== undefined
          ? `bucket:${point.bucket_slot}`
          : `point:${point.waktu}`;
      const current = points.get(key);
      if (point.gap) {
        if (!current) points.set(key, point);
        return;
      }
      if (!current || current.gap) {
        points.set(key, point);
        return;
      }
      if (point.latest_observation) {
        if (incoming && point.waktu > current.waktu) points.set(key, point);
        return;
      }
      if (Number.isFinite(Number(point.avg)) && Number.isFinite(Number(current.avg))) {
        const oldCount = Math.max(1, Number(current.count) || 1);
        const newCount = Math.max(1, Number(point.count) || 1);
        const count = oldCount + newCount;
        const average = (Number(current.avg) * oldCount + Number(point.avg) * newCount) / count;
        points.set(key, {
          ...current,
          ...point,
          nilai: average,
          avg: average,
          max: Math.max(Number(current.max), Number(point.max)),
          min: Math.min(Number(current.min), Number(point.min)),
          count
        });
      } else if (Number(point.nilai) > Number(current.nilai)) {
        points.set(key, point);
      }
    };
    (previousPoints || []).forEach(point => addPoint(point, false));
    (incomingPoints || []).forEach(point => addPoint(point, true));
    return [...points.values()]
      .sort((left, right) => String(left.waktu).localeCompare(String(right.waktu)));
  };
  const mergeTrendSets = (previousTrends, incomingTrends) => {
    const merged = { ...(previousTrends || {}) };
    Object.keys(incomingTrends || {}).forEach(metric => {
      merged[metric] = mergeTrendPoints(previousTrends?.[metric], incomingTrends[metric]);
    });
    Object.keys(merged).forEach(metric => {
      if (!Object.prototype.hasOwnProperty.call(incomingTrends || {}, metric)) {
        merged[metric] = mergeTrendPoints(previousTrends?.[metric], []);
      }
    });
    return merged;
  };
  (payload.machines || []).forEach(machine => {
    const oldMachine = sebelumnya.get(`${machine.gedung}\u001f${machine.nama}`);
    if (!oldMachine) return;
    Object.keys(machine.trends || {}).forEach(metric => {
      const points = new Map();
      const addPoint = (point, incoming) => {
        if ((periodFrom && point.waktu < periodFrom) || (periodTo && point.waktu > periodTo)) return;
        const key = point.latest_observation
          ? 'latest'
          : point.bucket_slot !== undefined
            ? `bucket:${point.bucket_slot}`
            : `point:${point.waktu}`;
        const current = points.get(key);
        if (!current || Number(point.nilai) > Number(current.nilai)
          || (incoming && point.latest_observation && point.waktu > current.waktu)
        ) {
          points.set(key, point);
        }
      };
      (oldMachine.trends?.[metric] || []).forEach(point => addPoint(point, false));
      (machine.trends[metric] || []).forEach(point => addPoint(point, true));
      machine.trends[metric] = [...points.values()]
        .sort((left, right) => String(left.waktu).localeCompare(String(right.waktu)));
    });
    const oldComponentSeries = new Map((oldMachine.component_trends || [])
      .map(series => [String(series.id_komponen), series]));
    const mergedComponentSeries = new Map();
    (machine.component_trends || []).forEach(series => {
      const id = String(series.id_komponen);
      const previous = oldComponentSeries.get(id);
      mergedComponentSeries.set(id, {
        ...series,
        trends: mergeTrendSets(previous?.trends, series.trends)
      });
      oldComponentSeries.delete(id);
    });
    oldComponentSeries.forEach(series => {
      mergedComponentSeries.set(String(series.id_komponen), {
        ...series,
        trends: mergeTrendSets(series.trends, {})
      });
    });
    machine.component_trends = [...mergedComponentSeries.values()];

    machine.period_peaks = {};
    ['suhu_panel', 'suhu_motor', 'getaran', 'perpindahan', 'kelembapan'].forEach(metric => {
      const peak = (machine.trends[metric] || []).reduce((current, point) =>
        !current || Number(point.nilai) > Number(current.nilai) ? point : current, null);
      if (peak) {
        machine.period_peaks[metric] = {
          nilai: peak.nilai,
          peak_component: peak.peak_component,
          waktu: peak.waktu
        };
      }
    });
  });
  return payload;
}

function requestUrl(refreshOnly = false) {
  const url = new URL(endpointRincian);
  const values = {
    gedung: labelGedung($('filter-gedung').value || filterTersimpan?.gedung || ''),
    mesin: $('filter-mesin').value || filterTersimpan?.mesin || '',
    id_komponen: $('filter-komponen').value || filterTersimpan?.id_komponen || '',
    rentang: rentangAktif
  };
  if (rentangAktif === 'custom') {
    values.tanggal_mulai = $('tanggal-mulai').value || filterTersimpan?.tanggal_mulai || '';
    values.tanggal_akhir = $('tanggal-akhir').value || filterTersimpan?.tanggal_akhir || '';
  }
  Object.entries(values).forEach(([key, value]) => {
    if (value) url.searchParams.set(key, value);
  });
  const lastTimestamp = refreshOnly ? timestampCursorRincian() : '';
  const useIncrementalRefresh = refreshOnly && Boolean(lastTimestamp);
  url.searchParams.set('refresh_only', useIncrementalRefresh ? '1' : '0');
  if (useIncrementalRefresh) {
    url.searchParams.set('last_timestamp', lastTimestamp);
  } else {
    url.searchParams.delete('last_timestamp');
  }
  if (parameterURL.get('daftar_alert') === '1') url.searchParams.set('include_alerts', '1');
  return url.toString();
}

function filterExportValues() {
  return {
    gedung: labelGedung($('filter-gedung').value || filterTersimpan?.gedung || ''),
    mesin: $('filter-mesin').value || filterTersimpan?.mesin || '',
    id_komponen: $('filter-komponen').value || filterTersimpan?.id_komponen || ''
  };
}

function filterExportKey(filters = filterExportValues()) {
  return [filters.gedung, filters.mesin, filters.id_komponen].join('\u001f');
}

function exportMaxDate(meta = metadataExport) {
  if (!meta?.max_date) return '';
  return meta.today && meta.today < meta.max_date ? meta.today : meta.max_date;
}

function perbaruiStatusExport() {
  const downloadButton = $('export-download');
  if (!downloadButton) return;
  const filters = filterExportValues();
  const hasMetadata = metadataExport
    && metadataExportFilterKey === filterExportKey(filters)
    && metadataExport.min_date
    && exportMaxDate();
  let valid = Boolean(hasMetadata);
  if (valid && rentangExportTerpilih === 'custom') {
    const start = $('export-start-date').value;
    const end = $('export-end-date').value;
    const maxDate = exportMaxDate();
    valid = Boolean(start && end && start <= end
      && start >= metadataExport.min_date && end <= maxDate);
  }
  downloadButton.disabled = !valid;
}

function terapkanBatasTanggalExport(meta) {
  const start = $('export-start-date');
  const end = $('export-end-date');
  const minDate = meta?.min_date || '';
  const maxDate = exportMaxDate(meta);
  start.min = minDate;
  end.min = minDate;
  start.max = maxDate;
  end.max = maxDate;
  const hasDates = Boolean(minDate && maxDate && minDate <= maxDate);
  start.disabled = !hasDates;
  end.disabled = !hasDates;
  if (hasDates) {
    const defaultStart = new Date(`${maxDate}T00:00:00`);
    defaultStart.setDate(defaultStart.getDate() - 6);
    const sevenDaysAgo = [
      defaultStart.getFullYear(),
      String(defaultStart.getMonth() + 1).padStart(2, '0'),
      String(defaultStart.getDate()).padStart(2, '0')
    ].join('-');
    start.value = sevenDaysAgo < minDate ? minDate : sevenDaysAgo;
    end.value = maxDate;
    $('export-date-range').textContent = `Data tersedia ${minDate} sampai ${maxDate}.`;
  } else {
    start.value = '';
    end.value = '';
    $('export-date-range').textContent = 'Belum ada data pada aset yang dipilih.';
  }
  perbaruiStatusExport();
}

async function muatMetadataExport() {
  const filters = filterExportValues();
  const key = filterExportKey(filters);
  if (metadataExport && metadataExportFilterKey === key) {
    terapkanBatasTanggalExport(metadataExport);
    return;
  }
  metadataExportController?.abort();
  const controller = new AbortController();
  metadataExportController = controller;
  const requestId = ++permintaanMetadataExport;
  metadataExport = null;
  metadataExportFilterKey = '';
  $('export-message').textContent = 'Memeriksa ketersediaan data...';
  $('export-message').className = 'export-message';
  perbaruiStatusExport();

  const url = new URL(endpointExportData);
  url.searchParams.set('format', 'metadata');
  Object.entries(filters).forEach(([name, value]) => {
    if (value) url.searchParams.set(name, value);
  });
  try {
    const response = await fetch(url.toString(), {
      signal: controller.signal,
      cache: 'no-store'
    });
    const payload = await response.json();
    if (!response.ok || payload.ok !== true) {
      throw new Error(payload.error || `HTTP ${response.status}`);
    }
    if (requestId !== permintaanMetadataExport) return;
    metadataExport = payload;
    metadataExportFilterKey = key;
    $('export-message').textContent = '';
    terapkanBatasTanggalExport(payload);
  } catch (error) {
    if (controller.signal.aborted || error?.name === 'AbortError') return;
    if (requestId !== permintaanMetadataExport) return;
    $('export-message').textContent = 'Gagal memeriksa tanggal data yang tersedia.';
    $('export-message').className = 'export-message is-error';
    console.error('Gagal memuat metadata ekspor:', error);
    perbaruiStatusExport();
  } finally {
    if (requestId === permintaanMetadataExport) metadataExportController = null;
  }
}

function pilihRentangExport(range) {
  rentangExportTerpilih = range;
  document.querySelectorAll('[data-export-range]').forEach(button => {
    const selected = button.dataset.exportRange === range;
    button.classList.toggle('is-selected', selected);
    button.setAttribute('aria-pressed', String(selected));
  });
  $('export-custom-dates').hidden = range !== 'custom';
  $('export-message').textContent = '';
  $('export-message').className = 'export-message';
  perbaruiStatusExport();
}

function mulaiDownloadExport() {
  const filters = filterExportValues();
  if (!metadataExport || metadataExportFilterKey !== filterExportKey(filters)) {
    $('export-message').textContent = 'Metadata filter belum siap. Coba kembali sebentar lagi.';
    $('export-message').className = 'export-message is-error';
    return;
  }
  const url = new URL(endpointExportData);
  url.searchParams.set('format', formatExportTerpilih);
  url.searchParams.set('range', rentangExportTerpilih);
  Object.entries(filters).forEach(([name, value]) => {
    if (value) url.searchParams.set(name, value);
  });
  if (rentangExportTerpilih === 'custom') {
    const start = $('export-start-date').value;
    const end = $('export-end-date').value;
    if (!start || !end || start > end
      || start < metadataExport.min_date || end > exportMaxDate()
    ) {
      $('export-message').textContent = 'Pilih tanggal di dalam rentang data yang tersedia.';
      $('export-message').className = 'export-message is-error';
      return;
    }
    url.searchParams.set('tanggal_mulai', start);
    url.searchParams.set('tanggal_akhir', end);
  }
  const link = document.createElement('a');
  link.href = url.toString();
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
  $('export-dialog').close();
}

function simpanFilterRincian() {
  const savedBuilding = filterTersimpan?.gedung || '';
  const savedMachine = filterTersimpan?.mesin || '';
  const savedComponent = filterTersimpan?.id_komponen || '';
  filterTersimpan = {
    gedung: labelGedung($('filter-gedung').value || (!filterOptionsReady ? savedBuilding : '')),
    mesin: $('filter-mesin').value || (!filterOptionsReady ? savedMachine : ''),
    id_komponen: $('filter-komponen').value || (!filterOptionsReady ? savedComponent : ''),
    nama_komponen: '',
    rentang: rentangAktif,
    tanggal_mulai: rentangAktif === 'custom' ? $('tanggal-mulai').value : '',
    tanggal_akhir: rentangAktif === 'custom' ? $('tanggal-akhir').value : ''
  };
  try {
    sessionStorage.setItem(kunciFilterRincian, JSON.stringify(filterTersimpan));
  } catch (error) {
    console.error('Gagal menyimpan filter rincian ke sessionStorage:', error);
  }
}

function bersihkanFilterURL() {
  ['gedung', 'mesin', 'id_komponen', 'komponen', 'rentang', 'tanggal_mulai', 'tanggal_akhir']
    .forEach(key => parameterURL.delete(key));
  const query = parameterURL.toString();
  const nextUrl = `${location.pathname}${query ? `?${query}` : ''}${location.hash}`;
  history.replaceState(history.state, '', nextUrl);
}

function showError(error, timedOut = false) {
  $('rincian-message').textContent = timedOut
    ? 'Pemuatan data melewati batas waktu. Silakan coba lagi.'
    : 'Server gagal memuat data. Silakan coba lagi.';
  $('rincian-message').className = 'rincian-message is-error';
  console.error('Gagal memuat Menu Rincian:', error, API_ERROR_DETAIL);
}

function pertahankanMetadataSensor(payload) {
  if (payload.mode !== 'detail' || !Array.isArray(payload.components) || !dataRincian) return;
  const previous = new Map((dataRincian.components || [])
    .map(component => [String(component.id_komponen), component]));
  payload.components.forEach(component => {
    const oldComponent = previous.get(String(component.id_komponen));
    if (!oldComponent) return;
    const sensors = new Map((oldComponent.sensors || []).map(sensor => [sensor.key, sensor]));
    (component.sensors || []).forEach(sensor => sensors.set(sensor.key, sensor));
    component.sensors = [...sensors.values()];
    component.thresholds = { ...oldComponent.thresholds, ...component.thresholds };
  });
}

async function loadRincian({ silent = false } = {}) {
  silent = silent && Boolean(dataRincian) && Boolean(timestampCursorRincian());
  const requestId = ++permintaanAktif;
  abortControllerRincian?.abort();
  const controller = new AbortController();
  abortControllerRincian = controller;
  permintaanRincianBerjalan = true;
  permintaanRincianSilent = silent;
  let requestTimedOut = false;
  const timeoutPermintaanRincianMs = rentangAktif === '1jam'
    ? timeoutPermintaanRincianJamPendekMs
    : timeoutPermintaanRincianPanjangMs;
  const timeoutId = window.setTimeout(() => {
    requestTimedOut = true;
    controller.abort();
  }, timeoutPermintaanRincianMs);
  if (!silent) {
    halamanAlert = 1;
    updateFilterIndicators();
    renderHaiwellAccess(null);
    $('rincian-message').textContent = rentangAktif === '1jam'
      ? 'Memuat data...'
      : 'Memuat data rentang panjang, mohon tunggu...';
    $('rincian-message').className = 'rincian-message is-loading';
    $('trend-tooltip').hidden = true;
    $('view-all').setAttribute('aria-busy', 'true');
    $('view-one').setAttribute('aria-busy', 'true');
    alertListView.setAttribute('aria-busy', 'true');
  }
  try {
    const url = requestUrl(silent);
    const requestedComponent = new URL(url).searchParams.get('id_komponen');
    const hasComponentName = Boolean(filterTersimpan?.nama_komponen || parameterURL.get('komponen'));
    await new Promise(resolve => requestAnimationFrame(resolve));
    if (requestId !== permintaanAktif) return;
    if (!silent) {
      $('view-all').replaceChildren();
      $('view-one').replaceChildren();
      alertListView.replaceChildren();
    }
    const payload = await mintaJson(url, { signal: controller.signal });
    if (!payload.ok || !Array.isArray(payload.machines) || !Array.isArray(payload.components)) {
      throw new Error(payload.err || 'Struktur respons API Menu Rincian tidak valid');
    }
    payload.components = payload.components.filter(component => component.ada_data_sensor === true);
    if (payload.mode === 'overview') {
      payload.machines = payload.machines.filter(machine =>
        Array.isArray(machine.komponen)
        && machine.komponen.some(component => component.ada_data_sensor === true));
    }
    if (payload.filters && Array.isArray(payload.filters.komponen)) {
      const componentIds = new Set(payload.components.map(component => String(component.id_komponen)));
      payload.filters.komponen = payload.filters.komponen.filter(component =>
        componentIds.has(String(component.id_komponen)));
    }
    if (requestId !== permintaanAktif) return;
    if (!silent) {
      syncFilters(payload);
      if (koreksiFilterTersimpan()) {
        loadRincian();
        return;
      }
      if (!requestedComponent && hasComponentName && $('filter-komponen').value) {
        simpanFilterRincian();
        loadRincian();
        return;
      }
      simpanFilterRincian();
      void muatMetadataExport();
    }
    if (silent) {
      pertahankanMetadataSensor(payload);
      payload.haiwell_ip ??= dataRincian?.haiwell_ip ?? null;
      gabungkanRefreshRincian(payload);
    }
    dataRincian = payload;
    renderHaiwellAccess(dataRincian.haiwell_ip);
    const detailMode = Boolean($('filter-mesin').value);
    const alertListMode = parameterURL.get('daftar_alert') === '1';
    $('view-all').hidden = detailMode || alertListMode;
    $('view-one').hidden = !detailMode || alertListMode;
    alertListView.hidden = !alertListMode;
    const filterDescription = $('filter-description');
    if (filterDescription) {
      filterDescription.textContent = alertListMode
        ? 'Filter daftar alert berdasarkan aset dan periode'
        : 'Pilih aset dan periode untuk membandingkan kondisi';
    }
    $('periode').textContent = `Diperbarui ${waktu(payload.updated_at)}`;

    // Judul dinamis: hindari " - " menggantung saat gedung kosong.
    const gedungLabel = $('filter-gedung').value || payload.filters.gedung_terpilih || '';
    $('judul-rincian').textContent = alertListMode
      ? 'Daftar Alert Periode'
      : detailMode && $('filter-mesin').value
        ? `Rincian Mesin — ${$('filter-mesin').value}`
        : gedungLabel
          ? `Analisis Data Mesin — ${gedungLabel}`
          : 'Analisis Data Mesin';
    document.title = alertListMode
      ? 'Daftar Alert Periode - Predictive Maintenance'
      : 'Analisis Data Mesin - Predictive Maintenance';

    await new Promise(resolve => requestAnimationFrame(resolve));
    if (requestId !== permintaanAktif) return;
    if (alertListMode) {
      alertListView.innerHTML = renderAlertListPage();
    } else if (detailMode) {
      renderMesin();
    } else {
      renderSemua();
    }
    $('rincian-message').textContent = payload.history_sampled
      ? 'Riwayat diringkas per interval agar grafik tetap responsif.'
      : '';
    $('rincian-message').className = payload.history_sampled
      ? 'rincian-message is-success'
      : 'rincian-message';
  } catch (error) {
    if (!requestTimedOut
      && (controller.signal.aborted || (error instanceof Error && error.name === 'AbortError'))
    ) {
      return;
    }
    if (requestId !== permintaanAktif) return;
    if (error instanceof Error && error.message === 'Gedung yang dipilih tidak tersedia'
      && filterTersimpan?.gedung) {
      $('filter-gedung').value = '';
      $('filter-mesin').value = '';
      $('filter-komponen').value = '';
      simpanFilterRincian();
      loadRincian({ silent: Boolean(dataRincian) });
      return;
    }
    const httpFailure = Number(API_ERROR_DETAIL?.status) >= 400;
    const apiFailure = Boolean(API_ERROR_DETAIL);
    if (requestTimedOut || httpFailure || apiFailure) {
      showError(error, requestTimedOut);
      if (!silent) {
        $('view-all').replaceChildren();
        $('view-one').replaceChildren();
        alertListView.replaceChildren();
      }
    } else if (silent && dataRincian) {
      console.warn('Pembaruan otomatis Menu Rincian gagal; data terakhir tetap ditampilkan.', error);
    } else {
      console.error('Pemuatan Menu Rincian gagal tanpa respons HTTP error:', error, API_ERROR_DETAIL);
      $('rincian-message').textContent = '';
      $('rincian-message').className = 'rincian-message';
      $('view-all').replaceChildren();
      $('view-one').replaceChildren();
      alertListView.replaceChildren();
    }
  } finally {
    window.clearTimeout(timeoutId);
    if (requestId === permintaanAktif) {
      abortControllerRincian = null;
      permintaanRincianBerjalan = false;
      permintaanRincianSilent = false;
      $('view-all').removeAttribute('aria-busy');
      $('view-one').removeAttribute('aria-busy');
      alertListView.removeAttribute('aria-busy');
    }
  }
}

function toggleTrendSeries(figure, toggle, solo) {
  const seriesId = toggle.dataset.seriesToggle;
  const visible = toggle.getAttribute('aria-pressed') !== 'true';
  if (solo) {
    figure.querySelectorAll('[data-series-toggle]').forEach(button => {
      const on = button === toggle;
      button.setAttribute('aria-pressed', String(on));
      button.classList.toggle('is-muted', !on);
    });
    figure.querySelectorAll('[data-series-group]').forEach(group => {
      group.style.display = group.dataset.seriesGroup === seriesId ? '' : 'none';
    });
    return;
  }
  toggle.setAttribute('aria-pressed', String(visible));
  toggle.classList.toggle('is-muted', !visible);
  figure.querySelectorAll(`[data-series-group="${seriesId}"]`)
    .forEach(group => { group.style.display = visible ? '' : 'none'; });
}

function bindTrendChartInteractions(root) {
  const tooltip = $('trend-tooltip');
  const activeDrags = new WeakMap();
  root.addEventListener('click', event => {
    const zoomControl = event.target.closest('[data-chart-zoom]');
    if (zoomControl) {
      const svg = zoomControl.closest('.trend-chart').querySelector('.chart');
      const fullStart = Number(svg.dataset.domainStart);
      const fullEnd = Number(svg.dataset.domainEnd);
      const start = Number(svg.dataset.zoomStart || fullStart);
      const end = Number(svg.dataset.zoomEnd || fullEnd);
      const duration = end - start;
      const action = zoomControl.dataset.chartZoom;
      if (action === 'reset') {
        terapkanRentangZoom(svg, fullStart, fullEnd, true);
      } else {
        const fullDuration = fullEnd - fullStart;
        const minimumDuration = Math.min(fullDuration, Math.max(1000, fullDuration / 10000));
        const nextDuration = action === 'in'
          ? Math.max(minimumDuration, duration / 2)
          : Math.min(fullDuration, duration * 2);
        const times = [...svg.querySelectorAll('.trend-point-hit')]
          .filter(point => point.closest('[data-series-group]')?.style.display !== 'none')
          .map(point => Number(point.dataset.timeMs))
          .filter(time => time >= start && time <= end)
          .sort((left, right) => left - right);
        const center = times.length && action === 'in'
          ? times[Math.floor((times.length - 1) / 2)]
          : (start + end) / 2;
        terapkanRentangZoom(svg, center - nextDuration / 2, center + nextDuration / 2);
      }
      return;
    }

    const toggle = event.target.closest('[data-series-toggle]');
    if (!toggle) return;
    toggleTrendSeries(toggle.closest('.trend-figure'), toggle, event.shiftKey);
  });
  root.addEventListener('pointerdown', event => {
    const svg = event.target.closest('.trend-chart .chart');
    if (!svg || (event.pointerType !== 'touch' && event.button !== 0)) return;
    const position = posisiPointerChart(svg, event);
    if (!position) return;
    const left = Number(svg.dataset.plotLeft);
    const right = Number(svg.dataset.plotRight);
    const top = Number(svg.dataset.plotTop);
    const bottom = Number(svg.dataset.plotBottom);
    if (position.x < left || position.x > right || position.y < top || position.y > bottom) return;

    const mode = event.shiftKey ? 'pan' : 'zoom';
    activeDrags.set(svg, {
      pointerId: event.pointerId,
      mode,
      startX: position.x,
      endX: position.x,
      lastX: position.x
    });
    if (mode === 'zoom') {
      const selection = svg.querySelector('.chart-zoom-selection');
      selection.style.display = '';
      selection.setAttribute('x', position.x.toFixed(1));
      selection.setAttribute('width', '0');
      svg.classList.add('is-zoom-selecting');
    } else {
      svg.classList.add('is-panning');
    }
    svg.setPointerCapture(event.pointerId);
    event.preventDefault();
  });
  root.addEventListener('pointermove', event => {
    const svg = event.target.closest('.trend-chart .chart');
    const drag = svg && activeDrags.get(svg);
    if (!drag || drag.pointerId !== event.pointerId) return;
    const position = posisiPointerChart(svg, event);
    if (!position) return;
    if (Math.abs(position.x - drag.startX) > 4) tooltip.hidden = true;
    if (drag.mode === 'pan') {
      const left = Number(svg.dataset.plotLeft);
      const right = Number(svg.dataset.plotRight);
      const start = Number(svg.dataset.zoomStart || svg.dataset.domainStart);
      const end = Number(svg.dataset.zoomEnd || svg.dataset.domainEnd);
      const shift = -(position.x - drag.lastX) / (right - left) * (end - start);
      terapkanRentangZoom(svg, start + shift, end + shift, false, false);
      drag.lastX = position.x;
      return;
    }
    const left = Number(svg.dataset.plotLeft);
    const right = Number(svg.dataset.plotRight);
    drag.endX = Math.max(left, Math.min(right, position.x));
    const selection = svg.querySelector('.chart-zoom-selection');
    selection.setAttribute('x', Math.min(drag.startX, drag.endX).toFixed(1));
    selection.setAttribute('width', Math.abs(drag.endX - drag.startX).toFixed(1));
  });
  const finishZoomDrag = (event, applyZoom) => {
    const svg = event.target.closest('.trend-chart .chart');
    const drag = svg && activeDrags.get(svg);
    if (!drag || drag.pointerId !== event.pointerId) return;
    activeDrags.delete(svg);
    if (drag.mode === 'zoom') {
      svg.querySelector('.chart-zoom-selection').style.display = 'none';
      svg.classList.remove('is-zoom-selecting');
    } else {
      svg.classList.remove('is-panning');
    }
    if (svg.hasPointerCapture(event.pointerId)) svg.releasePointerCapture(event.pointerId);
    if (drag.mode === 'pan') {
      simpanZoomTren();
      return;
    }
    if (!applyZoom || Math.abs(drag.endX - drag.startX) < 12) return;

    const start = Number(svg.dataset.zoomStart || svg.dataset.domainStart);
    const end = Number(svg.dataset.zoomEnd || svg.dataset.domainEnd);
    const left = Number(svg.dataset.plotLeft);
    const right = Number(svg.dataset.plotRight);
    const duration = end - start;
    const firstX = Math.min(drag.startX, drag.endX);
    const lastX = Math.max(drag.startX, drag.endX);
    terapkanRentangZoom(
      svg,
      start + (firstX - left) / (right - left) * duration,
      start + (lastX - left) / (right - left) * duration
    );
  };
  root.addEventListener('pointerup', event => finishZoomDrag(event, true));
  root.addEventListener('pointercancel', event => finishZoomDrag(event, false));
  root.addEventListener('dblclick', event => {
    const svg = event.target.closest('.trend-chart .chart');
    if (!svg) return;
    terapkanRentangZoom(svg, Number(svg.dataset.domainStart), Number(svg.dataset.domainEnd), true);
  });
  root.addEventListener('pointerover', event => {
    const point = event.target.closest('.trend-point-hit');
    if (!point) return;
    const figure = point.closest('.trend-figure');
    const info = metrik[figure.dataset.metric];
    const unit = figure.dataset.unit || info.satuan;
    const details = [
      waktuTooltip(point.dataset.time),
      point.dataset.machine,
      `Rata-rata (AVG): ${angka(point.dataset.average, info.desimal)} ${unit}`,
      `Puncak tertinggi (MAX): ${angka(point.dataset.maximum, info.desimal)} ${unit}`,
      `Terendah (MIN): ${angka(point.dataset.minimum, info.desimal)} ${unit}`,
      `Komponen: ${judulKomponen(point.dataset.component)}`,
      `Kondisi: ${point.dataset.status}`
    ];
    if (point.dataset.warning !== '') {
      details.push(`Ambang warning: ${angka(point.dataset.warning, info.desimal)} ${unit}`);
    }
    if (point.dataset.critical !== '') {
      details.push(`Ambang critical: ${angka(point.dataset.critical, info.desimal)} ${unit}`);
    }
    tooltip.textContent = details.join('\n');
    tooltip.hidden = false;
    tooltip.style.left = `${Math.max(8, Math.min(event.clientX + 14, window.innerWidth - 330))}px`;
    tooltip.style.top = `${Math.max(8, Math.min(event.clientY + 14, window.innerHeight - 130))}px`;
  });
  root.addEventListener('pointerout', event => {
    if (!event.relatedTarget?.closest?.('.trend-point-hit')) tooltip.hidden = true;
  });
}

function bindOverviewInteractions() {
  const overview = $('view-all');
  overview.addEventListener('click', event => {
    const axisToggle = event.target.closest('[data-overview-axis-category]');
    if (axisToggle) {
      toggleSumbuSemuaMesin(
        axisToggle.dataset.overviewAxisCategory,
        axisToggle.dataset.overviewAxis
      );
      return;
    }
    const indicatorToggle = event.target.closest('[data-overview-indicator]');
    if (indicatorToggle) {
      toggleIndikatorSemuaMesin(indicatorToggle.dataset.overviewIndicator);
      return;
    }
    const detailButton = event.target.closest('[data-detail-machine]');
    if (!detailButton || !dataRincian) return;
    const machine = dataRincian.machines[Number(detailButton.dataset.detailMachine)];
    if (!machine) return;
    $('filter-gedung').value = machine.gedung;
    $('filter-mesin').value = machine.nama;
    $('filter-komponen').value = '';
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  });
  bindTrendChartInteractions(overview);
  bindTrendChartInteractions($('view-one'));
  window.addEventListener('scroll', () => { $('trend-tooltip').hidden = true; }, { passive: true });
}

function initializeRincian() {
  if (rentangTersedia.includes(parameterURL.get('rentang'))
    || parameterURL.has('tanggal_mulai')
  ) {
    try {
      sessionStorage.setItem(kunciRentangDipilihRincian, '1');
    } catch (error) {
      console.error('Gagal menyimpan pilihan rentang rincian:', error);
    }
  }
  bersihkanFilterURL();
  terapkanFilterTersimpan();

  if (parameterURL.get('kembali') === 'dashboard') {
    setTimeout(() => location.replace('dashboard.html'), 30000);
  }
  const alertMode = parameterURL.get('alert') === '1';
  $('mini-dashboard').hidden = !alertMode;
  document.body.classList.toggle('has-alert-dashboard', alertMode);
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    filterTersimpan = bacaFilterRincian();
    filterOptionsReady = false;
    terapkanFilterTersimpan();
    resetStateFilterRincian();
    loadRincian();
  });
  $('mini-dashboard-close').addEventListener('click', () => {
    $('mini-dashboard').hidden = true;
    document.body.classList.remove('has-alert-dashboard');
  });
  $('export-open').addEventListener('click', () => {
    formatExportTerpilih = '';
    $('export-format-step').hidden = false;
    $('export-range-step').hidden = true;
    $('export-message').textContent = '';
    $('export-message').className = 'export-message';
    $('export-dialog').showModal();
    void muatMetadataExport();
  });
  $('export-close').addEventListener('click', () => $('export-dialog').close());
  document.querySelectorAll('[data-export-format]').forEach(button => {
    button.addEventListener('click', () => {
      formatExportTerpilih = button.dataset.exportFormat;
      $('export-format-step').hidden = true;
      $('export-range-step').hidden = false;
      pilihRentangExport('7hari');
      void muatMetadataExport();
    });
  });
  document.querySelectorAll('[data-export-range]').forEach(button => {
    button.addEventListener('click', () => pilihRentangExport(button.dataset.exportRange));
  });
  $('export-back').addEventListener('click', () => {
    formatExportTerpilih = '';
    $('export-range-step').hidden = true;
    $('export-format-step').hidden = false;
  });
  ['export-start-date', 'export-end-date'].forEach(id => {
    $(id).addEventListener('change', () => {
      $('export-message').textContent = '';
      $('export-message').className = 'export-message';
      perbaruiStatusExport();
    });
  });
  $('export-download').addEventListener('click', mulaiDownloadExport);
  $('filter-gedung').addEventListener('change', () => {
    $('filter-mesin').value = '';
    $('filter-komponen').value = '';
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  });
  $('filter-mesin').addEventListener('change', () => {
    $('filter-komponen').value = '';
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  });
  $('filter-komponen').addEventListener('change', () => {
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  });
  document.querySelectorAll('[data-range]').forEach(button => button.addEventListener('click', () => {
    rentangAktif = button.dataset.range;
    try {
      sessionStorage.setItem(kunciRentangDipilihRincian, '1');
    } catch (error) {
      console.error('Gagal menyimpan pilihan rentang rincian:', error);
    }
    activeRangeDates(rentangAktif);
    $('date-picker').open = false;
    setActiveRange(rentangAktif);
    updateFilterIndicators();
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  }));
  $('date-picker').addEventListener('toggle', () => {
    if (!$('date-picker').open) return;
    rentangAktif = 'custom';
    setActiveRange(rentangAktif);
    updateFilterIndicators();
    if (!$('tanggal-mulai').value || !$('tanggal-akhir').value) activeRangeDates('7hari');
  });
  ['tanggal-mulai', 'tanggal-akhir'].forEach(id =>
    $(id).addEventListener('input', () => updateFilterIndicators()));
  $('terapkan-tanggal').addEventListener('click', () => {
    if (!$('tanggal-mulai').value || !$('tanggal-akhir').value) {
      $('tanggal-mulai').setCustomValidity('Pilih tanggal mulai dan akhir.');
      $('tanggal-mulai').reportValidity();
      $('tanggal-mulai').setCustomValidity('');
      return;
    }
    if ($('tanggal-mulai').value > $('tanggal-akhir').value) {
      $('tanggal-akhir').setCustomValidity('Tanggal akhir harus sama atau setelah tanggal mulai.');
      $('tanggal-akhir').reportValidity();
      $('tanggal-akhir').setCustomValidity('');
      return;
    }
    $('date-picker').open = false;
    try {
      sessionStorage.setItem(kunciRentangDipilihRincian, '1');
    } catch (error) {
      console.error('Gagal menyimpan pilihan rentang rincian:', error);
    }
    simpanFilterRincian();
    resetStateFilterRincian();
    loadRincian();
  });

  // Tutup date picker saat klik di luar.
  document.addEventListener('click', event => {
    const picker = $('date-picker');
    if (picker.open && !picker.contains(event.target)) picker.open = false;
  });

  bindOverviewInteractions();
  bindAlertInteractions($('view-all'));
  bindAlertInteractions($('view-one'));
  bindAlertInteractions(alertListView);
  loadRincian();
  const timerRefreshRincian = window.setInterval(() => {
    if (!document.hidden && !permintaanRincianBerjalan) {
      loadRincian({ silent: true });
    }
  }, intervalPembaruanRincian);
  window.addEventListener('pagehide', event => {
    if (event.persisted) return;
    window.clearInterval(timerRefreshRincian);
    abortControllerRincian?.abort();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      if (permintaanRincianSilent) abortControllerRincian?.abort();
      return;
    }
    if (!document.hidden && !permintaanRincianBerjalan) {
      loadRincian({ silent: true });
    }
  });
}

function terapkanFilterTersimpan() {
  rentangAktif = filterTersimpan?.rentang || '1jam';
  $('filter-gedung').value = filterTersimpan?.gedung || '';
  $('filter-mesin').value = filterTersimpan?.mesin || '';
  $('filter-komponen').value = filterTersimpan?.id_komponen || '';
  if (rentangAktif === 'custom') {
    $('tanggal-mulai').value = filterTersimpan?.tanggal_mulai || '';
    $('tanggal-akhir').value = filterTersimpan?.tanggal_akhir || '';
    $('date-picker').open = true;
  } else {
    $('date-picker').open = false;
    activeRangeDates(rentangAktif);
  }
  setActiveRange(rentangAktif);
  updateFilterIndicators();
}

initializeRincian();
})();