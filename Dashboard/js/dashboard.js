const SLIDE_MS = 10000;  // lama tiap slide
const MAX_KOMP = 6;      // maksimal komponen per slide

/* ---------- Olah data (mesin, komponen, dan ambang batas dari Konfigurasi) ---------- */

const modeMini = new URLSearchParams(location.search).get('mini') === '1';
if (modeMini) document.body.classList.add('is-mini-dashboard');
const KUNCI_FILTER_DASHBOARD = modeMini ? 'filter_dashboard_mini' : 'filter_dashboard';

function bacaFilterDashboard() {
  try {
    return sessionStorage.getItem(KUNCI_FILTER_DASHBOARD) || '';
  } catch (error) {
    console.error('Gagal membaca filter dashboard dari sessionStorage:', error);
    return '';
  }
}

function simpanFilterDashboard(gedung) {
  try {
    sessionStorage.setItem(KUNCI_FILTER_DASHBOARD, gedung);
  } catch (error) {
    console.error('Gagal menyimpan filter dashboard ke sessionStorage:', error);
  }
}

let gedungFilterTersimpan = bacaFilterDashboard();

let konf = { gedung: [] };
let gedungAlertTerpilih = '';
const pilihanGedung = document.getElementById('building-filter');
const wadah = document.getElementById('slides'), pager = document.getElementById('pager');
const area = document.getElementById('area');
let slides = [], posisi = 0, timer;
let slideBerakhirPada = 0;
let sinkronisasiAlertBerjalan = false;
let signatureAlertTerakhir = null;
let refreshDashboardBerjalan = null;
let alertAktifTerakhir = [];
const alertModal = document.getElementById('alert-modal');
const alertPopupDuration = 5 * 60 * 1000;
let antreanAlertBaru = [];
const ALERT_POPUP_STORAGE_KEY = 'pm-alert-popup-seen-v1';
const ALERT_QUEUE_STORAGE_KEY = 'pm-alert-popup-queue-v1';
const MAX_ALERT_POPUP_HISTORY = 500;
const ALERT_POPUP_EVENT_STORAGE_KEY = 'pm-alert-popup-events-v1';
const ALERT_POPUP_COOLDOWN_MS = 60 * 60 * 1000;
let alertPopupTerlihat = new Set();
let alertPopupDalamAntrean = new Set();
let alertPopupEventAt = new Map();
try {
  const events = JSON.parse(sessionStorage.getItem(ALERT_POPUP_EVENT_STORAGE_KEY) || '[]');
  if (Array.isArray(events)) {
    alertPopupEventAt = new Map(events.filter(event =>
      Array.isArray(event) && typeof event[0] === 'string'
      && Number.isFinite(Number(event[1]))
      && Date.now() - Number(event[1]) < ALERT_POPUP_COOLDOWN_MS
    ));
  }
} catch (error) {
  console.error('Gagal membaca cooldown notifikasi alert:', error);
}
try {
  const alertTersimpan = JSON.parse(sessionStorage.getItem(ALERT_POPUP_STORAGE_KEY) || '[]');
  if (Array.isArray(alertTersimpan)) alertPopupTerlihat = new Set(alertTersimpan.map(String));
} catch (error) {
  console.error('Gagal membaca riwayat notifikasi alert:', error);
}
try {
  const antreanTersimpan = JSON.parse(sessionStorage.getItem(ALERT_QUEUE_STORAGE_KEY) || '[]');
  if (Array.isArray(antreanTersimpan)) {
    antreanAlertBaru = antreanTersimpan.filter(alert =>
      alert && alert.id_alert && !alertPopupTerlihat.has(kunciPopupAlert(alert))
    );
    alertPopupDalamAntrean = new Set(antreanAlertBaru.map(kunciPopupAlert));
  }
} catch (error) {
  console.error('Gagal membaca antrean notifikasi alert:', error);
}
alertPopupDalamAntrean.forEach(kunci => alertPopupTerlihat.add(kunci));
let timerAlertPopup;
let timerHitungMundur;

function urlDetailAlert(idAlert) {
  return `alert.html?id=${encodeURIComponent(idAlert)}&v=20261207-1`;
}

function kunciPopupAlert(alert) {
  return `${alert.id_alert}:${String(alert.status_terakhir || 'warning').toLowerCase()}`;
}

function namaMesinTampilan(nama) {
  return String(nama ?? '').toLocaleUpperCase('id-ID');
}

function namaKomponenTampilan(nama) {
  return String(nama ?? '')
    .toLocaleLowerCase('id-ID')
    .replace(/(^|[\s_-])([^\s_-])/gu, (_, pemisah, huruf) => pemisah + huruf.toLocaleUpperCase('id-ID'));
}

function statusPenangananClass(status) {
  if (status === 'Sedang Ditangani') return 'is-in-progress';
  if (status === 'Telah Ditangani') return 'is-completed';
  return 'is-pending';
}

function normalisasiStatusPenanganan(status) {
  const nilai = String(status ?? '')
    .trim()
    .toLocaleLowerCase('id-ID')
    .replace(/[\s_-]+/g, '');
  if (nilai === 'sedangditangani') return 'Sedang Ditangani';
  if (nilai === 'telahditangani') return 'Telah Ditangani';
  return 'Belum Ditangani';
}

function tampilkanAlertPopup(alert) {
  if (!alertModal || !alert.id_alert) return;
  const alertKey = kunciPopupAlert(alert);
  alertPopupDalamAntrean.delete(alertKey);
  alertPopupTerlihat.add(alertKey);
  try {
    const riwayat = [...alertPopupTerlihat].slice(-MAX_ALERT_POPUP_HISTORY);
    alertPopupTerlihat = new Set(riwayat);
    sessionStorage.setItem(ALERT_POPUP_STORAGE_KEY, JSON.stringify(riwayat));
  } catch (error) {
    console.error('Gagal menyimpan riwayat notifikasi alert:', error);
  }
  const definisiIndikator = INDIKATOR[alert.indikator] || INDIKATOR.getaran;
  const indikator = definisiIndikator.nama;
  const satuan = definisiIndikator.satuan;
  const nilai = alert.nilai == null
    ? 'Belum tersedia'
    : `${Number(alert.nilai).toFixed(definisiIndikator.desimal)} ${satuan}`;
  const status = alert.status_terakhir === 'critical' ? 'CRITICAL' : 'WARNING';
  document.getElementById('alert-modal-title').textContent = `${status}: ${indikator}`;
  document.getElementById('alert-modal-machine').innerHTML =
    `<strong>Mesin:</strong> ${escapeHtml(namaMesinTampilan(alert.nama_mesin))} · <strong>Gedung:</strong> ${escapeHtml(alert.gedung)}`;
  document.getElementById('alert-modal-component').innerHTML =
    `<strong>Komponen:</strong> ${escapeHtml(namaKomponenTampilan(alert.nama_komponen))} · <strong>ID:</strong> ${escapeHtml(alert.id_komponen)}`;
  document.getElementById('alert-modal-reading').innerHTML =
    `<strong>Parameter:</strong> ${indikator} ${nilai} · status ${status.toLowerCase()}`;
  document.getElementById('alert-modal-time').innerHTML =
    `<strong>Waktu kejadian:</strong> ${escapeHtml(alert.waktu_mulai || '-')}`;
  document.getElementById('alert-open-detail').href = urlDetailAlert(alert.id_alert);

  const countdown = document.getElementById('alert-modal-countdown');
  let tutupPada = Date.now() + alertPopupDuration;
  const perbaruiHitungMundur = () => {
    const sisa = Math.max(0, tutupPada - Date.now());
    const menit = Math.floor(sisa / 60000);
    const detik = Math.floor((sisa % 60000) / 1000);
    countdown.textContent = `Notifikasi tertutup otomatis dalam ${String(menit).padStart(2, '0')}:${String(detik).padStart(2, '0')}.`;
  };
  const resetTimer = () => {
    tutupPada = Date.now() + alertPopupDuration;
    clearTimeout(timerAlertPopup);
    timerAlertPopup = setTimeout(() => alertModal.close(), alertPopupDuration);
    perbaruiHitungMundur();
  };
  perbaruiHitungMundur();
  clearInterval(timerHitungMundur);
  clearTimeout(timerAlertPopup);
  timerHitungMundur = setInterval(perbaruiHitungMundur, 1000);
  timerAlertPopup = setTimeout(() => alertModal.close(), alertPopupDuration);
  alertModal.onpointerdown = resetTimer;
  alertModal.onkeydown = resetTimer;
  alertModal.showModal();
}

function tampilkanAntreanAlert() {
  if (modeMini || alertModal.open || !antreanAlertBaru.length) return;
  tampilkanAlertPopup(antreanAlertBaru.shift());
  simpanAntreanAlert();
}

function simpanAntreanAlert() {
  try {
    sessionStorage.setItem(ALERT_QUEUE_STORAGE_KEY, JSON.stringify(antreanAlertBaru));
  } catch (error) {
    console.error('Gagal menyimpan antrean notifikasi alert:', error);
  }
}

function tambahAntreanAlert(alertBaru) {
  if (modeMini || !Array.isArray(alertBaru)) return;
  alertBaru.forEach(alert => {
    const alertKey = kunciPopupAlert(alert);
    if (!alert.id_alert || alertPopupTerlihat.has(alertKey) || alertPopupDalamAntrean.has(alertKey)) return;
    const level = String(alert.status_terakhir || 'warning').toLowerCase();
    const eventKey = `${alert.id_komponen}:${alert.indikator}:${level}`;
    const lastPopupAt = alertPopupEventAt.get(eventKey) || 0;
    if (Date.now() - lastPopupAt < ALERT_POPUP_COOLDOWN_MS) return;
    alertPopupEventAt.set(eventKey, Date.now());
    try {
      const recentEvents = [...alertPopupEventAt.entries()]
        .filter(([, timestamp]) => Date.now() - timestamp < ALERT_POPUP_COOLDOWN_MS);
      alertPopupEventAt = new Map(recentEvents);
      sessionStorage.setItem(ALERT_POPUP_EVENT_STORAGE_KEY, JSON.stringify(recentEvents));
    } catch (error) {
      console.error('Gagal menyimpan cooldown notifikasi alert:', error);
    }
    antreanAlertBaru.push(alert);
    alertPopupDalamAntrean.add(alertKey);
  });
  simpanAntreanAlert();
  tampilkanAntreanAlert();
}

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, karakter => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  })[karakter]);
}

alertModal.addEventListener('close', () => {
  clearTimeout(timerAlertPopup);
  clearInterval(timerHitungMundur);
  alertModal.onpointerdown = null;
  alertModal.onkeydown = null;
  setTimeout(tampilkanAntreanAlert, 0);
});
document.getElementById('alert-dismiss').addEventListener('click', () => alertModal.close());
document.getElementById('alert-modal-close').addEventListener('click', () => alertModal.close());

function dataMesin(gedung, { includeHidden = false } = {}) {
  return semuaMesin(konf)
    .filter(m => (includeHidden || m.tampil !== false) && (!gedung || m.gedung === gedung))
    .map(m => {
      const komponen = m.komponen.map(c => {
        const baca = bacaSensor(m.nama, c.nama, c.id_komponen);
        const nilaiKedaluwarsa = Number(baca.sensor_age_seconds) > 10 * 60;
        const indikatorKedua = baca.ada_sensor_getaran ? 'getaran' : 'kelembapan';
        const indikatorTampil = ['suhu', indikatorKedua];
        const ind = indikatorTampil.filter(k => c.pantau[k]).map(k => {
          const v = nilaiKedaluwarsa || baca[k] == null ? null : baca[k], th = c.ambang[k];
          const parameterStatus = k === 'suhu'
            ? baca.suhu_parameter
            : k === 'getaran'
              ? ['getaran_x', 'getaran_y', 'getaran_z'].reduce((worst, axis) =>
                URUT_STATUS[baca.status_parameter?.[axis] || 'normal'] > URUT_STATUS[worst]
                  ? baca.status_parameter[axis]
                  : worst, 'normal')
              : k;
          const status = nilaiKedaluwarsa
            ? 'normal'
            : (baca.status_parameter?.[parameterStatus] || 'normal');
          return { id_komponen: baca.id_komponen, k, v, th, s: status, mulai: (baca.mulai || {})[k] };
        });
        const indikatorAlert = parameterKomponen(c)
          .map(k => {
            const evaluation = baca.evaluasi_parameter?.[k];
            const currentValue = baca.parameter && baca.parameter[k];
            const v = nilaiKedaluwarsa
              ? null
              : currentValue == null ? (evaluation?.value ?? null) : currentValue;
            const th = c.ambang_parameter[k];
            const punyaAmbang = Array.isArray(th) && th.length === 2 && th.some(Number.isFinite);
            return {
              id_komponen: baca.id_komponen,
              k,
              v,
              th,
              s: nilaiKedaluwarsa || !punyaAmbang ? 'normal' : (baca.status_parameter?.[k] || 'normal'),
              waktu_pengukuran: (baca.waktu_parameter || {})[k] || evaluation?.time
            };
          })
          .filter(i => i.v != null && Array.isArray(i.th) && i.th.some(Number.isFinite));
        const statusSistem = String(baca.status || '').toUpperCase();
        const nyala = ![
          'STANDBY', 'MACHINE_ERROR', 'HAIWELL_OFFLINE',
          'SENSOR_OFFLINE', 'SENSOR_ERROR', 'OFFLINE'
        ].includes(statusSistem)
          && (baca.nyala === true || Number(baca.nyala) === 1);
        const ambangParameter = c.ambang_parameter || {};
        const alertAktif = baca.alert_aktif_id != null;
        const statusSensor = terburuk([
          ...ind.map(i => i.s),
          ...indikatorAlert.map(i => i.s)
        ]);
        const statusTiket = String(baca.status_alert_aktif || '').toLowerCase() === 'critical'
          ? 'critical'
          : 'warning';
        const sensorAge = baca.sensor_age_seconds == null ? null : Number(baca.sensor_age_seconds);
        const statusSistemOffline = [
          'HAIWELL_OFFLINE', 'MACHINE_ERROR', 'STANDBY',
          'SENSOR_OFFLINE', 'SENSOR_ERROR', 'OFFLINE'
        ].includes(statusSistem);
        const statusDashboard = ['alert', 'normal', 'offline'].includes(baca.status_dashboard)
          ? baca.status_dashboard
          : alertAktif
            ? 'alert'
            : (!baca.ada_data_sensor || sensorAge == null || !Number.isFinite(sensorAge)
              || sensorAge > 10 * 60 || statusSistemOffline ? 'offline' : 'normal');
        const komponen = {
          id_komponen: baca.id_komponen,
          nama: c.nama,
          statusSistem,
          deskripsiSistem: baca.deskripsi || '',
          lastSeen: baca.last_seen || null,
          lastSeenAgeSeconds: baca.last_seen_age_seconds,
          ipLan: baca.ip_lan || null,
          ipWifi: baca.ip_wifi || null,
          ada_sensor_getaran: Boolean(baca.ada_sensor_getaran),
          bentuk: baca.bentuk,
          ambang: c.ambang || { getaran: [null, null] },
          deret_getaran_sumbu: {
            x: Array.isArray(baca.deret_getaran_x) ? baca.deret_getaran_x : [],
            y: Array.isArray(baca.deret_getaran_y) ? baca.deret_getaran_y : [],
            z: Array.isArray(baca.deret_getaran_z) ? baca.deret_getaran_z : []
          },
          ambang_getaran_sumbu: {
            x: ambangParameter.getaran_x || [null, null],
            y: ambangParameter.getaran_y || [null, null],
            z: ambangParameter.getaran_z || [null, null]
          },
          ind,
          indikatorAlert,
          nyala,
          alert_aktif: alertAktif,
          ada_data_sensor: baca.ada_data_sensor === true,
          status_dashboard: statusDashboard,
          kelas_status_dashboard: statusDashboard === 'alert'
            ? statusTiket
            : statusDashboard,
          terakhir_aktif: baca.terakhir_aktif,
          s: alertAktif ? terburuk([statusSensor, statusTiket]) : statusSensor
        };
        komponen.prioritas = alertAktif ? -1 : nyala ? (komponen.s === 'normal' ? 1 : 0) : 2;
        return komponen;
      });
      komponen.sort((a, b) => a.prioritas - b.prioritas || Number(a.id_komponen) - Number(b.id_komponen));
      const komponenBerstatus = komponen.filter(c => c.nyala || c.alert_aktif);
      return {
        nama: m.nama,
        gedung: m.gedung,
        nyala: komponen.some(c => c.nyala) ? 1 : 0,
        komponen_nyala: komponen.filter(c => c.nyala).length,
        komponen_alert_aktif: komponen.filter(c => c.alert_aktif).length,
        komponen,
        s: komponenBerstatus.length
          ? terburuk(komponenBerstatus.map(c => c.s))
          : 'offline'
      };
    });
}

function kumpulkanAlert(data) {
  const alerts = [];
  const parameterAlert = new Set([
    'suhu_panel', 'suhu_motor',
    'getaran_x', 'getaran_y', 'getaran_z',
    'perpindahan_x', 'perpindahan_y', 'perpindahan_z'
  ]);
  data.forEach(m => m.komponen.forEach(c =>
    c.nyala
    && ['NORMAL', 'WARNING', 'CRITICAL'].includes(c.statusSistem)
    && c.indikatorAlert.forEach(i => {
    if (!parameterAlert.has(i.k)) return;
    if (i.id_komponen && i.v != null && i.s !== 'normal') {
      alerts.push({
        id_komponen: i.id_komponen,
        gedung: m.gedung,
        mesin: m.nama,
        komponen: c.nama,
        indikator: i.k,
        status: i.s,
        nilai: i.v,
        waktu_pengukuran: i.waktu_pengukuran
      });
    }
  })));
  return alerts;
}

/* ---------- Grafik mini 1 jam ---------- */

function bentukMini(k, bentuk) {
  if (bentuk === 'climb') return k === 'suhu' ? 'lonjakan' : 'naik';
  return bentuk === 'bump' && k === 'getaran' ? 'naik' : 'datar';
}

function grafik(sekarang, k, th, bentuk, seed, kelas) {
  const I = INDIKATOR[k], n = 7;
  const y = v => Math.max(1, Math.min(39, 38 - (v - I.min) / (I.maks - I.min) * 36)).toFixed(1);
  const ambang = Array.isArray(th) ? th : [];

  const mInfo = DATA_CONTOH.flatMap(m => m.komponen.map(c => ({ key: m.nama + c.nama + k, c })));
  const found = mInfo.find(x => x.key === seed);
  const dbSeries = found
    ? ({ suhu: found.c.deret_suhu, getaran: found.c.deret_getaran, kelembapan: found.c.deret_kelembapan })[k]
    : null;

  let nilaiTitik;
  if (Array.isArray(dbSeries) && dbSeries.length >= 2) {
    nilaiTitik = dbSeries.slice(-n).filter(Number.isFinite);
  } else {
    nilaiTitik = Number.isFinite(sekarang) ? Array(n).fill(sekarang) : [];
  }

  const titik = nilaiTitik
    .map((v, i) => `${(i * 100 / Math.max(1, nilaiTitik.length - 1)).toFixed(1)},${y(v)}`)
    .join(' ');

  const ambangGrafik = [
    Number.isFinite(ambang[0]) ? `<line class="th-warn" x1="0" x2="100" y1="${y(ambang[0])}" y2="${y(ambang[0])}"></line>` : '',
    Number.isFinite(ambang[1]) ? `<line class="th-crit" x1="0" x2="100" y1="${y(ambang[1])}" y2="${y(ambang[1])}"></line>` : ''
  ].join('');
  return `<svg class="trend ${kelas}" viewBox="0 0 100 40" preserveAspectRatio="none" role="img" aria-label="Tren ${I.nama.toLowerCase()}${ambang.length ? `, ambang ${ambang.join(' dan ')} ${I.satuan}` : ''}">` +
    `${ambangGrafik}<polyline points="${titik}"></polyline></svg>`;
}

function grafikGetaranMulti(komponen) {
  const axes = [
    { key: 'x', color: '#2563eb', label: 'X' },
    { key: 'y', color: '#dc2626', label: 'Y' },
    { key: 'z', color: '#059669', label: 'Z' }
  ];
  const deretSumbu = komponen.deret_getaran_sumbu || {};
  const ambangGetaran = komponen.ambang?.getaran;
  const thresholds = Array.isArray(ambangGetaran) ? ambangGetaran : [];
  const valuesByAxis = axis => Array.isArray(deretSumbu[axis.key]) ? deretSumbu[axis.key] : [];
  const samples = axes.flatMap(axis => valuesByAxis(axis))
    .filter(Number.isFinite);
  const domain = [...samples, ...thresholds.filter(Number.isFinite)];
  let min = domain.length ? Math.min(...domain) : 0;
  let max = domain.length ? Math.max(...domain) : 1;
  const padding = Math.max(0.1, (max - min) * 0.1);
  min -= padding;
  max += padding;
  const y = value => 36 - ((value - min) / (max - min)) * 32;
  const maxPoints = Math.max(1, ...axes.map(axis => valuesByAxis(axis).length));
  const path = values => {
    let active = false;
    return values.map((value, index) => {
      if (!Number.isFinite(value)) {
        active = false;
        return '';
      }
      const x = (index * 100) / Math.max(1, maxPoints - 1);
      const segment = `${active ? 'L' : 'M'}${x.toFixed(1)},${y(value).toFixed(1)}`;
      active = true;
      return segment;
    }).join(' ');
  };
  const thresholdLines = thresholds.map((value, index) =>
    Number.isFinite(value)
      ? `<line class="${index === 0 ? 'th-warn' : 'th-crit'}" x1="0" x2="100" y1="${y(value).toFixed(1)}" y2="${y(value).toFixed(1)}"></line>`
      : ''
  ).join('');
  const lines = axes.map(axis =>
    `<path class="axis-${axis.key}" d="${path(valuesByAxis(axis))}"></path>`
  ).join('');
  const legend = axes.map(axis =>
    `<span><i class="axis-${axis.key}"></i>${axis.label}</span>`
  ).join('');
  return `<div class="vibration-mini"><svg class="trend vibration-trend" viewBox="0 0 100 40" preserveAspectRatio="none" role="img" aria-label="Tren getaran sumbu X, Y, dan Z">${thresholdLines}${lines}</svg><div class="vibration-legend">${legend}</div></div>`;
}

const daya = on => on ? '<span class="power is-on"><i></i>Menyala</span>' : '<span class="power is-off"><i></i>Mati</span>';

function kolom(m, c, k) {
  const i = c.ind.find(x => x.k === k), I = INDIKATOR[k];
  if (!i || i.v == null) {
    const trend = k === 'getaran' && c.ada_sensor_getaran ? grafikGetaranMulti(c) : '';
    return `<div class="ind none"><span>${I.nama}</span><strong>-</strong><small></small>${trend}</div>`;
  }
  const grafikSensor = k === 'getaran' && c.ada_sensor_getaran
    ? grafikGetaranMulti(c)
    : grafik(i.v, k, i.th, bentukMini(k, c.bentuk), m.nama + c.nama + k, 'is-' + i.s);
  return `<div class="ind"><span>${I.nama}</span><strong class="v-${i.s}">${i.v.toFixed(I.desimal)}</strong><small>${I.satuan}</small>` +
    grafikSensor + '</div>';
}

function labelStatusUtama(c) {
  return c.status_dashboard === 'alert'
    ? 'Alert'
    : c.status_dashboard === 'offline' ? 'Offline' : 'Normal';
}

function kelasStatusUtama(c) {
  return c.kelas_status_dashboard || c.status_dashboard;
}

const kartu = (m, c) => {
  const totalKomponen = m.komponen.length;
  const mati = totalKomponen - m.komponen_nyala;
  const alertAktif = m.komponen_alert_aktif || 0;
  const statusTerakhir = c.nyala
    ? daya(true)
    : `${daya(false)}<small class="last-seen">${c.terakhir_aktif ? `Terakhir aktif: ${c.terakhir_aktif}` : 'Belum ada data sensor'}</small>`;
  const labelStatus = labelStatusUtama(c);
  const kelasStatus = kelasStatusUtama(c);
  const indikatorKedua = c.ada_sensor_getaran ? 'getaran' : 'kelembapan';
  const destination = new URLSearchParams({ gedung: m.gedung, mesin: m.nama });
  return `<a class="mc is-${c.s}${c.nyala ? '' : ' is-off'}" href="rincian.html?${escapeHtml(destination.toString())}" aria-label="Lihat rincian ${escapeHtml(m.nama)} di ${escapeHtml(m.gedung)}">` +
    `<div class="mc-head"><div><strong>${escapeHtml(namaMesinTampilan(m.nama))}</strong><small>${escapeHtml(namaKomponenTampilan(c.nama))}</small></div><span class="status-badge is-${kelasStatus}" title="${escapeHtml(c.deskripsiSistem || c.statusSistem)}">${labelStatus}</span></div>` +
    `<div class="component-summary"><strong>${m.komponen_nyala}/${totalKomponen} Komponen Menyala</strong>${mati ? `<span class="component-off-count">${mati} Mati</span>` : ''}${alertAktif ? `<span class="component-alert-count">${alertAktif} Alert aktif</span>` : ''}</div>` +
    `${statusTerakhir}<div class="inds">${kolom(m, c, indikatorKedua)}${kolom(m, c, 'suhu')}</div></a>`;
};

function tampilkan(i, mulaiSiklusBaru = true, sinkronkanProgress = mulaiSiklusBaru) {
  if (!slides.length) {
    clearTimeout(timer);
    slideBerakhirPada = 0;
    return;
  }

  posisi = ((i % slides.length) + slides.length) % slides.length;
  if (slides.length > 1) {
    if (mulaiSiklusBaru || !slideBerakhirPada) {
      slideBerakhirPada = Date.now() + SLIDE_MS;
    }
  } else {
    slideBerakhirPada = 0;
  }

  slides.forEach((s, j) => s.classList.toggle('is-active', j === posisi));
  pager.querySelectorAll('button').forEach((b, j) => b.classList.toggle('is-active', j === posisi));
  const pg = document.getElementById('pg'); if (pg) pg.textContent = `${posisi + 1} / ${slides.length}`;
  const progressBar = area.querySelector('.slide-progress-bar');
  if (progressBar && slides.length > 1 && sinkronkanProgress) {
    const elapsed = Math.max(0, Math.min(SLIDE_MS, SLIDE_MS - (slideBerakhirPada - Date.now())));
    progressBar.style.animationDelay = `-${elapsed}ms`;
    progressBar.style.animation = 'none';
    void progressBar.offsetWidth;
    progressBar.style.animation = '';
  }
  clearTimeout(timer);
  if (slides.length > 1) {
    const waktuTersisa = Math.max(0, slideBerakhirPada - Date.now());
    timer = setTimeout(() => tampilkan(posisi + 1), waktuTersisa);
  }
}

function renderDashboard(gedung) {
  const sekarang = Date.now();
  const slideBerakhirSebelumnya = slideBerakhirPada;
  clearTimeout(timer);
  area.style.setProperty('--slide-duration', `${SLIDE_MS}ms`);
  const data = dataMesin(gedung);
  const dataRingkasan = dataMesin(gedung, { includeHidden: true });

  // Satu alert aktif dicatat untuk setiap komponen dan indikator.
  const semuaAlert = kumpulkanAlert(data).map(a => ({
    gedung: a.gedung,
    mesin: a.mesin,
    komponen: a.komponen,
    id_komponen: a.id_komponen,
    k: a.indikator,
    s: a.status,
    v: a.nilai,
    mulai: (bacaSensor(a.mesin, a.komponen, a.id_komponen).mulai || {})[a.indikator]
  }));
  semuaAlert.sort((a, b) => URUT_STATUS[b.s] - URUT_STATUS[a.s]);
  const alerts = semuaAlert;

  const komponenBerdata = dataRingkasan.flatMap(m => m.komponen)
    .filter(komponen => komponen.ada_data_sensor);
  const jmlKomp = komponenBerdata.length;
  const jmlSensor = komponenBerdata.reduce((jumlah, komponen) => jumlah + komponen.ind.length, 0);
  const hitung = s => data.filter(m => m.s === s).length;
  const komponenNormal = komponenBerdata
    .filter(komponen => komponen.status_dashboard === 'normal').length;
  const komponenAlertAktif = dataRingkasan.flatMap(m => m.komponen)
    .filter(komponen => komponen.alert_aktif).length;
  document.getElementById('kpi').innerHTML = [
    ['Total mesin', dataRingkasan.length, '', `${jmlKomp} komponen berdata · ${jmlSensor} sensor`],
    ['Komponen Normal', komponenNormal, 'is-normal', `${komponenNormal} dari ${jmlKomp} komponen berdata`],
    ['Warning', hitung('warning'), 'is-warning', 'Mesin dengan status warning'],
    ['Critical', hitung('critical'), 'is-critical', 'Mesin dengan status critical'],
    ['Alert aktif', komponenAlertAktif, '', 'Komponen dengan tiket belum/sedang ditangani'],
  ].map(([a, b, c, s]) => `<article class="kpi-card ${c}"><span>${a}</span><strong>${b}</strong>${s ? `<small>${s}</small>` : ''}</article>`).join('');

  /* ---------- Maksimal enam komponen pada setiap slide ---------- */

  const komponenTampil = data
    .flatMap(m => m.komponen.map(c => ({ mesin: m, komponen: c })))
    .sort((a, b) =>
      a.komponen.prioritas - b.komponen.prioritas
      || a.mesin.nama.localeCompare(b.mesin.nama, 'id')
      || Number(a.komponen.id_komponen) - Number(b.komponen.id_komponen)
    );
  const halaman = [];
  for (let i = 0; i < komponenTampil.length; i += MAX_KOMP) {
    halaman.push(komponenTampil.slice(i, i + MAX_KOMP));
  }

  wadah.innerHTML = halaman.length
    ? halaman.map(p => `<div class="slide">${p.map(({ mesin, komponen }) => kartu(mesin, komponen)).join('')}</div>`).join('')
    : '<p class="updated-at">Tidak ada mesin yang ditampilkan. Atur di menu Konfigurasi.</p>';
  slides = [...wadah.children].filter(e => e.classList.contains('slide'));
  area.classList.toggle('has-multiple-slides', slides.length > 1);
  pager.innerHTML = slides.length > 1
    ? slides.map((_, i) => `<button type="button" aria-label="Slide ${i + 1}"></button>`).join('') + '<span id="pg"></span>'
    : '';
  pager.querySelectorAll('button').forEach((b, i) => b.onclick = () => tampilkan(i));
  if (posisi >= slides.length) posisi = 0;
  if (!slides.length) {
    tampilkan(0);
  } else if (slides.length > 1 && slideBerakhirSebelumnya) {
    let siklusTerlewat = false;
    if (sekarang >= slideBerakhirSebelumnya) {
      const jumlahSiklusTerlewat = Math.floor((sekarang - slideBerakhirSebelumnya) / SLIDE_MS) + 1;
      posisi = (posisi + jumlahSiklusTerlewat) % slides.length;
      slideBerakhirPada = slideBerakhirSebelumnya + jumlahSiklusTerlewat * SLIDE_MS;
      siklusTerlewat = true;
    }
    tampilkan(posisi, false, siklusTerlewat);
  } else if (slides.length) {
    tampilkan(posisi);
  }
}

function renderAlertAktif(alerts) {
  const daftar = document.getElementById('alerts');
  const alertUnik = new Map();
  alerts.forEach(alert => {
    if (alert.id_alert != null) alertUnik.set(String(alert.id_alert), alert);
  });
  const alertsUnik = [...alertUnik.values()];
  const terpilih = gedungAlertTerpilih
    ? alertsUnik.filter(alert => namaGedungTampilan(alert.gedung) === namaGedungTampilan(gedungAlertTerpilih))
    : alertsUnik;
  document.getElementById('alert-count').textContent = `${terpilih.length} aktif`;
  const alertKpi = document.querySelector('#kpi .kpi-card:last-child');
  if (alertKpi) {
    alertKpi.querySelector('strong').textContent = String(terpilih.length);
  }
  document.getElementById('alert-summary').textContent = gedungAlertTerpilih
    ? `Alert sensor aktif di ${gedungAlertTerpilih}. Nilai, ambang, dan waktu ditampilkan di bawah.`
    : 'Alert sensor aktif dari semua gedung. Nilai, ambang, dan waktu ditampilkan di bawah.';
  daftar.replaceChildren();

  if (!terpilih.length) {
    const kosong = document.createElement('p');
    kosong.className = 'updated-at';
    kosong.textContent = gedungAlertTerpilih
      ? `Tidak ada alert aktif di ${gedungAlertTerpilih}.`
      : 'Tidak ada alert aktif di semua gedung.';
    daftar.append(kosong);
    return;
  }

  terpilih.forEach(alert => {
    const item = document.createElement('a');
    item.className = `alert-item alert-card is-${alert.status}`;
    item.href = urlDetailAlert(alert.id_alert);

    const topline = document.createElement('div');
    topline.className = 'alert-topline';
    const judul = document.createElement('strong');
    judul.textContent = `${namaMesinTampilan(alert.nama_mesin)} · ${namaKomponenTampilan(alert.nama_komponen)}`;

    const badges = document.createElement('div');
    badges.className = 'alert-badges';
    const severity = document.createElement('span');
    severity.className = `status-badge is-${alert.status}`;
    severity.textContent = alert.status === 'critical' ? 'CRITICAL' : 'WARNING';
    const handling = document.createElement('span');
    handling.className = `handling-badge ${statusPenangananClass(alert.status_penanganan)}`;
    handling.textContent = alert.status_penanganan || 'Belum Ditangani';
    badges.append(severity, handling);
    topline.append(judul, badges);

    const lokasi = document.createElement('p');
    lokasi.className = 'alert-location';
    lokasi.textContent = alert.gedung;

    const detail = document.createElement('p');
    const definisiIndikator = INDIKATOR[alert.indikator] || INDIKATOR.getaran;
    const indikator = definisiIndikator.nama;
    const satuan = definisiIndikator.satuan;
    detail.className = 'alert-reading';
    detail.textContent = `${indikator} saat ini: ${alert.nilai == null ? 'Belum ada data' : `${Number(alert.nilai).toFixed(definisiIndikator.desimal)} ${satuan}`}`;

    const puncak = document.createElement('p');
    puncak.className = 'alert-peak';
    const nilaiPuncak = alert.nilai_tertinggi == null
      ? 'Belum tersedia'
      : `${Number(alert.nilai_tertinggi).toFixed(definisiIndikator.desimal)} ${satuan}`;
    puncak.textContent = `Nilai tertinggi saat kejadian: ${nilaiPuncak}`;

    const ambang = document.createElement('small');
    ambang.className = 'alert-threshold';
    const warning = alert.ambang_warning == null ? '-' : `${alert.ambang_warning} ${satuan}`;
    const critical = alert.ambang_critical == null ? '-' : `${alert.ambang_critical} ${satuan}`;
    const ambangTerlewati = alert.status === 'critical' ? critical : warning;
    const tingkat = alert.status === 'critical' ? 'Critical' : 'Warning';
    ambang.textContent = `Melewati ambang ${tingkat}: ${ambangTerlewati} · Warning ${warning} · Critical ${critical}`;

    const mulai = document.createElement('small');
    mulai.className = 'alert-time';
    mulai.textContent = `Mulai: ${alert.waktu_mulai || '-'}`;

    const updated = document.createElement('small');
    updated.className = 'alert-time';
    updated.textContent = `Puncak tercatat: ${alert.waktu_puncak || '-'} · Status diperbarui: ${alert.waktu_update || '-'}`;

    const detailLink = document.createElement('span');
    detailLink.className = 'alert-detail-link';
    detailLink.textContent = 'Lihat detail alert';

    item.append(topline, lokasi, detail, puncak, ambang, mulai, updated, detailLink);
    daftar.append(item);
  });
}

async function sinkronkanAlertAktif(alerts) {
  if (sinkronisasiAlertBerjalan) return false;
  sinkronisasiAlertBerjalan = true;
  try {
    const json = await mintaJson('../api/laporan_kejadian.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ alerts })
    });
    if (!json.ok || !Array.isArray(json.alert_aktif) || !Array.isArray(json.baru)) {
      throw new Error(json.err || 'Format respons sinkronisasi alert tidak valid');
    }
    alertAktifTerakhir = siapkanAlertAktif(json.alert_aktif);
    renderAlertAktif(alertAktifTerakhir);
    tambahAntreanAlert(json.baru);
    signatureAlertTerakhir = buatSignatureAlert(alerts);
    return true;
  } finally {
    sinkronisasiAlertBerjalan = false;
  }
}

function siapkanAlertAktif(alerts) {
  const alertPerKomponen = new Map();
  alerts.forEach(alert => {
    const statusPenanganan = normalisasiStatusPenanganan(alert.status_penanganan);
    const idKomponen = String(alert.id_komponen);
    if (!alert.id_alert || !alert.id_komponen) return;
    const alertTersimpan = alertPerKomponen.get(idKomponen);
    const waktuAlert = String(alert.waktu_mulai_db || alert.waktu_mulai_iso || '');
    const waktuTersimpan = alertTersimpan
      ? String(alertTersimpan.waktu_mulai_db || alertTersimpan.waktu_mulai_iso || '')
      : '';
    const idTerbaru = alertTersimpan && waktuAlert === waktuTersimpan
      ? Number(alert.id_alert) > Number(alertTersimpan.id_alert)
      : waktuAlert > waktuTersimpan;
    if (alertTersimpan && !idTerbaru) return;

    alertPerKomponen.set(idKomponen, {
      ...alert,
      status: alert.status_terakhir,
      status_penanganan: statusPenanganan
    });
  });
  return [...alertPerKomponen.values()]
    .filter(alert => alert.status_penanganan !== 'Telah Ditangani')
    .sort((a, b) => {
      const waktuA = String(a.waktu_mulai_db || a.waktu_mulai_iso || '');
      const waktuB = String(b.waktu_mulai_db || b.waktu_mulai_iso || '');
      return waktuB.localeCompare(waktuA) || Number(b.id_alert) - Number(a.id_alert);
    });
}

async function muatAlertAktifDariDatabase() {
  const json = await mintaJson('../api/laporan_kejadian.php');
  if (!json.ok || !Array.isArray(json.alert_aktif)) {
    throw new Error(json.err || 'Format respons daftar alert aktif tidak valid');
  }
  alertAktifTerakhir = siapkanAlertAktif(json.alert_aktif);
  renderAlertAktif(alertAktifTerakhir);
}

function buatSignatureAlert(alerts) {
  return JSON.stringify(alerts
    .map(alert => `${alert.id_komponen}:${alert.indikator}:${alert.status}`)
    .sort());
}

async function muatDashboard({ syncAlerts = true } = {}) {
  await muatDataDariServer({ hanyaKomponenDenganLog: true });
  if (syncAlerts) {
    try {
      await muatAlertAktifDariDatabase();
    } catch (error) {
      console.error('Gagal memuat alert aktif dari database:', error);
      document.getElementById('alert-summary').textContent =
        `Alert aktif tidak dapat dimuat: ${error instanceof Error ? error.message : String(error)}`;
    }
  }
  if (PESAN_GAGAL_MEMUAT_DATA) {
    document.querySelector('.updated-at').textContent = `Gagal memuat data: ${PESAN_GAGAL_MEMUAT_DATA}`;
    if (alertAktifTerakhir.length) {
      document.getElementById('alert-summary').textContent =
        'Status sensor tidak tersedia; daftar alert aktif dimuat langsung dari database.';
    } else {
      document.getElementById('alert-count').textContent = 'Data tidak tersedia';
      document.getElementById('alerts').textContent = 'Periksa koneksi server dan database.';
    }
    return;
  }

  konf = muatKonfigurasi();

  const prevVal = pilihanGedung.value || gedungFilterTersimpan;
  pilihanGedung.replaceChildren();
  const daftarGedung = [...new Set(konf.gedung.map(g => g.nama))];
  daftarGedung.forEach(nama => {
    const opsi = document.createElement('option');
    opsi.value = nama;
    opsi.textContent = nama;
    pilihanGedung.append(opsi);
  });
  pilihanGedung.value = daftarGedung.includes(prevVal) ? prevVal : (daftarGedung[0] || '');
  gedungFilterTersimpan = pilihanGedung.value;
  simpanFilterDashboard(gedungFilterTersimpan);

  const elUpdated = document.querySelector('.updated-at');
  if (elUpdated) elUpdated.textContent = `Data diperbarui pukul ${WAKTU_UPDATE_SERVER}`;

  gedungAlertTerpilih = pilihanGedung.value;
  renderDashboard(pilihanGedung.value);
  renderAlertAktif(alertAktifTerakhir);
  const alertsAktif = kumpulkanAlert(dataMesin(''));
  if (syncAlerts || buatSignatureAlert(alertsAktif) !== signatureAlertTerakhir) {
    try {
      await sinkronkanAlertAktif(alertsAktif);
    } catch (err) {
      console.error('Gagal menyinkronkan alert aktif dengan database:', err);
      try {
        await muatAlertAktifDariDatabase();
        document.getElementById('alert-summary').textContent =
          'Sinkronisasi sensor gagal; daftar alert dan status penanganan dimuat dari database.';
      } catch (error) {
        console.error('Gagal memuat alert aktif dari database:', error);
        document.getElementById('alert-summary').textContent =
          `Gagal memuat alert terbaru: ${error instanceof Error ? error.message : String(error)}`;
      }
    }
  }
}

function mulaiDashboard(syncAlerts = true) {
  if (refreshDashboardBerjalan) return refreshDashboardBerjalan;
  refreshDashboardBerjalan = muatDashboard({ syncAlerts }).finally(() => {
    refreshDashboardBerjalan = null;
  });
  return refreshDashboardBerjalan;
}

document.getElementById('note').textContent = 'Garis = data sensor terbaru';
pilihanGedung.addEventListener('change', () => {
  gedungAlertTerpilih = pilihanGedung.value;
  gedungFilterTersimpan = pilihanGedung.value;
  simpanFilterDashboard(gedungFilterTersimpan);
  renderDashboard(pilihanGedung.value);
  renderAlertAktif(alertAktifTerakhir);
});

window.addEventListener('pageshow', () => {
  if (halamanSudahTampil && !modeMini) mulaiDashboard();
  halamanSudahTampil = true;
});
window.addEventListener('popstate', () => {
  if (!modeMini) mulaiDashboard();
});
document.addEventListener('visibilitychange', () => {
  if (!document.hidden && !modeMini) mulaiDashboard();
});

let halamanSudahTampil = false;
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mulaiDashboard, { once: true });
} else {
  mulaiDashboard();
}
const timerRefreshDashboard = window.setInterval(() => {
  if (!document.hidden && !modeMini) mulaiDashboard(false);
}, 2000);
const timerRefreshAlertDashboard = window.setInterval(() => {
  if (document.hidden || modeMini || refreshDashboardBerjalan || !DATA_CONTOH.length) return;
  sinkronkanAlertAktif(kumpulkanAlert(dataMesin(''))).catch(error => {
    console.error('Gagal menyinkronkan alert berkala:', error);
  });
}, 15000);

window.addEventListener('pagehide', event => {
  if (event.persisted) return;
  window.clearInterval(timerRefreshDashboard);
  window.clearInterval(timerRefreshAlertDashboard);
  window.clearInterval(timerHitungMundur);
  window.clearTimeout(timerAlertPopup);
  window.clearTimeout(timer);
});