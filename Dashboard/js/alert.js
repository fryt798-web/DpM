const STATUS_PENANGANAN = ['Belum Ditangani', 'Sedang Ditangani', 'Telah Ditangani'];
const parameterAlert = new URLSearchParams(location.search);
const idAlert = Number(parameterAlert.get('id'));
const elemen = id => document.getElementById(id);
let alertTerpilih;
let timerDurasi;
let jendelaAlert = 'default';
let nomorPermintaanAlert = 0;
const NS_SVG = 'http://www.w3.org/2000/svg';

window.addEventListener('pagehide', event => {
  if (event.persisted) return;
  window.clearInterval(timerDurasi);
});

function badgePenanganan(status) {
  if (status === 'Sedang Ditangani') return 'is-in-progress';
  if (status === 'Telah Ditangani') return 'is-completed';
  return 'is-pending';
}

document.querySelectorAll('[data-alert-window]').forEach(button => {
  button.addEventListener('click', () => {
    if (button.dataset.alertWindow === jendelaAlert) return;
    const requestedWindow = button.dataset.alertWindow;
    muatAlert(requestedWindow).catch(error => {
      if (requestedWindow !== jendelaAlert) return;
      elemen('alert-page-message').textContent =
        `Gagal memuat rentang grafik: ${error instanceof Error ? error.message : String(error)}`;
    });
  });
});

function formatNilai(nilai, desimal, satuan) {
  return nilai == null ? '-' : `${Number(nilai).toFixed(desimal)} ${satuan}`;
}

function definisiIndikator(indikator) {
  const daftar = {
    suhu: { nama: 'Suhu', satuan: '°C', desimal: 0 },
    getaran: { nama: 'Getaran', satuan: 'mm/s', desimal: 1 },
    suhu_panel: { nama: 'Suhu Panel', satuan: '°C', desimal: 1 },
    suhu_motor: { nama: 'Suhu Motor', satuan: '°C', desimal: 1 },
    kelembapan: { nama: 'Kelembapan', satuan: '% RH', desimal: 1 },
    getaran_x: { nama: 'Getaran Sumbu X', satuan: 'mm/s', desimal: 2 },
    getaran_y: { nama: 'Getaran Sumbu Y', satuan: 'mm/s', desimal: 2 },
    getaran_z: { nama: 'Getaran Sumbu Z', satuan: 'mm/s', desimal: 2 },
    perpindahan_x: { nama: 'Perpindahan Sumbu X', satuan: 'µm', desimal: 3 },
    perpindahan_y: { nama: 'Perpindahan Sumbu Y', satuan: 'µm', desimal: 3 },
    perpindahan_z: { nama: 'Perpindahan Sumbu Z', satuan: 'µm', desimal: 3 }
  };
  return daftar[indikator] || daftar.getaran;
}

function isiAlert(alert) {
  alertTerpilih = alert;
  const definisi = definisiIndikator(alert.indikator);
  const indikator = definisi.nama;
  const satuan = definisi.satuan;
  const desimal = definisi.desimal;
  const severity = alert.status_terakhir === 'critical' ? 'critical' : 'warning';
  elemen('alert-location').textContent = alert.gedung || '-';
  elemen('alert-machine').textContent = alert.nama_mesin || '-';
  elemen('alert-component').textContent = alert.nama_komponen || '-';
  elemen('alert-component-id').textContent = alert.id_komponen;
  elemen('alert-parameter').textContent = `${indikator} · ${severity.toUpperCase()}`;
  elemen('alert-trigger-value').textContent = formatNilai(alert.nilai_pemicu, desimal, satuan);
  elemen('alert-current').textContent = formatNilai(alert.nilai, desimal, satuan);
  elemen('alert-peak').textContent = formatNilai(alert.nilai_tertinggi, desimal, satuan);
  elemen('alert-peak-time').textContent = alert.waktu_puncak || '-';
  elemen('alert-threshold').textContent =
    `${formatNilai(alert.ambang_warning, desimal, satuan)} / ${formatNilai(alert.ambang_critical, desimal, satuan)}`;
  const escalation = alert.status_terakhir === 'critical'
    && alert.waktu_update_db
    && alert.waktu_update_db > alert.waktu_mulai_db
    ? `Critical pada ${alert.waktu_update || alert.waktu_update_db}`
    : 'Belum ada eskalasi yang tercatat';
  elemen('alert-escalation').textContent = escalation;
  elemen('alert-start').textContent = alert.waktu_mulai || '-';
  elemen('alert-updated').textContent = alert.waktu_update || '-';
  elemen('alert-finished').textContent = alert.waktu_selesai || 'Masih aktif';
  elemen('trend-title').textContent = 'Riwayat seluruh sensor komponen';
  elemen('handling-updated').textContent = alert.status_diperbarui
    ? `Status terakhir diperbarui: ${alert.status_diperbarui}`
    : 'Status terakhir diperbarui: -';

  const badgeSeverity = elemen('alert-severity');
  badgeSeverity.className = `status-badge is-${severity}`;
  badgeSeverity.textContent = severity.toUpperCase();

  const status = STATUS_PENANGANAN.includes(alert.status_penanganan)
    ? alert.status_penanganan
    : STATUS_PENANGANAN[0];
  elemen('handling-status').value = status;
  const badgeHandling = elemen('handling-current');
  badgeHandling.className = `handling-badge ${badgePenanganan(status)}`;
  badgeHandling.textContent = status;
  elemen('alert-detail').hidden = false;
  perbaruiDurasi();
  if (!timerDurasi) timerDurasi = setInterval(perbaruiDurasi, 1000);
}

function aturNavigasiKembali() {
  if (parameterAlert.get('kembali') !== 'rincian') return;

  const query = new URLSearchParams();
  ['gedung', 'mesin', 'id_komponen', 'rentang', 'tanggal_mulai', 'tanggal_akhir', 'alert', 'daftar_alert']
    .forEach(key => {
      const value = parameterAlert.get(key);
      if (value) query.set(key, value);
    });
  const suffix = query.toString();
  const link = elemen('alert-back-link');
  link.href = `rincian.html${suffix ? `?${suffix}` : ''}`;
  link.textContent = 'Kembali ke Rincian';
}

function formatDurasi(ms) {
  let detik = Math.max(0, Math.floor(ms / 1000));
  const hari = Math.floor(detik / 86400);
  detik %= 86400;
  const jam = Math.floor(detik / 3600);
  detik %= 3600;
  const menit = Math.floor(detik / 60);
  detik %= 60;
  const bagian = [];
  if (hari) bagian.push(`${hari} hari`);
  if (jam || hari) bagian.push(`${jam} jam`);
  if (menit || jam || hari) bagian.push(`${menit} mnt`);
  bagian.push(`${detik} dtk`);
  return bagian.join(' ');
}

function waktuISO(iso) {
  if (!iso) return null;
  const waktu = new Date(iso);
  return Number.isNaN(waktu.getTime()) ? null : waktu;
}

function perbaruiDurasi() {
  if (!alertTerpilih) return;
  const mulai = waktuISO(alertTerpilih.waktu_mulai_iso);
  const selesai = waktuISO(alertTerpilih.waktu_selesai_iso);
  elemen('alert-duration').textContent = mulai
    ? formatDurasi((selesai || new Date()).getTime() - mulai.getTime())
    : '-';
}

function elemenSvg(tag, atribut = {}, teks = '') {
  const node = document.createElementNS(NS_SVG, tag);
  Object.entries(atribut).forEach(([nama, nilai]) => node.setAttribute(nama, String(nilai)));
  if (teks) node.textContent = teks;
  return node;
}

function jamPendek(iso) {
  const waktu = waktuISO(iso);
  return waktu
    ? waktu.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false })
    : '-';
}

function gambarTren(data) {
  const wadah = elemen('alert-trend-chart');
  wadah.replaceChildren();
  const rentang = elemen('trend-range');
  const charts = Array.isArray(data?.charts) ? data.charts : [];
  const awal = waktuISO(data?.range?.start);
  const akhir = waktuISO(data?.range?.end);
  const waktuData = charts.flatMap(chart =>
    (Array.isArray(chart.series) ? chart.series : []).flatMap(sensor =>
      (Array.isArray(sensor.points) ? sensor.points : [])
        .filter(point => point.nilai !== null && point.nilai !== undefined
          && Number.isFinite(Number(point.nilai)) && waktuISO(point.waktu))
        .map(point => waktuISO(point.waktu).getTime())
    )
  );
  const rentangData = PMChartTime.domain(waktuData, awal?.getTime(), akhir?.getTime());
  if (rentangData.dataStart !== null) {
    const ticksRentang = PMChartTime.ticks(rentangData.start, rentangData.end, 2);
    const durasiData = rentangData.dataEnd - rentangData.dataStart;
    rentang.textContent = `Data: ${PMChartTime.formatTick(rentangData.dataStart, durasiData, ticksRentang.interval)} – ${PMChartTime.formatTick(rentangData.dataEnd, durasiData, ticksRentang.interval)}`;
  } else {
    rentang.textContent = awal && akhir ? `${jamPendek(data.range.start)} – ${jamPendek(data.range.end)}` : 'Rentang kejadian';
  }

  if (!charts.length) {
    const kosong = document.createElement('p');
    kosong.className = 'trend-empty-message';
    kosong.textContent = 'Tidak ada parameter sensor yang terdeteksi untuk komponen ini.';
    wadah.append(kosong);
    return;
  }

  const availableWidth = wadah.clientWidth || 720;
  const chartWidth = Math.max(340, Math.min(1400, availableWidth - 24));

  charts.forEach(chart => {
    const kartu = document.createElement('section');
    kartu.className = 'sensor-trend';
    const judul = document.createElement('h3');
    judul.textContent = `${chart.title} (${chart.unit})`;
    const svg = elemenSvg('svg', {
      viewBox: `0 0 ${chartWidth} 420`,
      role: 'group',
      'aria-label': `Grafik ${chart.title} (${chart.unit}) selama rentang alert`
    });
    const plotScroll = document.createElement('div');
    plotScroll.className = 'sensor-trend-plot';
    const tooltip = document.createElement('div');
    tooltip.className = 'trend-point-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    const legenda = document.createElement('div');
    legenda.className = 'trend-legend';
    const pointDetails = new WeakMap();
    const pointElements = [];
    const tampilkanTooltip = (marker, clientX, clientY, pinned) => {
      const detail = pointDetails.get(marker);
      if (!detail) return;

      if (tooltip.dataset.pointId !== marker.dataset.pointId) {
        const label = document.createElement('strong');
        label.textContent = detail.label;
        const waktu = document.createElement('span');
        waktu.textContent = `Waktu: ${detail.waktu}`;
        const nilai = document.createElement('span');
        nilai.className = 'trend-point-tooltip-value';
        nilai.textContent = `Nilai: ${detail.nilai}`;
        tooltip.replaceChildren(label, waktu, nilai);
        if (detail.level) {
          const violation = document.createElement('span');
          violation.className = `trend-point-tooltip-violation is-${detail.level}`;
          violation.textContent = `Pelanggaran ambang: ${detail.level.toUpperCase()}`;
          tooltip.append(violation);
        }
        if (detail.ambang) {
          const ambang = document.createElement('span');
          ambang.className = 'trend-point-tooltip-thresholds';
          ambang.textContent = detail.ambang;
          tooltip.append(ambang);
        }
        tooltip.dataset.pointId = marker.dataset.pointId;
      }

      tooltip.dataset.pinned = String(pinned);
      tooltip.hidden = false;
      const bounds = plotScroll.getBoundingClientRect();
      const x = clientX - bounds.left + plotScroll.scrollLeft;
      const y = clientY - bounds.top + plotScroll.scrollTop;
      const left = Math.max(8, Math.min(
        x - tooltip.offsetWidth / 2,
        plotScroll.clientWidth - tooltip.offsetWidth - 8
      ));
      const abovePoint = y - tooltip.offsetHeight - 12;
      const top = abovePoint >= 8
        ? abovePoint
        : Math.min(y + 12, plotScroll.clientHeight - tooltip.offsetHeight - 8);
      tooltip.style.left = `${left}px`;
      tooltip.style.top = `${Math.max(8, top)}px`;
    };
    const sembunyikanTooltip = () => {
      tooltip.hidden = true;
      tooltip.dataset.pinned = 'false';
    };
    const titikDariEvent = target =>
      target instanceof Element ? target.closest('.trend-point') : null;

    const seri = (Array.isArray(chart.series) ? chart.series : []).map(sensor => ({
      ...sensor,
      points: (Array.isArray(sensor.points) ? sensor.points : [])
        .filter(point => point.nilai !== null && point.nilai !== undefined
          && Number.isFinite(Number(point.nilai)) && waktuISO(point.waktu))
        .map(point => ({
          ...point,
          time: waktuISO(point.waktu).getTime(),
          value: Number(point.nilai)
        }))
    }));
    const semuaTitik = seri.flatMap(sensor => sensor.points);
    const rentangGrafik = PMChartTime.domain(
      semuaTitik.map(point => point.time),
      awal?.getTime(),
      akhir?.getTime()
    );
    const minWaktu = awal?.getTime() ?? rentangGrafik.start;
    const maxWaktu = akhir?.getTime() ?? rentangGrafik.end;
    const thresholds = seri.flatMap(sensor => [
      sensor.warning == null ? null : { sensor, name: 'Warning', value: Number(sensor.warning), color: '#d97706', dash: '6 4' },
      sensor.critical == null ? null : { sensor, name: 'Critical', value: Number(sensor.critical), color: '#dc2626', dash: '2 3' }
    ]).filter(item => item && Number.isFinite(item.value));
    const values = [
      ...semuaTitik.map(point => Number(point.nilai)),
      ...thresholds.map(item => item.value)
    ];
    let minValue = values.length ? values.reduce((minimum, value) => Math.min(minimum, value), Infinity) : 0;
    let maxValue = values.length ? values.reduce((maximum, value) => Math.max(maximum, value), -Infinity) : 1;
    const valueRange = Math.max(1, maxValue - minValue);
    minValue -= valueRange * 0.1;
    maxValue += valueRange * 0.1;

    const left = 76, right = chartWidth - 24, top = 28, bottom = 296;
    const timeRange = Math.max(1, maxWaktu - minWaktu);
    const scaleX = time => left + ((time - minWaktu) / timeRange) * (right - left);
    const scaleY = value => bottom - ((value - minValue) / (maxValue - minValue)) * (bottom - top);
    const decimals = Math.max(0, ...seri.map(sensor => Number(sensor.decimals) || 0));

    for (let i = 0; i <= 4; i++) {
      const y = top + ((bottom - top) * i) / 4;
      const label = maxValue - ((maxValue - minValue) * i) / 4;
      svg.append(
        elemenSvg('line', { x1: left, x2: right, y1: y, y2: y, class: 'trend-grid' }),
        elemenSvg('text', { x: left - 8, y: y + 4, 'text-anchor': 'end', class: 'trend-axis-label' }, label.toFixed(decimals))
      );
    }

    const maximumTicks = timeRange <= 35 * 60 * 1000 ? 24
      : timeRange <= 2 * 60 * 60 * 1000 ? 12 : 8;
    const ticksWaktu = PMChartTime.ticks(minWaktu, maxWaktu, maximumTicks);
    ticksWaktu.values.forEach((time, index) => {
      const x = scaleX(time);
      const baseline = 407;
      svg.append(
        elemenSvg('line', { x1: x, x2: x, y1: top, y2: bottom, class: 'trend-grid' }),
        elemenSvg('text', {
          x, y: baseline, transform: `rotate(-90 ${x} ${baseline})`,
          'text-anchor': 'start', class: 'trend-axis-label'
        },
          PMChartTime.formatTick(time, timeRange, ticksWaktu.interval))
      );
    });

    const alertStartTime = waktuISO(data?.range?.alert_start)?.getTime();
    const escalationTime = waktuISO(data?.range?.escalation_at)?.getTime();
    [
      { time: alertStartTime, label: 'Alert dimulai', className: 'alert-start-marker' },
      { time: escalationTime, label: 'Eskalasi Critical', className: 'alert-escalation-marker' }
    ].forEach(marker => {
      if (!Number.isFinite(marker.time) || marker.time < minWaktu || marker.time > maxWaktu) return;
      const x = scaleX(marker.time);
      svg.append(
        elemenSvg('line', {
          x1: x, x2: x, y1: top, y2: bottom,
          class: `trend-event-marker ${marker.className}`
        }),
        elemenSvg('text', {
          x: Math.min(right - 4, x + 5), y: top + 12,
          class: 'trend-event-label'
        }, marker.label)
      );
    });

    thresholds.forEach(item => {
      const y = scaleY(item.value);
      svg.append(elemenSvg('line', {
        x1: left, x2: right, y1: y, y2: y,
        class: 'trend-threshold', stroke: item.color, 'stroke-dasharray': item.dash
      }));
    });

    seri.forEach(sensor => {
      const color = sensor.warna || '#2563eb';
      const points = sensor.points.map(point => ({
        time: point.time,
        x: scaleX(point.time),
        y: scaleY(point.value),
        source: point
      }));
      PMChartTime.splitSegments(points).filter(segment => segment.length > 1).forEach(segment => {
        svg.append(elemenSvg('polyline', {
          points: segment.map(point => `${point.x.toFixed(1)},${point.y.toFixed(1)}`).join(' '),
          class: 'trend-line',
          stroke: color
        }));
      });
      points.forEach(point => {
        const violationLevel = point.source.level;
        const marker = elemenSvg('circle', {
          cx: point.x.toFixed(1),
          cy: point.y.toFixed(1),
          r: violationLevel ? 2.5 : 1.5,
          fill: color,
          class: `trend-point${violationLevel ? ` is-${violationLevel}` : ''}`
        });
        const sensorLabel = sensor.label || chart.title;
        const timeLabel = PMChartTime.formatPoint(point.source.time);
        const valueLabel = `${point.source.value.toFixed(decimals)} ${chart.unit}`;
        const thresholdLabels = [
          sensor.warning == null ? null : `Warning ${Number(sensor.warning).toFixed(decimals)} ${chart.unit}`,
          sensor.critical == null ? null : `Critical ${Number(sensor.critical).toFixed(decimals)} ${chart.unit}`
        ].filter(Boolean);
        marker.setAttribute('tabindex', '-1');
        marker.setAttribute('role', 'img');
        marker.setAttribute('aria-label', `${sensorLabel}, ${timeLabel}, ${valueLabel}${violationLevel ? `, pelanggaran ${violationLevel}` : ''}`);
        marker.dataset.pointId = String(pointElements.length);
        pointDetails.set(marker, {
          time: point.source.time,
          label: sensorLabel,
          waktu: timeLabel,
          nilai: valueLabel,
          level: violationLevel,
          ambang: thresholdLabels.length ? `Ambang: ${thresholdLabels.join(' · ')}` : ''
        });
        pointElements.push(marker);
        svg.append(marker);
      });

      const thresholdText = [
        sensor.warning == null ? null : `W ${sensor.warning}`,
        sensor.critical == null ? null : `C ${sensor.critical}`
      ].filter(Boolean).join(' · ');
      tambahLegenda(legenda, `${sensor.label}${thresholdText ? ` (${thresholdText})` : ''}`, color);
    });
    if (thresholds.length) {
      tambahLegenda(legenda, 'Warning', '#d97706', '6 4');
      tambahLegenda(legenda, 'Critical', '#dc2626', 'dotted');
    }

    pointElements.sort((a, b) => pointDetails.get(a).time - pointDetails.get(b).time);
    if (pointElements.length) {
      pointElements[0].setAttribute('tabindex', '0');
      svg.addEventListener('keydown', event => {
        if (!['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp'].includes(event.key)) return;
        const currentIndex = pointElements.indexOf(event.target);
        if (currentIndex < 0) return;
        const direction = event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 1;
        const nextIndex = Math.max(0, Math.min(pointElements.length - 1, currentIndex + direction));
        if (nextIndex === currentIndex) return;
        event.preventDefault();
        event.target.setAttribute('tabindex', '-1');
        pointElements[nextIndex].setAttribute('tabindex', '0');
        pointElements[nextIndex].focus();
      });
    }

    svg.addEventListener('pointerover', event => {
      const marker = titikDariEvent(event.target);
      if (!marker || event.pointerType === 'touch') return;
      tooltip.dataset.pinned = 'false';
      tampilkanTooltip(marker, event.clientX, event.clientY, false);
    });
    svg.addEventListener('pointermove', event => {
      const marker = titikDariEvent(event.target);
      if (!marker || event.pointerType === 'touch') return;
      tampilkanTooltip(marker, event.clientX, event.clientY, false);
    });
    svg.addEventListener('pointerout', event => {
      if (!titikDariEvent(event.target) || tooltip.dataset.pinned === 'true') return;
      sembunyikanTooltip();
    });
    svg.addEventListener('pointerdown', event => {
      const marker = titikDariEvent(event.target);
      if (marker) {
        tampilkanTooltip(marker, event.clientX, event.clientY, event.pointerType === 'touch');
      } else {
        sembunyikanTooltip();
      }
    });
    svg.addEventListener('focusin', event => {
      const marker = titikDariEvent(event.target);
      if (!marker) return;
      const bounds = marker.getBoundingClientRect();
      tampilkanTooltip(marker, bounds.left + bounds.width / 2, bounds.top + bounds.height / 2, true);
    });
    svg.addEventListener('focusout', event => {
      if (!titikDariEvent(event.target) || titikDariEvent(event.relatedTarget)) return;
      sembunyikanTooltip();
    });

    if (!semuaTitik.length) {
      svg.append(elemenSvg('text', {
        x: (left + right) / 2, y: 120, 'text-anchor': 'middle', class: 'trend-empty'
      }, 'Tidak ada pembacaan pada rentang kejadian.'));
    }
    plotScroll.append(svg, tooltip);
    const header = document.createElement('div');
    header.className = 'sensor-trend-heading';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'sensor-trend-toggle';
    toggle.textContent = 'Sembunyikan grafik';
    toggle.setAttribute('aria-expanded', 'true');
    toggle.addEventListener('click', () => {
      const visible = toggle.getAttribute('aria-expanded') === 'true';
      toggle.setAttribute('aria-expanded', String(!visible));
      toggle.textContent = visible ? 'Tampilkan grafik' : 'Sembunyikan grafik';
      plotScroll.hidden = visible;
      legenda.hidden = visible;
    });
    header.append(judul, toggle);
    kartu.append(header, plotScroll, legenda);
    wadah.append(kartu);
  });
}

function tambahLegenda(container, labelText, warna, pola = '') {
  const itemLegenda = document.createElement('span');
  itemLegenda.className = 'trend-legend-item';
  const penanda = document.createElement('span');
  penanda.className = 'trend-legend-color';
  penanda.style.borderTopColor = warna;
  penanda.style.borderTopStyle = pola === 'dotted' ? 'dotted' : pola ? 'dashed' : 'solid';
  const label = document.createElement('span');
  label.textContent = labelText;
  itemLegenda.append(penanda, label);
  container.append(itemLegenda);
}

function isiRiwayat(riwayat) {
  const daftar = elemen('handling-history');
  daftar.replaceChildren();
  if (!riwayat.length) {
    const item = document.createElement('li');
    item.textContent = 'Belum ada perubahan status.';
    daftar.append(item);
    return;
  }

  riwayat.forEach(perubahan => {
    const item = document.createElement('li');
    const status = document.createElement('strong');
    status.textContent = perubahan.status_sebelum
      ? `${perubahan.status_sebelum} → ${perubahan.status_sesudah}`
      : perubahan.status_sesudah;
    const waktu = document.createElement('time');
    waktu.textContent = perubahan.waktu_perubahan;
    item.append(status, waktu);
    daftar.append(item);
  });
}

async function muatAlert(window = jendelaAlert) {
  jendelaAlert = window;
  const requestNumber = ++nomorPermintaanAlert;
  document.querySelectorAll('[data-alert-window]').forEach(button => {
    const selected = button.dataset.alertWindow === jendelaAlert;
    button.classList.toggle('is-selected', selected);
    button.setAttribute('aria-pressed', String(selected));
  });
  const json = await mintaJson(
    `../api/alert.php?id=${encodeURIComponent(idAlert)}&window=${encodeURIComponent(jendelaAlert)}`
  );
  if (requestNumber !== nomorPermintaanAlert) return;
  if (!json.ok || !json.alert || !Array.isArray(json.riwayat)
    || !json.tren_sensor || !Array.isArray(json.tren_sensor.charts)
  ) {
    throw new Error(json.err || 'Format respons detail alert tidak valid');
  }
  isiAlert(json.alert);
  isiRiwayat(json.riwayat);
  gambarTren(json.tren_sensor);
  elemen('alert-page-message').textContent = `Alert #${json.alert.id_alert} · ${json.alert.status_penanganan}`;
}

elemen('handling-form').addEventListener('submit', async event => {
  event.preventDefault();
  if (!alertTerpilih) return;

  const tombol = elemen('handling-save');
  const pesan = elemen('handling-message');
  tombol.disabled = true;
  pesan.className = 'form-message';
  pesan.textContent = 'Menyimpan status...';
  try {
    const json = await mintaJson('../api/alert.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id_alert: idAlert,
        status_penanganan: elemen('handling-status').value
      })
    });
    if (!json.ok || !json.alert) {
      throw new Error(json.err || 'Format respons pembaruan status alert tidak valid');
    }
    await muatAlert();
    pesan.textContent = 'Status penanganan berhasil diperbarui.';
  } catch (error) {
    pesan.className = 'form-message is-error';
    pesan.textContent = `Gagal menyimpan status: ${error instanceof Error ? error.message : String(error)}`;
  } finally {
    tombol.disabled = false;
  }
});

aturNavigasiKembali();

if (!Number.isInteger(idAlert) || idAlert < 1) {
  elemen('alert-page-message').textContent = 'ID alert tidak valid.';
} else {
  muatAlert().catch(error => {
    elemen('alert-page-message').textContent =
      `Gagal memuat detail alert: ${error instanceof Error ? error.message : String(error)}`;
  });
}
