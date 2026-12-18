// Konfigurasi: kelola gedung > mesin > komponen dan ambang batas sensor.

const salin = o => JSON.parse(JSON.stringify(o));
const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const $ = id => document.getElementById(id);

let tersimpan = { gedung: [] };
let kerja = { gedung: [] };
let komponenDipilih = null;
let snapshotKomponen = null;
let timerPesan;

const panel = $('panel');
const simpan = $('simpan');
const status = $('status');
const dialogKomponen = $('component-settings-dialog');
const dialogSensors = $('component-dialog-sensors');
const dialogMessage = $('component-dialog-message');
const dialogEditor = $('record-editor-dialog');
const formEditor = $('record-editor-form');
const messageEditor = $('record-editor-message');
const saveEditor = $('record-editor-save');
let editorContext = null;

const indikatorKomponen = c => parameterKomponen(c);
const definisiParameter = (c, key) => {
  const sensor = Array.isArray(c.sensors) ? c.sensors.find(item => item.key === key) : null;
  const definisi = INDIKATOR[key] || {};
  return {
    nama: sensor?.label || definisi.nama || key,
    satuan: sensor?.unit || definisi.satuan || ''
  };
};

function judulKomponen(nama) {
  return String(nama || '').replace(/_/g, ' ').toLocaleLowerCase('id-ID')
    .replace(/(^|[\s-])([a-z])/g, (teks, awalan, huruf) => awalan + huruf.toLocaleUpperCase('id-ID'));
}

function setPesan(teks, jenis) {
  clearTimeout(timerPesan);
  status.textContent = teks;
  status.className = `save-status is-${jenis}`;
}

function daftarMasalah() {
  const out = [];
  kerja.gedung.forEach((g, gi) => g.mesin.forEach((m, mi) => {
    const kunci = `${gi}-${mi}`;
    if (!m.komponen.length) out.push({ kunci, teks: `${m.nama || 'Mesin'}: belum memiliki komponen` });
    m.komponen.forEach(c => {
      indikatorKomponen(c).forEach(k => {
        const pasangan = c.ambang_parameter[k] || [null, null];
        const kosong = pasangan[0] == null && pasangan[1] == null;
        const tidakValid = !kosong && (
          !Array.isArray(pasangan)
          || pasangan.length !== 2
          || pasangan.some(v => v == null || !Number.isFinite(v))
          || pasangan[0] >= pasangan[1]
          || (k === 'kelembapan' && (pasangan[0] < 0 || pasangan[1] > 100))
        );
        if (tidakValid) out.push({
          kunci,
          teks: `${m.nama} · ${c.nama}: isi ambang Warning dan Critical ${definisiParameter(c, k).nama.toLowerCase()} dengan benar`
        });
      });
    });
  }));
  return out;
}

function perbarui() {
  const masalah = daftarMasalah();
  simpan.hidden = Boolean(komponenDipilih) || JSON.stringify(kerja) === JSON.stringify(tersimpan);
  simpan.disabled = masalah.length > 0;
  setPesan(komponenDipilih ? '' : (masalah[0]?.teks || ''), masalah.length ? 'error' : 'ok');
}

function renderHierarki(masalah = daftarMasalah()) {
  const bermasalah = new Set(masalah.map(x => x.kunci));
  const mesinTerbuka = new Set(
    [...panel.querySelectorAll('.machine-detail-button[aria-expanded="true"]')].map(tombol => tombol.dataset.key)
  );
  panel.innerHTML = kerja.gedung.length ? kerja.gedung.map((g, gi) => `
    <section class="building-group">
      <header class="building-heading">
        <div><p>Gedung</p><h2>${esc(namaGedungTampilan(g.nama))}</h2></div>
        <span class="building-count">${g.mesin.length} mesin</span>
        <button type="button" class="quiet-icon-button add-record-button"
          data-aksi="add-machine" data-g="${gi}" title="Tambah mesin"
          aria-label="Tambah mesin di ${esc(namaGedungTampilan(g.nama))}">+</button>
      </header>
      <div class="machine-list">
        ${g.mesin.map((m, mi) => {
          const machineKey = `${gi}-${mi}`;
          return `<article class="machine-item${bermasalah.has(machineKey) ? ' has-validation-error' : ''}">
            <header class="machine-heading">
              <div class="machine-summary">
                <div class="machine-title-row">
                  <h3>${esc(m.nama).toLocaleUpperCase('id-ID') || 'MESIN TANPA NAMA'}</h3>
                  <button type="button" class="quiet-icon-button rename-record-button"
                    data-aksi="rename-machine" data-g="${gi}" data-m="${mi}"
                    title="Ubah nama mesin" aria-label="Ubah nama mesin ${esc(m.nama)}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 11.8 2.5 14l2.2-.5L13 5.2 10.8 3zM9.8 4l2.2 2.2"/></svg>
                  </button>
                  <button type="button" class="quiet-icon-button delete-record-button"
                    data-aksi="delete-machine" data-g="${gi}" data-m="${mi}"
                    title="Hapus mesin" aria-label="Hapus mesin ${esc(m.nama)}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5m2 0-.6 9h-6.8l-.6-9M6.5 7v4m3-4v4"/></svg>
                  </button>
                </div>
                <small>${m.komponen.length} komponen</small>
              </div>
              <label class="machine-visibility" title="Tampilkan atau sembunyikan mesin di dashboard">
                <input type="checkbox" data-f="mesin-tampil" data-g="${gi}" data-m="${mi}" ${m.tampil !== false ? 'checked' : ''}>
                <span>Tampilkan</span>
              </label>
              <button type="button" class="quiet-icon-button add-record-button"
                data-aksi="add-component" data-g="${gi}" data-m="${mi}"
                title="Tambah komponen" aria-label="Tambah komponen ke mesin ${esc(m.nama)}">+</button>
              <button type="button" class="machine-detail-button" data-aksi="toggle-machine" data-key="${machineKey}" aria-expanded="false" aria-controls="components-${machineKey}">
                Detail <span class="chevron" aria-hidden="true"></span>
              </button>
            </header>
            <div class="machine-components" id="components-${machineKey}" hidden>
              ${m.komponen.length ? m.komponen.map((c, ci) => `
                <div class="component-item">
                  <div class="component-summary">
                    <div class="component-title-row">
                      <strong>${esc(judulKomponen(c.nama)) || 'Komponen tanpa nama'}</strong>
                      <button type="button" class="quiet-icon-button rename-record-button"
                        data-aksi="rename-component" data-g="${gi}" data-m="${mi}" data-c="${ci}"
                        title="Ubah nama komponen"
                        aria-label="Ubah nama komponen ${esc(judulKomponen(c.nama))}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 11.8 2.5 14l2.2-.5L13 5.2 10.8 3zM9.8 4l2.2 2.2"/></svg>
                      </button>
                      <button type="button" class="quiet-icon-button delete-record-button"
                        data-aksi="delete-component" data-g="${gi}" data-m="${mi}" data-c="${ci}"
                        title="Hapus komponen"
                        aria-label="Hapus komponen ${esc(judulKomponen(c.nama))}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5m2 0-.6 9h-6.8l-.6-9M6.5 7v4m3-4v4"/></svg>
                      </button>
                    </div>
                    <small>ID Komponen ${esc(c.id_komponen)}</small>
                  </div>
                  <button type="button" class="component-configure-button" data-aksi="configure-component" data-g="${gi}" data-m="${mi}" data-c="${ci}">Atur</button>
                </div>`).join('') : '<p class="empty-components">Belum ada komponen pada mesin ini.</p>'}
            </div>
          </article>`;
        }).join('')}
      </div>
    </section>`).join('') : '<article class="empty-settings"><h2>Belum ada konfigurasi</h2><p>Data gedung dan mesin belum tersedia dari database.</p></article>';
  mesinTerbuka.forEach(key => {
    const tombol = panel.querySelector(`.machine-detail-button[data-key="${key}"]`);
    const konten = $(`components-${key}`);
    if (!tombol || !konten) return;
    tombol.setAttribute('aria-expanded', 'true');
    tombol.innerHTML = 'Detail <span class="chevron" aria-hidden="true"></span>';
    konten.hidden = false;
  });
  perbarui();
}

function renderSensorKomponen(c) {
  const rows = indikatorKomponen(c);
  return `<section class="parameter-settings">
    <header class="parameter-settings-heading">
      <h3>Ambang Parameter Sensor</h3>
      <p>Ambang Warning dan Critical opsional. Kosongkan keduanya untuk menonaktifkan alert parameter tersebut.</p>
    </header>
    <div class="parameter-table-wrap">
      <table class="parameter-table">
        <thead><tr><th scope="col">Parameter</th><th scope="col">Warning</th><th scope="col">Critical</th></tr></thead>
        <tbody>
          ${rows.length ? rows.map(k => {
            const definisi = definisiParameter(c, k);
            const pair = c.ambang_parameter[k] || [null, null];
            return `<tr>
              <th scope="row">${esc(definisi.nama)}</th>
              ${[0, 1].map(i => {
                const batas = i === 0 ? 'Warning' : 'Critical';
                const id = `dialog-${k}-${batas.toLowerCase()}`;
                return `<td>
                  <label class="parameter-input" for="${id}">
                    <span class="sr-only">${batas} ${esc(definisi.nama)}</span>
                    <input id="${id}" type="number" step="any" ${k === 'kelembapan' ? 'min="0" max="100"' : ''}
                      data-f="parameter-ambang" data-k="${k}" data-i="${i}"
                      value="${pair[i] == null ? '' : pair[i]}" aria-describedby="parameter-help">
                    <span>${esc(definisi.satuan)}</span>
                  </label>
                </td>`;
              }).join('')}
            </tr>`;
          }).join('') : '<tr><td colspan="3">Belum ada parameter sensor yang terdeteksi dari data log atau ambang tersimpan.</td></tr>'}
        </tbody>
      </table>
    </div>
    <p class="parameter-help" id="parameter-help">Parameter yang tersedia mengikuti sensor dan riwayat data komponen ini.</p>
  </section>`;
}

function bukaPengaturanKomponen(gi, mi, ci) {
  const g = kerja.gedung[gi], m = g && g.mesin[mi], c = m && m.komponen[ci];
  if (!c) return;
  komponenDipilih = { gi, mi, ci };
  snapshotKomponen = { ambang_parameter: salin(c.ambang_parameter) };
  $('component-dialog-building').textContent = namaGedungTampilan(g.nama);
  $('component-dialog-title').textContent = judulKomponen(c.nama) || 'Atur Komponen';
  $('component-dialog-description').textContent = `${m.nama.toLocaleUpperCase('id-ID')} · ID Komponen ${c.id_komponen}`;
  dialogSensors.innerHTML = renderSensorKomponen(c);
  dialogMessage.textContent = '';
  dialogKomponen.showModal();
  perbarui();
}

function bukaEditorData(aksi, gi, mi, ci) {
  const g = kerja.gedung[gi];
  const m = g && g.mesin[mi];
  const c = m && m.komponen[ci];
  if (!g || (aksi !== 'add-machine' && !m) || (aksi === 'rename-component' && !c)) return;

  editorContext = {
    aksi,
    gi,
    mi,
    ci,
    building: g.nama,
    machine: m?.nama || '',
    componentId: c?.id_komponen ?? ''
  };
  const tambahMesin = aksi === 'add-machine';
  const tambahKomponen = aksi === 'add-component';
  const ubahMesin = aksi === 'rename-machine';
  const ubahKomponen = aksi === 'rename-component';
  const tampilkanMesinInput = tambahMesin || ubahMesin;
  const tampilkanMesinTetap = tambahKomponen || ubahKomponen;
  const tampilkanIdInput = tambahMesin || tambahKomponen;

  $('record-editor-building').textContent = namaGedungTampilan(g.nama);
  $('record-editor-building-name').textContent = namaGedungTampilan(g.nama);
  $('record-editor-title').textContent = tambahMesin
    ? 'Tambah mesin dan komponen pertama'
    : tambahKomponen ? 'Tambah komponen'
      : ubahMesin ? 'Ubah nama mesin' : 'Ubah nama komponen';
  $('record-editor-description').textContent = tambahMesin
    ? 'Mesin baru dibuat bersama komponen pertamanya agar bisa langsung terhubung ke perangkat sensor.'
    : tambahKomponen ? 'Tambahkan komponen pada mesin ini dengan ID sensor yang belum digunakan.'
      : ubahMesin ? 'Nama mesin diperbarui pada seluruh komponennya di gedung ini.'
        : 'ID komponen tetap, hanya nama tampilannya yang diperbarui.';
  $('record-editor-machine-input-row').hidden = !tampilkanMesinInput;
  $('record-editor-machine-static-row').hidden = !tampilkanMesinTetap;
  $('record-editor-component-id-row').hidden = !tampilkanIdInput;
  $('record-editor-component-id-static-row').hidden = !ubahKomponen;
  $('record-editor-component-name-row').hidden = !tampilkanIdInput && !ubahKomponen;
  $('record-editor-machine-input').required = tampilkanMesinInput;
  $('record-editor-machine-input').disabled = !tampilkanMesinInput;
  $('record-editor-component-id').required = tampilkanIdInput;
  $('record-editor-component-id').disabled = !tampilkanIdInput;
  $('record-editor-component-name').required = tampilkanIdInput || ubahKomponen;
  $('record-editor-component-name').disabled = !tampilkanIdInput && !ubahKomponen;
  $('record-editor-machine-static').textContent = m?.nama || '';
  $('record-editor-component-id-static').textContent = c?.id_komponen ?? '';
  $('record-editor-machine-input').value = ubahMesin ? m.nama : '';
  $('record-editor-component-id').value = '';
  $('record-editor-component-name').value = ubahKomponen ? c.nama : '';
  messageEditor.textContent = '';
  messageEditor.className = 'dialog-message';
  saveEditor.disabled = false;
  dialogEditor.showModal();
  (tampilkanMesinInput ? $('record-editor-machine-input')
    : tampilkanIdInput ? $('record-editor-component-id')
      : $('record-editor-component-name')).focus();
}

function tutupEditorData() {
  editorContext = null;
  if (dialogEditor.open) dialogEditor.close();
}

async function simpanEditorData(event) {
  event.preventDefault();
  if (!editorContext) return;

  const konteks = editorContext;
  const { aksi, gi, mi, ci } = konteks;
  const namaMesinInput = $('record-editor-machine-input');
  const idKomponenInput = $('record-editor-component-id');
  const namaKomponenInput = $('record-editor-component-name');
  const namaMesinBaru = namaMesinInput.value.trim();
  const namaKomponenBaru = namaKomponenInput.value.trim();
  const payload = { action: aksi, building: konteks.building };

  if (aksi === 'add-machine') {
    payload.machine_name = namaMesinBaru;
    payload.component_id = idKomponenInput.value.trim();
    payload.component_name = namaKomponenBaru;
  } else if (aksi === 'add-component') {
    payload.machine_name = konteks.machine;
    payload.component_id = idKomponenInput.value.trim();
    payload.component_name = namaKomponenBaru;
  } else if (aksi === 'rename-machine') {
    payload.machine_name = konteks.machine;
    payload.new_name = namaMesinBaru;
  } else {
    payload.machine_name = konteks.machine;
    payload.id_komponen = String(konteks.componentId);
    payload.new_name = namaKomponenBaru;
  }

  messageEditor.textContent = 'Menyimpan perubahan...';
  messageEditor.className = 'dialog-message';
  saveEditor.disabled = true;
  $('record-editor-cancel').disabled = true;
  $('record-editor-close').disabled = true;
  let tersimpanDiDatabase = false;

  try {
    const url = new URL('../api/kelola_informasi_komponen.php', document.baseURI).toString();
    const json = await mintaJson(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    if (!json.ok) throw new Error(json.err || 'API gagal menyimpan informasi komponen');
    tersimpanDiDatabase = true;

    if (aksi === 'rename-machine') kerja.gedung[gi].mesin[mi].nama = namaMesinBaru;
    if (aksi === 'rename-component') kerja.gedung[gi].mesin[mi].komponen[ci].nama = namaKomponenBaru;
    simpanKonfigurasi(kerja);
    tutupEditorData();
    setPesan('Memperbarui daftar dari database...', 'info');
    await muatDataDariServer();
    if (PESAN_GAGAL_MEMUAT_DATA) {
      throw new Error(`Perubahan tersimpan, tetapi daftar gagal dimuat ulang: ${PESAN_GAGAL_MEMUAT_DATA}`);
    }

    tersimpan = muatKonfigurasi();
    kerja = salin(tersimpan);
    renderHierarki();
    const pesanSukses = aksi.startsWith('add-')
      ? 'Data baru berhasil ditambahkan'
      : 'Nama berhasil diperbarui';
    setPesan(pesanSukses, 'ok');
    timerPesan = setTimeout(() => setPesan('', 'ok'), 3000);
  } catch (error) {
    console.error('Gagal mengelola informasi komponen:', error);
    const detail = error instanceof Error ? error.message : String(error);
    const teks = tersimpanDiDatabase
      ? `Perubahan tersimpan di database, tetapi daftar belum dapat diperbarui: ${detail}`
      : `Gagal menyimpan: ${detail}`;
    if (dialogEditor.open) {
      messageEditor.textContent = teks;
      messageEditor.className = 'dialog-message is-error';
    } else {
      setPesan(teks, 'error');
    }
  } finally {
    saveEditor.disabled = false;
    $('record-editor-cancel').disabled = false;
    $('record-editor-close').disabled = false;
  }
}

async function hapusData(aksi, gi, mi, ci) {
  const g = kerja.gedung[gi];
  const m = g && g.mesin[mi];
  const c = m && m.komponen[ci];
  if (!g || !m || (aksi === 'delete-component' && !c)) return;

  const hapusMesin = aksi === 'delete-machine';
  const nama = hapusMesin ? m.nama : judulKomponen(c.nama);
  const peringatan = hapusMesin
    ? `Hapus mesin "${m.nama}" beserta ${m.komponen.length} komponennya dari konfigurasi?\n\nMesin dengan riwayat sensor atau alert tidak dapat dihapus agar data historis tetap terjaga.`
    : `Hapus komponen "${nama}" dari konfigurasi?\n\nKomponen dengan riwayat sensor atau alert tidak dapat dihapus agar data historis tetap terjaga.`;
  if (!window.confirm(peringatan)) return;

  setPesan('Menghapus data...', 'info');
  try {
    const url = new URL('../api/kelola_informasi_komponen.php', document.baseURI).toString();
    const payload = {
      action: aksi,
      building: g.nama,
      machine_name: m.nama
    };
    if (!hapusMesin) payload.id_komponen = String(c.id_komponen);
    const json = await mintaJson(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    if (!json.ok) throw new Error(json.err || 'API gagal menghapus informasi komponen');

    setPesan('Memperbarui daftar dari database...', 'info');
    await muatDataDariServer();
    if (PESAN_GAGAL_MEMUAT_DATA) {
      throw new Error(`Data terhapus, tetapi daftar gagal dimuat ulang: ${PESAN_GAGAL_MEMUAT_DATA}`);
    }

    tersimpan = muatKonfigurasi();
    kerja = salin(tersimpan);
    renderHierarki();
    setPesan(hapusMesin ? 'Mesin berhasil dihapus' : 'Komponen berhasil dihapus', 'ok');
    timerPesan = setTimeout(() => setPesan('', 'ok'), 3000);
  } catch (error) {
    console.error('Gagal menghapus informasi komponen:', error);
    const detail = error instanceof Error ? error.message : String(error);
    setPesan(`Gagal menghapus: ${detail}`, 'error');
  }
}

function tutupPengaturanKomponen(batalkan) {
  if (!komponenDipilih) return;
  if (batalkan && snapshotKomponen) {
    const { gi, mi, ci } = komponenDipilih;
    const c = kerja.gedung[gi].mesin[mi].komponen[ci];
    c.ambang_parameter = snapshotKomponen.ambang_parameter;
  }
  komponenDipilih = null;
  snapshotKomponen = null;
  dialogKomponen.close();
  renderHierarki();
}

function masalahKomponenAktif() {
  const { gi, mi, ci } = komponenDipilih;
  const m = kerja.gedung[gi].mesin[mi], c = m.komponen[ci];
  for (const k of indikatorKomponen(c)) {
    const [warning, critical] = c.ambang_parameter[k] || [null, null];
    const kosong = warning == null && critical == null;
    if (!kosong && (!Number.isFinite(warning) || !Number.isFinite(critical) || warning >= critical
      || (k === 'kelembapan' && (warning < 0 || critical > 100)))) {
      return `Isi batas Warning dan Critical ${definisiParameter(c, k).nama.toLowerCase()} dengan benar.`;
    }
  }
  return '';
}

panel.addEventListener('change', e => {
  const el = e.target;
  if (el.dataset.f !== 'mesin-tampil') return;
  const m = kerja.gedung[Number(el.dataset.g)].mesin[Number(el.dataset.m)];
  m.tampil = el.checked;
  perbarui();
});

panel.addEventListener('click', e => {
  const tombol = e.target.closest('[data-aksi]');
  if (tombol) {
    if (tombol.dataset.aksi === 'configure-component') {
      bukaPengaturanKomponen(Number(tombol.dataset.g), Number(tombol.dataset.m), Number(tombol.dataset.c));
      return;
    }
    if (['add-machine', 'add-component', 'rename-machine', 'rename-component'].includes(tombol.dataset.aksi)) {
      bukaEditorData(
        tombol.dataset.aksi,
        Number(tombol.dataset.g),
        Number(tombol.dataset.m),
        Number(tombol.dataset.c)
      );
      return;
    }
    if (['delete-machine', 'delete-component'].includes(tombol.dataset.aksi)) {
      hapusData(
        tombol.dataset.aksi,
        Number(tombol.dataset.g),
        Number(tombol.dataset.m),
        Number(tombol.dataset.c)
      );
      return;
    }
    if (tombol.dataset.aksi === 'toggle-machine') {
      toggleDaftarKomponen(tombol);
      return;
    }
  }

  if (e.target.closest('button, input, label, a, select, textarea')) return;
  const heading = e.target.closest('.machine-heading');
  if (heading) {
    const tombolDetail = heading.querySelector('[data-aksi="toggle-machine"]');
    if (tombolDetail) toggleDaftarKomponen(tombolDetail);
  }
});

function toggleDaftarKomponen(tombol) {
  const container = $(tombol.getAttribute('aria-controls'));
  if (!container) return;
  const buka = tombol.getAttribute('aria-expanded') !== 'true';
  tombol.setAttribute('aria-expanded', String(buka));
  tombol.innerHTML = 'Detail <span class="chevron" aria-hidden="true"></span>';
  container.hidden = !buka;
}

formEditor.addEventListener('submit', simpanEditorData);
dialogEditor.addEventListener('cancel', event => {
  if (saveEditor.disabled) {
    event.preventDefault();
    return;
  }
  editorContext = null;
});
$('record-editor-cancel').addEventListener('click', tutupEditorData);
$('record-editor-close').addEventListener('click', tutupEditorData);

dialogSensors.addEventListener('input', e => {
  const el = e.target;
  if (!komponenDipilih || !el.dataset.f) return;
  const { gi, mi, ci } = komponenDipilih;
  const c = kerja.gedung[gi].mesin[mi].komponen[ci];
  if (el.dataset.f === 'parameter-ambang') {
    const nilai = el.value === '' ? null : Number(el.value);
    c.ambang_parameter[el.dataset.k][Number(el.dataset.i)] = nilai;
  }
  const invalid = masalahKomponenAktif();
  dialogMessage.textContent = invalid;
  dialogMessage.className = `dialog-message${invalid ? ' is-error' : ''}`;
});

dialogKomponen.addEventListener('cancel', e => {
  e.preventDefault();
  tutupPengaturanKomponen(true);
});

$('component-dialog-cancel').addEventListener('click', () => tutupPengaturanKomponen(true));
$('component-dialog-close').addEventListener('click', () => tutupPengaturanKomponen(true));

$('component-settings-form').addEventListener('submit', async e => {
  e.preventDefault();
  const masalah = masalahKomponenAktif();
  if (masalah) {
    dialogMessage.textContent = masalah;
    dialogMessage.className = 'dialog-message is-error';
    return;
  }
  const tombol = $('component-dialog-save');
  tombol.disabled = true;
  dialogMessage.textContent = 'Menyimpan pengaturan...';
  dialogMessage.className = 'dialog-message';
  try {
    await simpanAmbangKeServer(kerja);
    simpanKonfigurasi(kerja);
    tersimpan = salin(kerja);
    komponenDipilih = null;
    snapshotKomponen = null;
    dialogKomponen.close();
    renderHierarki();
    setPesan('Pengaturan komponen berhasil disimpan', 'ok');
    timerPesan = setTimeout(() => setPesan('', 'ok'), 3000);
  } catch (err) {
    console.error('Gagal menyimpan konfigurasi ambang ke database:', err);
    dialogMessage.textContent = `Gagal menyimpan ke database: ${err instanceof Error ? err.message : String(err)}`;
    dialogMessage.className = 'dialog-message is-error';
  } finally {
    tombol.disabled = false;
  }
});

simpan.addEventListener('click', async () => {
  simpan.disabled = true;
  setPesan('Menyimpan perubahan...', 'info');
  try {
    await simpanAmbangKeServer(kerja);
    simpanKonfigurasi(kerja);
    tersimpan = salin(kerja);
    renderHierarki();
    setPesan('Perubahan tersimpan', 'ok');
    timerPesan = setTimeout(() => setPesan('', 'ok'), 2500);
  } catch (err) {
    console.error('Gagal menyimpan konfigurasi ke database:', err);
    perbarui();
    setPesan(`Gagal menyimpan ke database: ${err instanceof Error ? err.message : String(err)}`, 'error');
  }
});

async function mulaiKonfigurasi() {
  await muatDataDariServer();
  tersimpan = muatKonfigurasi();
  kerja = salin(tersimpan);
  renderHierarki();
  if (PESAN_GAGAL_MEMUAT_DATA) {
    setPesan('Data konfigurasi gagal dimuat. Periksa koneksi atau coba muat ulang halaman.', 'error');
  }
}

mulaiKonfigurasi().catch(error => {
  console.error('Gagal menginisialisasi halaman konfigurasi:', error);
  const message = 'Konfigurasi gagal dimuat. Coba muat ulang halaman atau hubungi admin.';
  setPesan(message, 'error');
  panel.innerHTML = `<article class="empty-settings"><h2>Konfigurasi gagal dimuat</h2><p>${esc(message)}</p></article>`;
});
