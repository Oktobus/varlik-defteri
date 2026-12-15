/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * DETAYLI ANALİZ SAYFASI — grafikler ve varlık seçicisi
 *
 * Veriler #an-data JSON bloğundan okunur (CSP uyumlu; satır içi script yok).
 * portfoy.js'ten bağımsızdır; bu sayfada modal/form mantığı yoktur.
 */
document.addEventListener('DOMContentLoaded', () => {

  let AN = {};
  const dataEl = document.getElementById('an-data');
  if (dataEl) {
    try { AN = JSON.parse(dataEl.textContent); } catch (e) { AN = {}; }
  }

  /* ---------- Filtre: seçim değişince formu gönder ---------- */
  const filtre = document.querySelector('[data-an-filtre]');
  if (filtre) {
    filtre.querySelectorAll('select, input[type="checkbox"]').forEach(el => {
      el.addEventListener('change', () => filtre.submit());
    });
  }

  if (!window.Chart) return;

  const fmt  = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmt0 = new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 0 });
  const sembol = AN.anaSembol || '';

  Chart.defaults.font.family = "'Inter', -apple-system, sans-serif";
  Chart.defaults.font.size = 11;
  Chart.defaults.color = '#626B7C';
  Chart.defaults.borderColor = '#ECEEF2';
  Chart.defaults.plugins.legend.labels.boxWidth = 12;
  Chart.defaults.plugins.legend.labels.boxHeight = 12;

  function doughnutTooltip(ctx) {
    const toplam = ctx.dataset.data.reduce((a, b) => a + b, 0);
    const pay = toplam > 0 ? (ctx.parsed / toplam * 100).toFixed(1) : '0';
    return ' ' + ctx.label + ': ' + fmt.format(ctx.parsed) + ' ' + sembol + ' (%' + pay + ')';
  }

  /* --- Kategori değer dağılımı --- */
  const chKatDeger = document.getElementById('ch-an-katdeger');
  if (chKatDeger && AN.katDeger) {
    new Chart(chKatDeger, {
      type: 'doughnut',
      data: { labels: AN.katDeger.labels, datasets: [{ data: AN.katDeger.values, backgroundColor: AN.katDeger.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '58%',
        plugins: { legend: { position: 'right' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  }

  /* --- Kazanç kaynağı (yalnızca kâr getiren kategoriler) --- */
  const chKaynak = document.getElementById('ch-an-kaynak');
  if (chKaynak && AN.kaynak) {
    new Chart(chKaynak, {
      type: 'doughnut',
      data: { labels: AN.kaynak.labels, datasets: [{ data: AN.kaynak.values, backgroundColor: AN.kaynak.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '55%',
        plugins: { legend: { position: 'right' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  }

  /* --- Kategori katkısı: gerçekleşmemiş + gerçekleşen --- */
  const chKatki = document.getElementById('ch-an-katki');
  if (chKatki && AN.katki) {
    new Chart(chKatki, {
      type: 'bar',
      data: {
        labels: AN.katki.labels,
        datasets: [
          { label: 'Elde duran (gerçekleşmemiş)', data: AN.katki.acik,   backgroundColor: '#10192B', borderRadius: 3 },
          { label: 'Satışlardan (gerçekleşen)',   data: AN.katki.kapali, backgroundColor: '#0E9384', borderRadius: 3 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + sembol } } },
        scales: {
          y: { ticks: { callback: v => fmt0.format(v) }, grid: { color: c => c.tick.value === 0 ? '#9AA2B1' : '#ECEEF2' } }
        }
      }
    });
  }

  /* --- Varlık katkı sıralaması (yatay çubuk) --- */
  const chVarlik = document.getElementById('ch-an-varlik');
  if (chVarlik && AN.varlikKatki) {
    new Chart(chVarlik, {
      type: 'bar',
      data: {
        labels: AN.varlikKatki.labels,
        datasets: [{ label: 'Toplam katkı', data: AN.varlikKatki.values, backgroundColor: AN.varlikKatki.colors, borderRadius: 3 }]
      },
      options: {
        indexAxis: 'y',
        responsive: true, maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { label: ctx => ' ' + (ctx.parsed.x >= 0 ? '+' : '') + fmt.format(ctx.parsed.x) + ' ' + sembol } }
        },
        scales: {
          x: { ticks: { callback: v => fmt0.format(v) }, grid: { color: c => c.tick.value === 0 ? '#9AA2B1' : '#ECEEF2' } }
        }
      }
    });
  }

  /* --- Aylık işlem yoğunluğu --- */
  const chAylik = document.getElementById('ch-an-aylik');
  if (chAylik && AN.aylik) {
    new Chart(chAylik, {
      type: 'bar',
      data: {
        labels: AN.aylik.labels,
        datasets: [
          { label: 'Alış',  data: AN.aylik.alis,  backgroundColor: '#158A5A', borderRadius: 3 },
          { label: 'Satış', data: AN.aylik.satis, backgroundColor: '#C0293B', borderRadius: 3 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + ctx.parsed.y + ' işlem' } } },
        scales: {
          x: { stacked: true, ticks: { maxTicksLimit: 14, maxRotation: 0 } },
          y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }
        }
      }
    });
  }

  /* --- Ölçüt karşısında varlık bazında getiri (en fazla N seçilir) --- */
  const chOlcut = document.getElementById('ch-an-olcut');
  if (chOlcut && AN.olcut && AN.olcut.ids && AN.olcut.ids.length) {
    const O = AN.olcut;
    const maks = O.maks || 10;
    const secici = document.getElementById('olcut-secici');
    const sayacEl = document.getElementById('olcut-sayac');
    const uyariEl = document.getElementById('olcut-uyari');
    const kutular = secici ? Array.from(secici.querySelectorAll('[data-olcut-kutu]')) : [];

    function veriKur() {
      const sec = kutular.filter(k => k.checked).map(k => parseInt(k.value, 10));
      const idx = sec.map(id => O.ids.indexOf(id)).filter(i => i >= 0);
      return {
        labels: idx.map(i => O.labels[i]),
        values: idx.map(i => O.pct[i]),
        colors: idx.map(i => (O.pct[i] >= 0 ? '#158A5A' : '#C0293B'))
      };
    }

    const varsayilan = Array.isArray(O.varsayilan) ? O.varsayilan : O.ids.slice(0, maks);
    kutular.forEach(k => { k.checked = varsayilan.indexOf(parseInt(k.value, 10)) >= 0; });

    const d0 = veriKur();
    const grafik = new Chart(chOlcut, {
      type: 'bar',
      data: {
        labels: d0.labels,
        datasets: [{ label: (AN.olcutKod || 'ölçüt') + ' karşısında getiri', data: d0.values, backgroundColor: d0.colors, borderRadius: 3 }]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { label: ctx => ' ' + (ctx.parsed.y > 0 ? '+' : '') + fmt.format(ctx.parsed.y) + '% (' + (AN.olcutKod || '') + ' karşısında)' } }
        },
        scales: { y: { ticks: { callback: v => v + '%' }, grid: { color: c => c.tick.value === 0 ? '#9AA2B1' : '#ECEEF2' } } }
      }
    });

    function yenile() {
      const secSayi = kutular.filter(k => k.checked).length;
      if (sayacEl) sayacEl.textContent = String(secSayi);
      const dolu = secSayi >= maks;
      kutular.forEach(k => {
        k.disabled = dolu && !k.checked;
        const oge = k.closest('[data-olcut-oge]');
        if (oge) {
          oge.classList.toggle('secili', k.checked);
          oge.classList.toggle('kilitli', k.disabled);
        }
      });
      if (uyariEl) uyariEl.hidden = !dolu;
      const d = veriKur();
      grafik.data.labels = d.labels;
      grafik.data.datasets[0].data = d.values;
      grafik.data.datasets[0].backgroundColor = d.colors;
      grafik.update();
    }

    kutular.forEach(k => k.addEventListener('change', yenile));
    if (secici) {
      secici.querySelectorAll('[data-olcut-eylem]').forEach(btn => {
        btn.addEventListener('click', () => {
          const e = btn.dataset.olcutEylem;
          if (e === 'temizle') kutular.forEach(k => { k.checked = false; });
          if (e === 'buyuk')   kutular.forEach(k => { k.checked = varsayilan.indexOf(parseInt(k.value, 10)) >= 0; });
          yenile();
        });
      });
    }
    yenile();
  }
  /* =========================================================
   *  ZAMAN İÇİNDE PERFORMANS
   *  Veri #an-perf-data bloğundan gelir (CSP uyumlu). Endeksler sunucuda tam çözünürlükte,
   *  para girişi/çıkışından arındırılmış (zaman ağırlıklı getiri) hesaplanır; burada yalnızca
   *  seçilen aralığın başına göre yeniden tabanlanır, bu yüzden aralık değişimi anlıktır.
   * ========================================================= */
  (function performansBolumu() {
    const perfEl = document.getElementById('an-perf-data');
    const kok = document.getElementById('an-perf');
    if (!perfEl || !kok) return;
    let P = null;
    try { P = JSON.parse(perfEl.textContent); } catch (e) { return; }
    if (!P || !P.tarih || P.tarih.length < 2) return;

    const D = P.tarih, N = D.length;
    const RENK = { portfoy: '#0E9384', usd: '#2F6FED', altin: '#C99700', enf: '#C0293B', usdenf: '#7C3AED' };
    const EKSTRA = ['#7C3AED', '#E8590C', '#0EA5E9', '#DB2777'];
    const olcut = {};
    (P.olcutler || []).forEach(o => { olcut[o.key] = o; });
    const durum = {
      i0: 0, i1: N - 1,
      temel: new Set(['usd', 'altin', 'enf'].filter(k => olcut[k])),
      ekstra: [],               // [{key, renk}]
      katGizli: new Set(),
      varlikSec: (P.varliklar || []).slice(0, 5).map(v => v.id),
      alanMod: 'deger'
    };
    const MAKS_VARLIK = 8, MAKS_EKSTRA = 4;

    /* ---------- yardımcılar ---------- */
    const fmt1 = new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 1 });
    const pct = v => fmt.format(v) + '%';
    const isoTr = s => s ? s.slice(8, 10) + '.' + s.slice(5, 7) + '.' + s.slice(2, 4) : '';
    function el(tag, cls, text) {
      const e = document.createElement(tag);
      if (cls) e.className = cls;
      if (text !== undefined) e.textContent = text;
      return e;
    }
    function aralik() {
      let i0 = durum.i0, i1 = durum.i1;
      if (i1 - i0 < 1) { if (i1 < N - 1) i1 = i0 + 1; else i0 = Math.max(0, i1 - 1); }
      return [i0, i1];
    }
    function ilkDolu(arr, i0, i1) {
      for (let i = i0; i <= i1; i++) if (arr[i] !== null && arr[i] !== undefined && arr[i] > 0) return i;
      return -1;
    }
    /** arr'ı j0 noktasındaki değere göre % getiriye çevirir; aralık dışı/eksik = null */
    function yuzde(arr, j0, i0, i1) {
      const cikti = [];
      let taban = (j0 >= 0 && arr[j0] > 0) ? arr[j0] : null;
      if (taban === null) { const j = ilkDolu(arr, Math.max(j0, i0), i1); taban = j >= 0 ? arr[j] : null; }
      for (let i = i0; i <= i1; i++) {
        const v = arr[i];
        cikti.push(taban !== null && v !== null && v !== undefined && v > 0 ? (v / taban - 1) * 100 : null);
      }
      return cikti;
    }
    function sonDeger(arr) {
      for (let i = arr.length - 1; i >= 0; i--) if (arr[i] !== null && arr[i] !== undefined) return arr[i];
      return null;
    }
    function secili() {
      const l = [];
      ['usd', 'altin', 'enf', 'usdenf'].forEach(k => { if (olcut[k] && durum.temel.has(k)) l.push({ key: k, ad: olcut[k].ad, renk: RENK[k] }); });
      durum.ekstra.forEach(e => { if (olcut[e.key]) l.push({ key: e.key, ad: olcut[e.key].ad, renk: e.renk }); });
      return l;
    }

    /* ---------- ortak grafik ayarları ---------- */
    function temelOpt(ekstra) {
      return Object.assign({
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        elements: { point: { radius: 0, hoverRadius: 4 }, line: { tension: .15, borderWidth: 2 } },
        plugins: { legend: { position: 'bottom' }, tooltip: {} },
        scales: {
          x: { ticks: { maxTicksLimit: 8, maxRotation: 0, callback: function (v) { return isoTr(this.getLabelForValue(v)); } } },
          y: { ticks: { callback: v => fmt0.format(v) + '%' }, grid: { color: c => c.tick.value === 0 ? '#9AA2B1' : '#ECEEF2' } }
        }
      }, ekstra || {});
    }
    function yuzdeTooltip(ctx) {
      return ' ' + ctx.dataset.label + ': ' + (ctx.parsed.y > 0 ? '+' : '') + fmt.format(ctx.parsed.y) + '%';
    }
    function cizim(id, tur, opt) {
      const c = document.getElementById(id);
      if (!c) return null;
      return new Chart(c, { type: tur, data: { labels: [], datasets: [] }, options: opt });
    }

    const chAna = cizim('ch-perf-ana', 'line', (() => {
      const o = temelOpt(); o.plugins.tooltip.callbacks = { label: yuzdeTooltip }; return o;
    })());
    const chGoreli = cizim('ch-perf-goreli', 'line', (() => {
      const o = temelOpt(); o.plugins.tooltip.callbacks = { label: yuzdeTooltip };
      o.scales.y.ticks.callback = v => (v > 0 ? '+' : '') + fmt0.format(v) + '%'; return o;
    })());
    const chDeger = cizim('ch-perf-deger', 'line', (() => {
      const o = temelOpt();
      o.scales.y.ticks.callback = v => fmt0.format(v);
      o.plugins.tooltip.callbacks = { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + sembol };
      return o;
    })());
    const chReel = cizim('ch-perf-reel', 'line', (() => {
      const o = temelOpt();
      o.scales.y.ticks.callback = v => fmt0.format(v);
      o.plugins.tooltip.callbacks = { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + sembol };
      return o;
    })());
    const chDd = cizim('ch-perf-dd', 'line', (() => {
      const o = temelOpt(); o.plugins.legend = { display: false }; o.plugins.tooltip.callbacks = { label: yuzdeTooltip };
      o.scales.y.max = 0;
      o.scales.y.ticks.callback = v => (v === 0 ? '0' : fmt1.format(v)) + '%'; return o;
    })());
    const chKat = cizim('ch-perf-kat', 'line', (() => {
      const o = temelOpt(); o.plugins.tooltip.callbacks = { label: yuzdeTooltip }; return o;
    })());
    const chAlan = cizim('ch-perf-alan', 'line', (() => {
      const o = temelOpt();
      o.scales.y.stacked = true;
      o.plugins.tooltip.callbacks = { label: ctx => ' ' + ctx.dataset.label + ': ' + (durum.alanMod === 'pay' ? fmt.format(ctx.parsed.y) + '%' : fmt.format(ctx.parsed.y) + ' ' + sembol) };
      return o;
    })());
    const chVarlik = cizim('ch-perf-varlik', 'line', (() => {
      const o = temelOpt(); o.plugins.tooltip.callbacks = { label: yuzdeTooltip }; return o;
    })());

    const U = P.usd || null;
    const usdKod = P.usdKod || 'USD';
    const chUGetiri = U ? cizim('ch-usd-getiri', 'line', (() => {
      const o = temelOpt(); o.plugins.tooltip.callbacks = { label: yuzdeTooltip }; return o;
    })()) : null;
    const chUDeger = U ? cizim('ch-usd-deger', 'line', (() => {
      const o = temelOpt();
      o.scales.y.ticks.callback = v => fmt0.format(v);
      o.plugins.tooltip.callbacks = { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + usdKod };
      return o;
    })()) : null;
    const chUReel = (U && U.enf) ? cizim('ch-usd-reel', 'line', (() => {
      const o = temelOpt();
      o.scales.y.ticks.callback = v => fmt0.format(v);
      o.plugins.tooltip.callbacks = { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + usdKod };
      return o;
    })()) : null;

    const cizgi = (label, data, renk, ek) => Object.assign({
      label: label, data: data, borderColor: renk, backgroundColor: renk, spanGaps: false, fill: false
    }, ek || {});
    const alanRenk = (renk, a) => renk + a;

    /* ---------- özet kartları ---------- */
    function ozetCiz(labels, port, kiyaslar) {
      const kutu = document.getElementById('an-ozet');
      if (!kutu) return;
      kutu.textContent = '';
      const portSon = sonDeger(port);
      function kart(baslik, deger, alt, sinif) {
        const k = el('div', 'an-ozet-kart');
        k.appendChild(el('div', 'l', baslik));
        k.appendChild(el('div', 'v ' + (sinif || ''), deger));
        if (alt) k.appendChild(el('div', 's', alt));
        kutu.appendChild(k);
      }
      kart('Portföy getirisi', portSon === null ? '—' : (portSon >= 0 ? '+' : '') + pct(portSon),
        isoTr(labels[0]) + ' → ' + isoTr(labels[labels.length - 1]), portSon === null ? '' : (portSon >= 0 ? 'pos' : 'neg'));
      kiyaslar.forEach(k => {
        const s = sonDeger(k.veri);
        let alt = '';
        let sinif = '';
        if (s !== null && portSon !== null) {
          const goreli = ((1 + portSon / 100) / (1 + s / 100) - 1) * 100;
          alt = 'portföy ' + (goreli >= 0 ? '+' : '') + pct(goreli) + (goreli >= 0 ? ' önde' : ' geride');
          sinif = '';
        }
        kart(k.ad, s === null ? '—' : (s >= 0 ? '+' : '') + pct(s), alt, '');
      });
    }

    /* ---------- tüm grafikleri günceller ---------- */
    function guncelle() {
      const [i0, i1] = aralik();
      const etiket = D.slice(i0, i1 + 1);
      const j0 = ilkDolu(P.idx, i0, i1);
      const port = yuzde(P.idx, j0, i0, i1);
      const sel = secili();
      const kiyas = sel.map(s => ({ key: s.key, ad: s.ad, renk: s.renk, veri: yuzde(olcut[s.key].fiyat, j0, i0, i1), ham: olcut[s.key].fiyat }));

      ozetCiz(etiket, port, kiyas);

      /* A) getiri karşılaştırması */
      if (chAna) {
        const ds = [cizgi('Portföy', port, RENK.portfoy, { borderWidth: 3 })];
        kiyas.forEach(k => ds.push(cizgi(k.ad, k.veri, k.renk, { borderDash: (k.key === 'enf' || k.key === 'usdenf') ? [6, 4] : [] })));
        chAna.data.labels = etiket; chAna.data.datasets = ds; chAna.update('none');
      }

      /* B) göreli performans (alan) */
      if (chGoreli) {
        const base = j0 >= 0 ? j0 : i0;
        const ds = kiyas.map(k => {
          let b0 = (k.ham[base] > 0) ? k.ham[base] : null;
          if (b0 === null) { const jj = ilkDolu(k.ham, base, i1); b0 = jj >= 0 ? k.ham[jj] : null; }
          const p0 = (j0 >= 0) ? P.idx[j0] : null;
          const veri = [];
          for (let i = i0; i <= i1; i++) {
            const pv = P.idx[i], bv = k.ham[i];
            veri.push(p0 && b0 && pv > 0 && bv > 0 ? ((pv / p0) / (bv / b0) - 1) * 100 : null);
          }
          return cizgi(k.key === 'enf' ? 'Enflasyona göre (reel)' : (k.key === 'usdenf' ? 'Dolar enflasyonuna göre' : k.ad + ' karşısında'), veri, k.renk, { fill: 'origin', backgroundColor: alanRenk(k.renk, '26') });
        });
        chGoreli.data.labels = etiket; chGoreli.data.datasets = ds; chGoreli.update('none');
      }

      /* C) değer ve net yatırılan */
      if (chDeger) {
        chDeger.data.labels = etiket;
        chDeger.data.datasets = [
          cizgi('Portföy değeri', P.deger.slice(i0, i1 + 1), RENK.portfoy, { fill: 'origin', backgroundColor: alanRenk(RENK.portfoy, '30') }),
          cizgi('Net yatırılan', P.yatirilan.slice(i0, i1 + 1), '#10192B', { stepped: true, borderWidth: 2 })
        ];
        chDeger.update('none');
      }

      /* D) reel değer */
      if (chReel && olcut.enf) {
        const E = olcut.enf.fiyat;
        let eSon = null;
        for (let i = i1; i >= i0; i--) if (E[i] > 0) { eSon = E[i]; break; }
        const nom = [], reel = [];
        for (let i = i0; i <= i1; i++) {
          const v = P.deger[i];
          nom.push(v);
          reel.push(eSon && E[i] > 0 && v !== null ? v * eSon / E[i] : null);
        }
        chReel.data.labels = etiket;
        chReel.data.datasets = [
          cizgi('Nominal değer', nom, '#10192B'),
          cizgi('Dönem sonu parasıyla (reel)', reel, RENK.enf, { fill: '-1', backgroundColor: alanRenk(RENK.enf, '1F') })
        ];
        chReel.update('none');
      }

      /* H) zirveden düşüş */
      if (chDd) {
        let zirve = null;
        const dd = [];
        for (let i = i0; i <= i1; i++) {
          const v = P.idx[i];
          if (v === null || v === undefined || v <= 0 || j0 < 0 || i < j0) { dd.push(null); continue; }
          zirve = zirve === null ? v : Math.max(zirve, v);
          dd.push((v / zirve - 1) * 100);
        }
        chDd.data.labels = etiket;
        chDd.data.datasets = [cizgi('Zirveden düşüş', dd, '#C0293B', { fill: 'origin', backgroundColor: alanRenk('#C0293B', '30') })];
        chDd.update('none');
      }

      /* E) kategori performansı */
      if (chKat) {
        const ds = [cizgi('Portföy', port, RENK.portfoy, { borderWidth: 3, borderDash: [5, 4] })];
        (P.kategoriler || []).forEach(k => {
          if (durum.katGizli.has(k.id)) return;
          const j = ilkDolu(k.idx, i0, i1);
          ds.push(cizgi(k.ad, yuzde(k.idx, j, i0, i1), k.renk));
        });
        chKat.data.labels = etiket; chKat.data.datasets = ds; chKat.update('none');
      }

      /* F) kategori dağılımı (yığılmış alan) */
      if (chAlan) {
        const kats = (P.kategoriler || []).filter(k => k.deger.slice(i0, i1 + 1).some(v => v > 0));
        const topla = [];
        for (let i = i0; i <= i1; i++) {
          let t = 0; kats.forEach(k => { t += k.deger[i] || 0; }); topla.push(t);
        }
        const pay = durum.alanMod === 'pay';
        chAlan.data.labels = etiket;
        chAlan.data.datasets = kats.map(k => cizgi(k.ad,
          k.deger.slice(i0, i1 + 1).map((v, n) => pay ? (topla[n] > 0 ? (v || 0) / topla[n] * 100 : 0) : (v || 0)),
          k.renk, { fill: true, backgroundColor: alanRenk(k.renk, 'B3'), borderWidth: 1, stack: 'dagilim' }));
        chAlan.options.scales.y.max = pay ? 100 : undefined;
        chAlan.options.scales.y.ticks.callback = v => fmt0.format(v) + (pay ? '%' : '');
        chAlan.update('none');
      }

      /* G) varlık performansı */
      if (chVarlik) {
        const ds = [];
        durum.varlikSec.forEach(id => {
          const v = (P.varliklar || []).find(x => x.id === id);
          if (!v) return;
          const j = ilkDolu(v.idx, i0, i1);
          ds.push(cizgi(v.kod, yuzde(v.idx, j, i0, i1), v.renk));
        });
        ds.unshift(cizgi('Portföy', port, RENK.portfoy, { borderWidth: 3, borderDash: [5, 4] }));
        chVarlik.data.labels = etiket; chVarlik.data.datasets = ds; chVarlik.update('none');
      }

      /* I) dolar bazında performans */
      if (U) dolarCiz(i0, i1, etiket);
    }

    function dolarCiz(i0, i1, etiket) {
      const j = ilkDolu(U.idx, i0, i1);
      const portU = yuzde(U.idx, j, i0, i1);
      const ds = [cizgi('Portföy (' + usdKod + ')', portU, RENK.portfoy, { borderWidth: 3 })];
      const kart = [];
      if (U.enf) {
        const v = yuzde(U.enf, ilkDolu(U.enf, i0, i1), i0, i1);
        ds.push(cizgi(usdKod + ' enflasyonu', v, RENK.enf, { borderDash: [6, 4] })); kart.push({ ad: usdKod + ' enflasyonu', veri: v });
      }
      if (U.ons) {
        const v = yuzde(U.ons, ilkDolu(U.ons, i0, i1), i0, i1);
        ds.push(cizgi('Ons altın (' + usdKod + ')', v, RENK.altin)); kart.push({ ad: 'Ons altın', veri: v });
      }
      if (chUGetiri) { chUGetiri.data.labels = etiket; chUGetiri.data.datasets = ds; chUGetiri.update('none'); }

      /* özet kartları */
      const kutu = document.getElementById('an-usd-ozet');
      if (kutu) {
        kutu.textContent = '';
        const portSon = sonDeger(portU);
        const k0 = (b, d, a, s) => { const k = el('div', 'an-ozet-kart'); k.appendChild(el('div', 'l', b)); k.appendChild(el('div', 'v ' + (s || ''), d)); if (a) k.appendChild(el('div', 's', a)); kutu.appendChild(k); };
        k0('Portföy (' + usdKod + ') getirisi', portSon === null ? '—' : (portSon >= 0 ? '+' : '') + pct(portSon), 'dolar cinsinden', portSon === null ? '' : (portSon >= 0 ? 'pos' : 'neg'));
        kart.forEach(k => {
          const s = sonDeger(k.veri);
          let alt = '';
          if (s !== null && portSon !== null) {
            const g = ((1 + portSon / 100) / (1 + s / 100) - 1) * 100;
            alt = 'portföy ' + (g >= 0 ? '+' : '') + pct(g) + (g >= 0 ? ' önde' : ' geride');
          }
          k0(k.ad, s === null ? '—' : (s >= 0 ? '+' : '') + pct(s), alt, '');
        });
      }

      /* değer ve net yatırılan (USD) */
      if (chUDeger) {
        chUDeger.data.labels = etiket;
        chUDeger.data.datasets = [
          cizgi('Portföy değeri', U.deger.slice(i0, i1 + 1), RENK.portfoy, { fill: 'origin', backgroundColor: alanRenk(RENK.portfoy, '30') }),
          cizgi('Net yatırılan', U.yatirilan.slice(i0, i1 + 1), '#10192B', { stepped: true })
        ];
        chUDeger.update('none');
      }

      /* reel dolar değeri */
      if (chUReel) {
        const E = U.enf;
        let eSon = null;
        for (let i = i1; i >= i0; i--) if (E[i] > 0) { eSon = E[i]; break; }
        const nom = [], reel = [];
        for (let i = i0; i <= i1; i++) {
          const v = U.deger[i];
          nom.push(v);
          reel.push(eSon && E[i] > 0 && v !== null ? v * eSon / E[i] : null);
        }
        chUReel.data.labels = etiket;
        chUReel.data.datasets = [
          cizgi('Nominal ' + usdKod, nom, '#10192B'),
          cizgi('Dönem sonu dolarıyla (reel)', reel, RENK.enf, { fill: '-1', backgroundColor: alanRenk(RENK.enf, '1F') })
        ];
        chUReel.update('none');
      }
    }

    /* ---------- tarih kontrolleri ---------- */
    const basEl = document.getElementById('an-bas'), sonEl = document.getElementById('an-son');
    [basEl, sonEl].forEach(e => { if (e) { e.min = D[0]; e.max = D[N - 1]; } });
    function inputtanAralik() {
      const b = basEl && basEl.value ? basEl.value : D[0];
      const s = sonEl && sonEl.value ? sonEl.value : D[N - 1];
      let i0 = 0; for (let i = 0; i < N; i++) { if (D[i] >= b) { i0 = i; break; } if (i === N - 1) i0 = N - 1; }
      let i1 = N - 1; for (let i = N - 1; i >= 0; i--) { if (D[i] <= s) { i1 = i; break; } if (i === 0) i1 = 0; }
      durum.i0 = i0; durum.i1 = i1;
    }
    function aralikYaz() {
      const [i0, i1] = aralik();
      if (basEl) basEl.value = D[i0];
      if (sonEl) sonEl.value = D[i1];
    }
    function aylarOnce(iso, ay) {
      const d = new Date(iso + 'T00:00:00Z');
      d.setUTCMonth(d.getUTCMonth() - ay);
      return d.toISOString().slice(0, 10);
    }
    kok.querySelectorAll('[data-aralik]').forEach(btn => {
      btn.addEventListener('click', () => {
        const son = D[N - 1];
        const k = btn.dataset.aralik;
        let bas = D[0];
        if (k === '1a') bas = aylarOnce(son, 1);
        else if (k === '3a') bas = aylarOnce(son, 3);
        else if (k === '6a') bas = aylarOnce(son, 6);
        else if (k === '1y') bas = aylarOnce(son, 12);
        else if (k === 'yb') bas = son.slice(0, 4) + '-01-01';
        if (bas < D[0]) bas = D[0];
        if (basEl) basEl.value = bas;
        if (sonEl) sonEl.value = son;
        kok.querySelectorAll('[data-aralik]').forEach(b => b.classList.toggle('vurgu', b === btn));
        inputtanAralik(); aralikYaz(); guncelle();
      });
    });
    [basEl, sonEl].forEach(e => {
      if (!e) return;
      e.addEventListener('change', () => {
        kok.querySelectorAll('[data-aralik]').forEach(b => b.classList.remove('vurgu'));
        inputtanAralik(); aralikYaz(); guncelle();
      });
    });

    /* ---------- kıyas çipleri ---------- */
    const temelKutu = document.getElementById('an-temel-chip');
    const ekstraKutu = document.getElementById('an-ekstra-chip');
    const ekstraSec = document.getElementById('an-ekstra-sec');
    function chipCiz() {
      if (temelKutu) {
        temelKutu.textContent = '';
        ['usd', 'altin', 'enf', 'usdenf'].forEach(k => {
          if (!olcut[k]) return;
          const b = el('button', 'an-chip' + (durum.temel.has(k) ? ' acik' : ''), olcut[k].ad);
          b.type = 'button'; b.style.setProperty('--c', RENK[k]);
          b.addEventListener('click', () => { if (durum.temel.has(k)) durum.temel.delete(k); else durum.temel.add(k); chipCiz(); guncelle(); });
          temelKutu.appendChild(b);
        });
      }
      if (ekstraKutu) {
        ekstraKutu.textContent = '';
        durum.ekstra.forEach(e => {
          const b = el('button', 'an-chip acik', (olcut[e.key] ? olcut[e.key].ad : e.key) + '  ✕');
          b.type = 'button'; b.style.setProperty('--c', e.renk);
          b.addEventListener('click', () => { durum.ekstra = durum.ekstra.filter(x => x.key !== e.key); chipCiz(); guncelle(); });
          ekstraKutu.appendChild(b);
        });
      }
      if (ekstraSec) {
        ekstraSec.textContent = '';
        const o0 = el('option', '', durum.ekstra.length >= MAKS_EKSTRA ? 'En fazla ' + MAKS_EKSTRA + ' ek ölçüt' : '+ Başka varlık / para birimi ekle…');
        o0.value = ''; ekstraSec.appendChild(o0);
        const gruplar = {};
        (P.olcutler || []).forEach(o => {
          if (o.grup === 'Temel' || durum.ekstra.some(x => x.key === o.key)) return;
          (gruplar[o.grup] = gruplar[o.grup] || []).push(o);
        });
        Object.keys(gruplar).forEach(g => {
          const og = document.createElement('optgroup'); og.label = g;
          gruplar[g].forEach(o => { const op = el('option', '', o.ad); op.value = o.key; og.appendChild(op); });
          ekstraSec.appendChild(og);
        });
        ekstraSec.disabled = durum.ekstra.length >= MAKS_EKSTRA || !Object.keys(gruplar).length;
        ekstraSec.hidden = !Object.keys(gruplar).length && !durum.ekstra.length;
      }
    }
    if (ekstraSec) ekstraSec.addEventListener('change', () => {
      const k = ekstraSec.value;
      if (k && durum.ekstra.length < MAKS_EKSTRA) {
        durum.ekstra.push({ key: k, renk: EKSTRA[durum.ekstra.length % EKSTRA.length] });
      }
      chipCiz(); guncelle();
    });

    /* ---------- kategori çipleri ---------- */
    const katKutu = document.getElementById('an-kat-chip');
    if (katKutu) {
      (P.kategoriler || []).forEach(k => {
        const b = el('button', 'an-chip acik', k.ad);
        b.type = 'button'; b.style.setProperty('--c', k.renk);
        b.addEventListener('click', () => {
          if (durum.katGizli.has(k.id)) durum.katGizli.delete(k.id); else durum.katGizli.add(k.id);
          b.classList.toggle('acik', !durum.katGizli.has(k.id));
          guncelle();
        });
        katKutu.appendChild(b);
      });
    }

    /* ---------- kategori dağılımı: değer / pay ---------- */
    kok.parentNode.querySelectorAll('[data-alan-mod]').forEach(btn => {
      btn.addEventListener('click', () => {
        durum.alanMod = btn.dataset.alanMod;
        btn.parentNode.querySelectorAll('[data-alan-mod]').forEach(b => b.classList.toggle('vurgu', b === btn));
        guncelle();
      });
    });

    /* ---------- varlık seçici (en fazla 8) ---------- */
    const vListe = document.getElementById('an-varlik-liste');
    const vSayac = document.getElementById('an-varlik-sayac');
    const vKutular = [];
    if (vListe) {
      (P.varliklar || []).forEach(v => {
        const lbl = el('label', 'pf-secici-oge');
        const cb = document.createElement('input');
        cb.type = 'checkbox'; cb.value = String(v.id); cb.checked = durum.varlikSec.indexOf(v.id) >= 0;
        const coin = el('span', 'coin sm', v.kod); coin.style.setProperty('--c', v.renk);
        lbl.appendChild(cb); lbl.appendChild(coin); lbl.appendChild(el('span', 'ad', v.ad));
        vListe.appendChild(lbl); vKutular.push(cb);
        cb.addEventListener('change', () => {
          durum.varlikSec = vKutular.filter(k => k.checked).map(k => parseInt(k.value, 10));
          varlikDurum(); guncelle();
        });
      });
      const temizle = document.querySelector('[data-perf-temizle]');
      if (temizle) temizle.addEventListener('click', () => {
        vKutular.forEach(k => { k.checked = false; }); durum.varlikSec = []; varlikDurum(); guncelle();
      });
    }
    function varlikDurum() {
      const say = vKutular.filter(k => k.checked).length;
      if (vSayac) vSayac.textContent = String(say);
      vKutular.forEach(k => {
        k.disabled = say >= MAKS_VARLIK && !k.checked;
        const o = k.closest('.pf-secici-oge');
        if (o) { o.classList.toggle('secili', k.checked); o.classList.toggle('kilitli', k.disabled); }
      });
    }

    chipCiz(); varlikDurum(); aralikYaz(); guncelle();
  })();
});
