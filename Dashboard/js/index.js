// Daftar menu: [nama, file halaman (null = belum dibuat), hash di alamat]
const PAGES = [
  ['Dashboard', 'halaman/dashboard.html', ''],
  ['Rincian Data', 'halaman/rincian.html', 'rincian'],
  ['Konfigurasi', 'halaman/konfigurasi.html', 'konfigurasi'],
];
const rincianPageIndex = PAGES.findIndex(([, , hash]) => hash === 'rincian');

const ICON_ENTER = 'M2 6V2h4M10 2h4v4M14 10v4h-4M6 14H2v-4';
const ICON_EXIT = 'M6 2v4H2M14 6h-4V2M10 14v-4h4M2 10h4v4';
const TOAST_MS = 3000;

const frame = document.getElementById('frame');
const stage = document.getElementById('stage');
const menu = document.getElementById('menu');
const toast = document.getElementById('toast');
const fullscreenBtn = document.getElementById('fullscreen-btn');
const fullscreenIcon = document.getElementById('fullscreen-icon');

/* ---------- Menu ---------- */

menu.innerHTML = PAGES
  .map(([name]) => `<button type="button" class="menu-item">${name}</button>`)
  .join('');
const items = [...menu.children];

function placeholder(name) {
  return `<body style="margin:0;height:100vh;display:grid;place-items:center;font-family:Arial,sans-serif;background:#faf9f5;color:#4b5563">
    <div style="text-align:center"><h2 style="margin:0 0 6px;color:#111827">${name}</h2><p style="margin:0">Halaman ini belum dibuat.</p></div></body>`;
}

function openPage(index) {
  const [name, src, hash] = PAGES[index];
  const activePage = PAGES.findIndex(([, , currentHash]) =>
    currentHash && location.hash === `#${currentHash}`);
  if (activePage === rincianPageIndex && index !== activePage) {
    try {
      sessionStorage.removeItem('filter_rincian');
      sessionStorage.removeItem('zoom_rincian');
    } catch (error) {
      console.error('Gagal menghapus state Menu Rincian sebelum navigasi:', error);
    }
  }

  items.forEach((item, i) => item.classList.toggle('is-active', i === index));

  if (src) {
    frame.removeAttribute('srcdoc');
    const pageUrl = new URL(src, document.baseURI);
    pageUrl.searchParams.set('v', '20261203-11');
    frame.src = pageUrl.toString();
  } else {
    frame.srcdoc = placeholder(name);
  }
  history.replaceState(null, '', hash ? `#${hash}` : location.pathname);
}

items.forEach((item, i) => item.addEventListener('click', () => openPage(i)));

const fromHash = PAGES.findIndex(([, , hash]) => hash && location.hash === `#${hash}`);
openPage(Math.max(fromHash, 0));

/* ---------- Layar penuh (hanya area halaman, menu disembunyikan) ---------- */

fullscreenBtn.addEventListener('click', () => {
  if (document.fullscreenElement) document.exitFullscreen();
  else stage.requestFullscreen();
});

document.addEventListener('fullscreenchange', () => {
  const active = Boolean(document.fullscreenElement);
  const label = active ? 'Keluar layar penuh' : 'Layar penuh';

  fullscreenIcon.setAttribute('d', active ? ICON_EXIT : ICON_ENTER);
  fullscreenBtn.setAttribute('aria-label', label);
  fullscreenBtn.title = label;

  if (active) {
    toast.classList.add('is-visible');
    setTimeout(() => toast.classList.remove('is-visible'), TOAST_MS);
  }
});
