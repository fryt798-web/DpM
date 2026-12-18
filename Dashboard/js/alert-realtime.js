const $ = id => document.getElementById(id);
let waktuAlert;

function escapeText(text) {
  const div = document.createElement('div');
  div.textContent = String(text);
  return div.innerHTML;
}
function waktuSekarang() {
  return new Intl.DateTimeFormat('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false
  }).format(new Date());
}

function buatGrafik(nilaiDeret, nilaiSuhu, ambangSuhu) {
  const nilai = (Array.isArray(nilaiDeret) && nilaiDeret.length >= 2)
    ? nilaiDeret.slice(-12).filter(Number.isFinite)
    : Number.isFinite(nilaiSuhu) ? Array(12).fill(nilaiSuhu) : [];

  const x = i => 4 + i * 92 / Math.max(1, nilai.length - 1);
  const y = v => Math.max(10, Math.min(145, 142 - (v - 30) * 1.38));
  const titik = nilai.map((v, i) => `${x(i)},${y(v)}`).join(' ');
  const garisNilai = titik
    ? `<path d="M ${titik} L 96,150 L 4,150 Z" fill="url(#area-fill)"/>
       <polyline points="${titik}" fill="none" stroke="#e2464a" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>`
    : '';
  const ambang = Array.isArray(ambangSuhu) ? ambangSuhu : [];
  const garisAmbang = ambang.map((value, index) => Number.isFinite(value)
    ? `<line x1="0" x2="100" y1="${y(value)}" y2="${y(value)}" stroke="${index === 0 ? '#d3993b' : '#bc8b38'}" stroke-width=".8" stroke-dasharray="2 2"/>`
    : '').join('');

  $('trend-chart').innerHTML = `<svg viewBox="0 0 100 155" preserveAspectRatio="none" aria-hidden="true">
    <defs><linearGradient id="area-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stop-color="#e2464a" stop-opacity=".18"/><stop offset="100%" stop-color="#e2464a" stop-opacity="0"/></linearGradient></defs>
    ${garisAmbang}
    ${garisNilai}
    ${Number.isFinite(nilaiSuhu) ? `<circle cx="96" cy="${y(nilaiSuhu)}" r="2" fill="#e2464a" stroke="#fff" stroke-width="1" vector-effect="non-scaling-stroke"/>` : ''}
  </svg>`;
}

function isiKomponen(mesinContoh, komponenMesin, mesinKonfigurasi) {
  const kartuKomponen = mesinContoh.komponen.map(c => {
    const kKonf = mesinKonfigurasi.komponen.find(x => x.nama === c.nama);
    const statusKomp = c.status_parameter?.[c.suhu_parameter] || 'normal';
    const abnormal = c.nama === komponenMesin.nama || statusKomp !== 'normal';
    const nilai = c.suhu != null ? `${c.suhu} °C` : 'Belum ada data suhu valid';
    const kelas = statusKomp === 'critical' ? 'is-critical' : statusKomp === 'warning' ? 'is-warning' : '';
    const labelStatus = kapital(statusKomp);

    return `<div class="component-row ${abnormal ? 'is-alert' : ''}">
      <span class="component-icon" aria-hidden="true">${abnormal ? '⌁' : '◈'}</span>
      <span class="component-label"><strong>${escapeText(c.nama)}</strong><small>${escapeText(nilai)}</small></span>
      <span class="component-status ${kelas}">${labelStatus}</span>
    </div>`;
  }).join('');
  $('component-list').innerHTML = kartuKomponen;
}

function tampilkanAlert() {
  waktuAlert = waktuSekarang();
  $('alert-time').textContent = waktuAlert;
  $('alert-dialog').classList.remove('is-hidden');
  $('alert-backdrop').classList.remove('is-hidden');
  $('acknowledge-alert').focus({ preventScroll: true });
}

function sembunyikanAlert() {
  $('alert-dialog').classList.add('is-hidden');
  $('alert-backdrop').classList.add('is-hidden');
  $('replay-alert').focus();
}

async function inisialisasi() {
  await muatDataDariServer({ hanyaKomponenDenganLog: true });
  if (!DATA_CONTOH.length) return;

  const konfigurasi = muatKonfigurasi();
  const semuaM = semuaMesin(konfigurasi);

  const mesinContoh = DATA_CONTOH.find(m => m.nama.trim().toLowerCase() === 'pu door') || DATA_CONTOH[0];
  const mesinKonfigurasi = semuaM.find(m => m.nama === mesinContoh.nama) || semuaM[0];
  const statusPersistenKomponen = komponen =>
    terburuk(Object.values(komponen.status_parameter || {}));

  const komponenMesin = mesinContoh.komponen.reduce((best, cur) => {
    if (!best) return cur;
    const statusCur = URUT_STATUS[statusPersistenKomponen(cur)];
    const statusBest = URUT_STATUS[statusPersistenKomponen(best)];
    if (statusCur !== statusBest) return statusCur > statusBest ? cur : best;
    return (cur.suhu ?? -Infinity) > (best.suhu ?? -Infinity) ? cur : best;
  }, mesinContoh.komponen[0]);

  const komponenKonfigurasi = mesinKonfigurasi.komponen.find(c => c.nama === komponenMesin.nama) || mesinKonfigurasi.komponen[0];
  const nilaiSuhu = komponenMesin.suhu;
  const nilaiGetaran = komponenMesin.getaran;
  const ambangSuhu = komponenKonfigurasi.ambang.suhu;
  const gedung = mesinKonfigurasi.gedung;

  const namaMesin = mesinContoh.nama.trim();
  $('building-name').textContent = gedung;
  $('machine-name').textContent = namaMesin;
  $('machine-crumb').textContent = namaMesin;
  $('component-name').textContent = komponenMesin.nama;
  $('dialog-machine').textContent = namaMesin;
  $('dialog-component').textContent = komponenMesin.nama;
  $('temperature').textContent = nilaiSuhu ?? '-';
  $('vibration').textContent = nilaiGetaran ?? '-';
  $('chart-value').textContent = nilaiSuhu == null ? '-- °C' : `${nilaiSuhu} °C`;
  $('chart-threshold').textContent = Number.isFinite(ambangSuhu?.[1]) ? `${ambangSuhu[1]} °C` : '-';
  $('dialog-temperature').textContent = nilaiSuhu ?? '-';
  $('dialog-threshold').textContent = Number.isFinite(ambangSuhu?.[1]) ? ambangSuhu[1] : '-';
  $('peek-building').textContent = gedung.replace(/^Gedung\s*/i, '');
  $('peek-machine-name').textContent = namaMesin;
  $('alert-description').textContent = `Pemantauan ${komponenMesin.nama} pada ${namaMesin}. Sistem otomatis membuka detail mesin untuk pemantauan lebih lanjut.`;

  const statusSuhu = komponenMesin.status_parameter?.[komponenMesin.suhu_parameter] || 'normal';
  const statusAlert = statusPersistenKomponen(komponenMesin);
  $('temperature-status').textContent = kapital(statusSuhu);
  if (statusAlert !== 'normal') {
    document.querySelector('.status-banner').classList.remove('is-hidden');
  }

  $('peek-total').textContent = semuaM.length;
  const jumlahAlert = mesinContoh.komponen.filter(c => statusPersistenKomponen(c) !== 'normal').length;
  $('peek-alerts').textContent = jumlahAlert;
  $('peek-normal').textContent = Math.max(0, semuaM.length - jumlahAlert);

  isiKomponen(mesinContoh, komponenMesin, mesinKonfigurasi);
  buatGrafik(komponenMesin.deret_suhu, nilaiSuhu, ambangSuhu);

  $('updated-at').textContent = waktuSekarang();
  $('clock').textContent = waktuSekarang();
  const timerJam = window.setInterval(() => {
    const waktu = waktuSekarang();
    $('clock').textContent = waktu;
    $('updated-at').textContent = waktu;
  }, 1000);
  window.addEventListener('pagehide', event => {
    if (!event.persisted) window.clearInterval(timerJam);
  });

  $('acknowledge-alert').addEventListener('click', sembunyikanAlert);
  $('close-alert').addEventListener('click', sembunyikanAlert);
  $('alert-backdrop').addEventListener('click', sembunyikanAlert);
  const replayButton = $('replay-alert');
  if (statusAlert === 'normal') {
    replayButton.disabled = true;
    replayButton.textContent = 'Belum ada alert persisten';
  } else {
    replayButton.textContent = 'Tampilkan ulang alert aktif';
    replayButton.addEventListener('click', tampilkanAlert);
    tampilkanAlert();
  }
  $('show-component').addEventListener('click', () => $('component-list').scrollIntoView({ behavior: 'smooth', block: 'center' }));
  $('alert-dialog').addEventListener('keydown', e => {
    if (e.key === 'Escape') sembunyikanAlert();
  });
}

inisialisasi();