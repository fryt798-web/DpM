let DATA_CONTOH = [];
let WAKTU_UPDATE_SERVER = '--:--:--';
let PESAN_GAGAL_MEMUAT_DATA = '';
let API_ERROR_DETAIL = null;

window.PMChartTime = (() => {
  const minute = 60 * 1000;
  const intervals = [
    1000, 5000, 10000, 15000, 30000,
    minute, 2 * minute, 5 * minute, 10 * minute, 15 * minute, 30 * minute,
    60 * minute, 2 * 60 * minute, 3 * 60 * minute, 6 * 60 * minute, 12 * 60 * minute,
    24 * 60 * minute, 2 * 24 * 60 * minute, 3 * 24 * 60 * minute,
    7 * 24 * 60 * minute, 14 * 24 * 60 * minute
  ];

  function domain(times, fallbackStart, fallbackEnd) {
    const valid = times.filter(Number.isFinite);
    if (valid.length) {
      const dataStart = valid.reduce((minimum, time) => Math.min(minimum, time), Infinity);
      const dataEnd = valid.reduce((maximum, time) => Math.max(maximum, time), -Infinity);
      const span = dataEnd - dataStart;
      const padding = span ? Math.max(span * 0.06, 30 * 1000) : 5 * minute;
      return {
        start: dataStart - padding,
        end: dataEnd + padding,
        dataStart,
        dataEnd
      };
    }

    let start = Number.isFinite(fallbackStart) ? fallbackStart : Date.now() - 60 * minute;
    let end = Number.isFinite(fallbackEnd) ? fallbackEnd : Date.now();
    if (end < start) [start, end] = [end, start];
    if (end === start) {
      start -= 5 * minute;
      end += 5 * minute;
    }
    return { start, end, dataStart: null, dataEnd: null };
  }

  function ticks(start, end, maximum = 10) {
    const duration = Math.max(1, end - start);
    const interval = intervals.find(candidate => candidate >= duration / maximum)
      || intervals[intervals.length - 1];
    const values = [];
    for (let value = Math.ceil(start / interval) * interval;
      value <= end && values.length < 100;
      value += interval) {
      values.push(value);
    }
    return { interval, values };
  }

  function formatTick(value, duration, interval) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const options = duration >= 3 * 24 * 60 * minute
      ? { day: '2-digit', month: 'short' }
      : duration >= 24 * 60 * minute
        ? { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false }
        : interval < minute
          ? { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }
          : { hour: '2-digit', minute: '2-digit', hour12: false };
    return new Intl.DateTimeFormat('id-ID', options).format(date);
  }

  function formatPoint(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat('id-ID', {
      day: 'numeric',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false
    }).format(date);
  }

  function splitSegments(points, expectedInterval = 0) {
    const sorted = points
      .filter(point => point && Number.isFinite(point.time))
      .slice()
      .sort((left, right) => left.time - right.time);
    const dataPoints = sorted.filter(point =>
      !point.gap && (!Object.prototype.hasOwnProperty.call(point, 'value') || Number.isFinite(point.value)));
    const gaps = dataPoints.slice(1)
      .map((point, index) => point.time - dataPoints[index].time)
      .filter(gap => gap > 0)
      .sort((left, right) => left - right);
    const cadence = gaps.length > 1 ? gaps[Math.floor((gaps.length - 1) * 0.25)] : 0;
    const gapLimit = Math.max(2 * minute, expectedInterval > 0 ? expectedInterval * 1.5 : cadence * 2);
    const segments = [];
    let segment = [];

    sorted.forEach(point => {
      if (point.gap || (Object.prototype.hasOwnProperty.call(point, 'value')
        && !Number.isFinite(point.value))) {
        if (segment.length) segments.push(segment);
        segment = [];
        return;
      }
      const interval = segment.length ? point.time - segment[segment.length - 1].time : 0;
      const isGap = expectedInterval > 0 ? interval >= gapLimit : interval > gapLimit;
      if (segment.length && isGap) {
        segments.push(segment);
        segment = [];
      }
      segment.push(point);
    });
    if (segment.length) segments.push(segment);
    return segments;
  }

  return Object.freeze({ domain, ticks, formatTick, formatPoint, splitSegments });
})();

const permintaanApiAktif = new Set();

function batalkanPermintaanApi() {
  permintaanApiAktif.forEach(controller => controller.abort());
  permintaanApiAktif.clear();
}

window.addEventListener('pagehide', batalkanPermintaanApi);
window.addEventListener('beforeunload', batalkanPermintaanApi);

async function mintaJson(url, options = {}) {
  const request = new URL(url, document.baseURI);
  request.searchParams.set('_t', Date.now());
  const requestUrl = request.toString();
  const controller = new AbortController();
  const externalSignal = options.signal;
  const abortFromCaller = () => controller.abort();
  if (externalSignal?.aborted) {
    controller.abort();
  } else {
    externalSignal?.addEventListener('abort', abortFromCaller, { once: true });
  }
  permintaanApiAktif.add(controller);

  try {
    let response;
    try {
      API_ERROR_DETAIL = null;
      response = await fetch(requestUrl, {
        ...options,
        signal: controller.signal,
        cache: 'no-store'
      });
    } catch (error) {
      if (controller.signal.aborted || error?.name === 'AbortError') {
        const abortError = new Error('Permintaan API dibatalkan.');
        abortError.name = 'AbortError';
        throw abortError;
      }
      const message = error instanceof Error ? error.message : String(error);
      API_ERROR_DETAIL = {
        url: requestUrl,
        status: 'Tidak ada respons',
        contentType: 'Tidak tersedia',
        raw: `Fetch gagal: ${message}`
      };
      throw new Error(`Tidak dapat menghubungi API ${requestUrl}: ${message}`);
    }

    const contentType = response.headers.get('content-type') || '';
    let body;
    try {
      body = await response.text();
    } catch (error) {
      if (controller.signal.aborted || error?.name === 'AbortError') {
        const abortError = new Error('Permintaan API dibatalkan.');
        abortError.name = 'AbortError';
        throw abortError;
      }
      const message = error instanceof Error ? error.message : String(error);
      API_ERROR_DETAIL = {
        url: response.url || requestUrl,
        status: response.status,
        contentType: contentType || 'Tidak tersedia',
        raw: `Gagal membaca body respons: ${message}`
      };
      throw new Error(`Gagal membaca respons API (HTTP ${response.status}): ${message}`);
    }

    let json;
    try {
      json = JSON.parse(body);
    } catch (error) {
      const preview = body.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
      API_ERROR_DETAIL = {
        url: response.url || requestUrl,
        status: response.status,
        contentType: contentType || 'Tidak tersedia',
        raw: body.slice(0, 8000) + (body.length > 8000 ? '\n... respons dipotong setelah 8000 karakter ...' : '')
      };
      console.error('API tidak mengembalikan JSON yang valid:', {
        url: response.url || requestUrl,
        status: response.status,
        contentType,
        preview
      });
      throw new Error(
        `API mengembalikan respons bukan JSON (HTTP ${response.status}${contentType ? `, ${contentType}` : ''}). ` +
        'Periksa URL/case path, dukungan PHP pada hosting, dan error server.'
      );
    }

    if (response.status !== 200 || json.ok === false) {
      API_ERROR_DETAIL = {
        url: response.url || requestUrl,
        status: response.status,
        contentType: contentType || 'Tidak tersedia',
        raw: body.slice(0, 8000) + (body.length > 8000 ? '\n... respons dipotong setelah 8000 karakter ...' : '')
      };
    }

    if (response.status !== 200) {
      throw new Error(json.error || json.err || `HTTP ${response.status}`);
    }
    return json;
  } finally {
    permintaanApiAktif.delete(controller);
    externalSignal?.removeEventListener('abort', abortFromCaller);
  }
}

const URUTAN = ['getaran', 'kelembapan', 'suhu'];
const INDIKATOR = {
  getaran: { nama: 'Getaran', satuan: 'mm/s', desimal: 1, min: 0, maks: 10 },
  kelembapan: { nama: 'Kelembapan', satuan: '% RH', desimal: 1, min: 0, maks: 100 },
  suhu:    { nama: 'Suhu',    satuan: '°C',   desimal: 0, min: 30, maks: 100 },
  suhu_motor: { nama: 'Suhu Motor', satuan: '°C', desimal: 1, min: 0, maks: 120 },
  suhu_panel: { nama: 'Suhu Panel', satuan: '°C', desimal: 1, min: 0, maks: 120 },
  getaran_x: { nama: 'Getaran Sumbu X (Velocity X)', satuan: 'mm/s', desimal: 2, min: 0, maks: 10 },
  getaran_y: { nama: 'Getaran Sumbu Y (Velocity Y)', satuan: 'mm/s', desimal: 2, min: 0, maks: 10 },
  getaran_z: { nama: 'Getaran Sumbu Z (Velocity Z)', satuan: 'mm/s', desimal: 2, min: 0, maks: 10 },
  perpindahan_x: { nama: 'Perpindahan Sumbu X (Displacement X)', satuan: 'µm', desimal: 3, min: 0, maks: 10 },
  perpindahan_y: { nama: 'Perpindahan Sumbu Y (Displacement Y)', satuan: 'µm', desimal: 3, min: 0, maks: 10 },
  perpindahan_z: { nama: 'Perpindahan Sumbu Z (Displacement Z)', satuan: 'µm', desimal: 3, min: 0, maks: 10 }
};

const PARAMETER_GETARAN = [
  'suhu_motor',
  'getaran_x', 'getaran_y', 'getaran_z',
  'perpindahan_x', 'perpindahan_y', 'perpindahan_z'
];
const PARAMETER_PANEL = ['suhu_panel', 'kelembapan'];
const parameterKomponen = c => Array.isArray(c.sensors)
  ? c.sensors.map(sensor => sensor.key)
  : (c.ada_sensor_getaran ? PARAMETER_GETARAN : PARAMETER_PANEL);

const KUNCI_KONFIGURASI = 'pm-konfigurasi-v3';
const pasanganAmbangValid = pasangan =>
  Array.isArray(pasangan) && pasangan.length === 2 && pasangan.every(Number.isFinite);

function namaGedungTampilan(nama) {
  const nilai = String(nama ?? '').trim();
  const cocok = nilai.match(/^(?:gedung\s*)?n?(\d+)$/i);
  return cocok ? `Gedung N${cocok[1]}` : nilai;
}

async function muatDataDariServer({ hanyaKomponenDenganLog = false } = {}) {
  try {
    const url = new URL('../api/get_data.php', document.baseURI);
    if (hanyaKomponenDenganLog) url.searchParams.set('hanya_dengan_log', '1');
    url.searchParams.set('_t', Date.now());
    const json = await mintaJson(url.toString());
    if (!json.ok) throw new Error(json.err || 'API gagal mengambil data konfigurasi');
    if (!Array.isArray(json.mesin)) throw new Error('Format data dari server tidak valid');
    const mesinDariApi = json.mesin
      .map(machine => ({
        ...machine,
        komponen: Array.isArray(machine.komponen) ? machine.komponen : []
      }));
    DATA_CONTOH = mesinDariApi
      .map(machine => ({
        ...machine,
        komponen: hanyaKomponenDenganLog
          ? machine.komponen.filter(component =>
            component.ada_data_sensor === true || component.alert_aktif_id != null)
          : machine.komponen
      }))
      .filter(machine => machine.komponen.length > 0);
    WAKTU_UPDATE_SERVER = json.updated_at || '--:--:--';
    PESAN_GAGAL_MEMUAT_DATA = '';
  } catch (err) {
    console.error('Gagal memuat data dari database:', err);
    DATA_CONTOH = [];
    PESAN_GAGAL_MEMUAT_DATA = err instanceof Error ? err.message : String(err);
  }
  return DATA_CONTOH;
}

// konfigurasi awal dibentuk dinamis dari data database
function konfigurasiAwal() {
  const gedungMap = new Map();
  DATA_CONTOH.forEach(m => {
    const gNama = namaGedungTampilan(m.gedung || 'Gedung N5');
    if (!gedungMap.has(gNama)) gedungMap.set(gNama, []);
    gedungMap.get(gNama).push({
      nama: m.nama,
      tampil: true,
      komponen: m.komponen.map(c => ({
        id_komponen: c.id_komponen,
        nama: c.nama,
        ada_sensor_getaran: Boolean(c.ada_sensor_getaran),
        sensors: Array.isArray(c.sensors)
          ? c.sensors.map(sensor => ({ ...sensor }))
          : parameterKomponen(c).map(key => ({
            key,
            label: INDIKATOR[key].nama,
            unit: INDIKATOR[key].satuan
          })),
        pantau: {
          suhu: true,
          getaran: parameterKomponen(c).some(key => PARAMETER_GETARAN.includes(key)),
          kelembapan: parameterKomponen(c).includes('kelembapan')
        },
        ambang_parameter: Object.fromEntries(parameterKomponen(c).map(k => {
          const dariServer = c.ambang_parameter && c.ambang_parameter[k];
          const pasangan = Array.isArray(dariServer) && dariServer.length === 2
            ? dariServer
            : [null, null];
          return [k, [...pasangan]];
        })),
        ambang: {
          suhu: c.ambang && pasanganAmbangValid(c.ambang.suhu) ? c.ambang.suhu : [null, null],
          getaran: c.ambang && pasanganAmbangValid(c.ambang.getaran) ? c.ambang.getaran : [null, null],
          kelembapan: c.ambang && pasanganAmbangValid(c.ambang.kelembapan)
            ? c.ambang.kelembapan
            : [null, null]
        }
      }))
    });
  });

  return {
    gedung: Array.from(gedungMap.entries()).map(([nama, mesin]) => ({ nama, mesin }))
  };
}

function muatKonfigurasi() {
  let tersimpan;
  try {
    tersimpan = JSON.parse(localStorage.getItem(KUNCI_KONFIGURASI));
  } catch (e) { /* abaikan */ }

  const hasil = konfigurasiAwal();
  if (!tersimpan || !Array.isArray(tersimpan.gedung)) return hasil;

  const mesinPerGedung = new Map(tersimpan.gedung
    .filter(g => g && typeof g.nama === 'string' && Array.isArray(g.mesin))
    .map(g => [g.nama, g.mesin]));
  hasil.gedung.forEach(g => {
    const mesinTersimpan = mesinPerGedung.get(g.nama) || [];
    g.mesin = g.mesin.map(mesin => {
      const lama = mesinTersimpan.find(m => m && m.nama === mesin.nama);
      if (!lama) return mesin;
      return {
        ...mesin,
        tampil: lama.tampil === undefined ? mesin.tampil : lama.tampil,
        komponen: mesin.komponen.map(komponen => {
          const lamaKomp = Array.isArray(lama.komponen)
            ? lama.komponen.find(c => c && (
              c.id_komponen != null && komponen.id_komponen != null
                ? String(c.id_komponen) === String(komponen.id_komponen)
                : c.nama === komponen.nama
            ))
            : null;
          if (!lamaKomp) return komponen;
          return {
            ...komponen,
            pantau: {
              ...komponen.pantau,
              ...(lamaKomp.pantau || {}),
              getaran: komponen.sensors.some(sensor => PARAMETER_GETARAN.includes(sensor.key))
                ? (lamaKomp.pantau?.getaran ?? true)
                : false,
              kelembapan: komponen.sensors.some(sensor => sensor.key === 'kelembapan')
                ? (lamaKomp.pantau?.kelembapan ?? true)
                : false
            }
          };
        })
      };
    });
  });
  return hasil;
}

function simpanKonfigurasi(k) {
  try {
    const konfigurasiLokal = JSON.parse(JSON.stringify(k));
    konfigurasiLokal.gedung.forEach(g => g.mesin.forEach(m => {
      m.komponen.forEach(c => {
        delete c.ambang;
        delete c.ambang_parameter;
      });
    }));
    localStorage.setItem(KUNCI_KONFIGURASI, JSON.stringify(konfigurasiLokal));
  } catch (e) { /* abaikan */ }
}

const semuaMesin = k => k.gedung.flatMap(g => g.mesin.map(m => ({ ...m, gedung: g.nama })));

async function simpanAmbangKeServer(k) {
  const ambang = semuaMesin(k).flatMap(m => m.komponen.map(c => ({
    id_komponen: c.id_komponen,
    parameters: Object.fromEntries(parameterKomponen(c).map(k => [k, c.ambang_parameter[k]]))
  })));
  const json = await mintaJson(new URL('../api/update_ambang.php', document.baseURI).toString(), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ ambang })
  });
  if (!json.ok) throw new Error(json.err || 'API gagal menyimpan konfigurasi');
}

function bacaSensor(mesin, komponen, idKomponen = null) {
  if (idKomponen != null) {
    for (const dataMesin of DATA_CONTOH) {
      const dataKomponen = dataMesin.komponen.find(x => Number(x.id_komponen) === Number(idKomponen));
      if (dataKomponen) return dataKomponen;
    }
    return {};
  }

  const m = DATA_CONTOH.find(x => x.nama === mesin);
  return (m && m.komponen.find(x => x.nama === komponen)) || {};
}

function infoMesin(nama) {
  const m = DATA_CONTOH.find(x => x.nama === nama);
  return m ? { nyala: m.nyala, waktuAktif: m.waktuAktif } : { nyala: 0, waktuAktif: '-' };
}

/* ---------- Helper ---------- */

const URUT_STATUS = { normal: 0, warning: 1, critical: 2 };
const statusDari = (v, th) => {
  if (v == null || !Number.isFinite(Number(v)) || !Array.isArray(th) || th.length !== 2) return 'normal';
  return Number.isFinite(th[1]) && v > th[1]
    ? 'critical'
    : Number.isFinite(th[0]) && v > th[0] ? 'warning' : 'normal';
};
const terburuk = daftar => daftar.reduce((a, b) => (URUT_STATUS[b] > URUT_STATUS[a] ? b : a), 'normal');
const kapital = s => s[0].toUpperCase() + s.slice(1);
const rata = a => a.reduce((x, y) => x + y, 0) / a.length;
const angka = (v, k) => (v == null ? '-' : v.toFixed(INDIKATOR[k].desimal));

function acak(seed) {
  let x = [...seed].reduce((a, ch) => (a * 31 + ch.charCodeAt(0)) >>> 0, 7);
  return () => (x = (x * 1664525 + 1013904223) >>> 0) / 4294967296;
}

function bentukDeret(k, bentuk) {
  if (bentuk === 'bump') return k === 'getaran' ? 'bump' : 'datar';
  if (bentuk === 'climb') return k === 'getaran' ? 'bertahap' : 'lonjakan';
  return 'datar';
}

function deret(seed, k, sekarang, bentuk, n = 28) {
  const parts = DATA_CONTOH.flatMap(m => m.komponen.map(c => ({ key: m.nama + c.nama + k, c })));
  const found = parts.find(p => p.key === seed);
  const dbSeries = found
    ? ({ suhu: found.c.deret_suhu, getaran: found.c.deret_getaran, kelembapan: found.c.deret_kelembapan })[k]
    : null;

  if (Array.isArray(dbSeries) && dbSeries.length >= 2) {
    if (dbSeries.length >= n) return dbSeries.slice(-n);
    const pad = Array(n - dbSeries.length).fill(dbSeries[0]);
    return [...pad, ...dbSeries];
  }

  return Array(n).fill(sekarang);
}