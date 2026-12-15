/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Bütçe modülü etkileşimleri
 * - Varsayılan sekme düzeltmesi (auth.js 'overview' bekler)
 * - Hesap / Hareket / Kategori modalları ve düzenleme ön-doldurma
 * - Hareket modalı: tipe göre alanlar (kategori ↔ transfer), farklı para
 *   birimli hesaplar arası transferde "hedefe geçen tutar" alanı
 * - Ana sayfa hızlı tuşlarından otomatik modal açma (?yeni=gider|gelir|transfer)
 * - Filtrelerde otomatik gönderim, silme onayları
 * - Chart.js grafikleri (#bt-data JSON bloğundan, CSP uyumlu)
 */
document.addEventListener('DOMContentLoaded', () => {

  /* ---------- "Geçmiş Tarih" sekmesi ----------
     Sekmeler sayfayı yeniden yüklemeden çalışır; bu sekmenin verisi ise
     sunucuda üretilir. Panel boşsa (veri yok) sekmeye basıldığında adresi
     yükleyip seçili tarihin görünümünü getiririz. */
  const gecmisBos = document.getElementById('gecmis-bos');
  const gecmisBtn = document.querySelector('.tab-bar [data-tab-target="gecmis"]');
  if (gecmisBos && gecmisBtn && gecmisBos.dataset.url) {
    gecmisBtn.addEventListener('click', () => { window.location.href = gecmisBos.dataset.url; });
  }


  let BT = {};
  const dataEl = document.getElementById('bt-data');
  if (dataEl) {
    try { BT = JSON.parse(dataEl.textContent); } catch (e) { BT = {}; }
  }

  const fmt = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function numStr(v) {
    const n = parseFloat(v);
    if (!isFinite(n) || v === '' || v === null || v === undefined) return '';
    return String(n).replace('.', ',');
  }

  /* ---------- Varsayılan sekme ---------- */
  (function fixDefaultTab() {
    const panels = document.querySelectorAll('[data-tab-panel]');
    if (!panels.length) return;
    if (!Array.from(panels).some(p => p.classList.contains('active'))) {
      const first = document.querySelector('.tab-bar [data-tab-target]');
      if (first) first.click();
    }
  })();

  /* ---------- Modallar ---------- */
  function openModal(id) {
    const m = document.getElementById(id);
    if (!m) return;
    m.classList.add('open');
    document.body.classList.add('pf-modal-acik');
    const f = m.querySelector('input:not([type="hidden"]):not([type="radio"]), select');
    if (f) setTimeout(() => f.focus(), 40);
  }
  function closeModal(m) {
    m.classList.remove('open');
    document.body.classList.remove('pf-modal-acik');
  }
  document.querySelectorAll('[data-modal-open]').forEach(el => {
    el.addEventListener('click', () => openModal(el.dataset.modalOpen));
  });
  document.querySelectorAll('[data-modal-close]').forEach(el => {
    el.addEventListener('click', () => {
      const m = el.closest('.pf-modal');
      if (m) closeModal(m);
    });
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') document.querySelectorAll('.pf-modal.open').forEach(closeModal);
  });

  /* ---------- Silme onayları ---------- */
  document.querySelectorAll('form[data-confirm]').forEach(f => {
    f.addEventListener('submit', e => {
      if (!window.confirm(f.dataset.confirm)) e.preventDefault();
    });
  });

  /* ---------- Filtreler: seçim değişince gönder ---------- */
  document.querySelectorAll('.bt-oto-filtre').forEach(s => {
    s.addEventListener('change', () => s.form.submit());
  });

  /* =========================================================
   *  HESAP MODALI
   * ========================================================= */
  const hForm = document.getElementById('form-hesap');
  const btnYeniHesap = document.getElementById('btn-yeni-hesap');

  /** Güvenli değer/metin atama (öğe yoksa sessizce atlar) */
  function setVal(id, v) { const el = document.getElementById(id); if (el) el.value = v; return el; }
  function setText(id, v) { const el = document.getElementById(id); if (el) el.textContent = v; return el; }
  /** 0 / boş ise boş dize döndürür (form alanında "0" göstermemek için) */
  function pozStr(v) { const n = parseFloat(v); return (isFinite(n) && n > 0) ? numStr(String(n)) : ''; }

  /** Hesap tipi "kredi kartı" seçilince karta özel alanları göster */
  function hesapTipGorunum() {
    if (!hForm) return;
    const secili = hForm.querySelector('input[name="tip"]:checked');
    const kart = !!secili && secili.value === 'kredi_karti';
    const kutu = document.getElementById('kart-alanlari');
    if (kutu) kutu.hidden = !kart;
    setText('hesap-acilis-etiket', kart ? 'Devreden mevcut borç' : 'Açılış bakiyesi');
    const ac = document.getElementById('hesap-acilis');
    if (ac) ac.placeholder = kart ? 'örn. 4.500 (borcunuz yoksa boş)' : 'örn. 12.500,00';
  }
  if (hForm) {
    hForm.querySelectorAll('input[name="tip"]').forEach(r => r.addEventListener('change', hesapTipGorunum));
  }

  if (btnYeniHesap && hForm) {
    btnYeniHesap.addEventListener('click', () => {
      hForm.reset();
      setVal('hesap-action', 'hesap_ekle');
      setVal('hesap-id', '');
      setText('modal-hesap-baslik', 'Yeni Hesap');
      hesapTipGorunum();
    });
  }
  document.querySelectorAll('[data-hesap-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!hForm) return;
      hForm.reset();
      setVal('hesap-action', 'hesap_duzenle');
      setVal('hesap-id', btn.dataset.id);
      setText('modal-hesap-baslik', 'Hesabı Düzenle');
      setVal('hesap-ad', btn.dataset.ad || '');
      const tip = ['nakit', 'banka', 'kredi_karti'].indexOf(btn.dataset.tip) >= 0 ? btn.dataset.tip : 'banka';
      const r = hForm.querySelector('input[name="tip"][value="' + tip + '"]');
      if (r) r.checked = true;
      setVal('hesap-birim', btn.dataset.birim || '');
      setVal('hesap-acilis', numStr(btn.dataset.acilis));
      setVal('hesap-renk', btn.dataset.renk || '');
      setVal('hesap-sira', btn.dataset.sira || '0');
      setVal('hesap-notlar', btn.dataset.notlar || '');
      setVal('hesap-limit', pozStr(btn.dataset.limit));
      setVal('hesap-kesim', pozStr(btn.dataset.kesim));
      setVal('hesap-sonodeme', pozStr(btn.dataset.sonodeme));
      setVal('hesap-asgarioran', pozStr(btn.dataset.asgarioran));
      hesapTipGorunum();
      openModal('modal-hesap');
    });
  });

  /* =========================================================
   *  EKSTRE ÖDEME MODALI (kredi kartı)
   * ========================================================= */
  const eForm = document.getElementById('form-ekstre');
  const eTutar = document.getElementById('ekstre-tutar');
  const eKaynak = document.getElementById('ekstre-kaynak');
  let ekstreVeri = { donem: 0, toplam: 0, asgari: 0, birimId: 0 };

  /** Kaynak hesap ile kart farklı para birimindeyse ek alanı göster */
  function ekstreKarsiGorunum() {
    const kutu = document.getElementById('alan-ekstre-karsi');
    if (!kutu || !eKaynak) return;
    const opt = eKaynak.options[eKaynak.selectedIndex];
    const kaynakBirim = opt ? parseInt(opt.dataset.birim || '0', 10) : 0;
    const farkli = !!(kaynakBirim && ekstreVeri.birimId && kaynakBirim !== ekstreVeri.birimId);
    kutu.hidden = !farkli;
    const kt = document.getElementById('ekstre-karsitutar');
    if (kt) { kt.required = farkli; if (!farkli) kt.value = ''; }
    const meta = BT.hesap || {};
    let kod = '';
    for (const k in meta) { if (meta[k].birimId === kaynakBirim) { kod = meta[k].birimKod; break; } }
    setText('ekstre-tutar-birim', kod ? '(' + kod + ')' : '');
  }
  if (eKaynak) eKaynak.addEventListener('change', ekstreKarsiGorunum);

  /** Hazır tutar düğmeleri: dönem / toplam / asgari / elle */
  function odemeSec(tipi) {
    document.querySelectorAll('.bt-odeme-btn').forEach(b =>
      b.classList.toggle('aktif', b.dataset.odemeTipi === tipi));
    if (!eTutar) return;
    if (tipi === 'elle') { eTutar.value = ''; eTutar.focus(); return; }
    const v = tipi === 'toplam' ? ekstreVeri.toplam
            : tipi === 'asgari' ? ekstreVeri.asgari
            : ekstreVeri.donem;
    eTutar.value = v > 0 ? numStr(String(Math.round(v * 100) / 100)) : '';
  }
  document.querySelectorAll('.bt-odeme-btn').forEach(b => {
    b.addEventListener('click', () => odemeSec(b.dataset.odemeTipi));
  });
  if (eTutar) eTutar.addEventListener('input', () => {
    document.querySelectorAll('.bt-odeme-btn').forEach(b =>
      b.classList.toggle('aktif', b.dataset.odemeTipi === 'elle'));
  });

  document.querySelectorAll('[data-ekstre-ode]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!eForm) return;
      eForm.reset();
      ekstreVeri = {
        donem:  parseFloat(btn.dataset.donem)  || 0,
        toplam: parseFloat(btn.dataset.toplam) || 0,
        asgari: parseFloat(btn.dataset.asgari) || 0,
        birimId: parseInt(btn.dataset.birim || '0', 10),
      };
      setVal('ekstre-kart-id', btn.dataset.id);
      setText('modal-ekstre-baslik', (btn.dataset.ad || 'Kredi Kartı') + ' — Ekstre Öde');

      const ozet = document.getElementById('ekstre-ozet');
      if (ozet) {
        ozet.textContent = '';
        const satir = (etiket, tutar, vurgu) => {
          const d = document.createElement('div');
          if (vurgu) d.className = 'vurgu';
          const s1 = document.createElement('span'); s1.textContent = etiket;
          const s2 = document.createElement('span'); s2.className = 'mono'; s2.textContent = fmt.format(tutar);
          d.appendChild(s1); d.appendChild(s2); ozet.appendChild(d);
        };
        satir('Dönem borcu', ekstreVeri.donem, true);
        satir('Toplam borç', ekstreVeri.toplam, false);
        satir('Asgari tutar', ekstreVeri.asgari, false);
      }
      odemeSec('donem');
      ekstreKarsiGorunum();
      openModal('modal-ekstre');
    });
  });

  /* =========================================================
   *  HAREKET MODALI (gider / gelir / transfer)
   * ========================================================= */
  const kForm = document.getElementById('form-hareket');
  const kHesap = document.getElementById('hareket-hesap');
  const kKarsi = document.getElementById('hareket-karsi');
  const kKategori = document.getElementById('hareket-kategori');

  function hareketTip() {
    const r = kForm ? kForm.querySelector('input[name="tip"]:checked') : null;
    return r ? r.value : 'gider';
  }

  /** Kategori seçeneklerini tipe göre doldurur; seciliId verilirse onu seçer.
      Gider tipinde YATIRIM kategorileri ayrı bir grupta listelenir — böylece
      harcama mı yatırım mı seçtiğiniz kayıt anında bellidir. */
  function kategoriDoldur(tip, seciliId) {
    if (!kKategori) return;
    kKategori.innerHTML = '';
    const hepsi = (BT.kat || []).filter(k => k.tip === tip);
    const normal   = hepsi.filter(k => !k.yatirim && !k.duzeltme);
    const yatirim  = hepsi.filter(k => k.yatirim && !k.duzeltme);
    const duzeltme = hepsi.filter(k => k.duzeltme);

    function ekle(hedef, k) {
      const o = document.createElement('option');
      o.value = k.id;
      o.textContent = (k.ikon ? k.ikon + ' ' : '') + k.ad;
      hedef.appendChild(o);
    }
    normal.forEach(k => ekle(kKategori, k));
    if (yatirim.length) {
      const g = document.createElement('optgroup');
      g.label = tip === 'gelir' ? 'Yatırım bozumu (gelir sayılmaz)' : 'Yatırım (harcama sayılmaz)';
      yatirim.forEach(k => ekle(g, k));
      kKategori.appendChild(g);
    }
    if (duzeltme.length) {
      const g = document.createElement('optgroup');
      g.label = 'Düzeltme / eşitleme (analize girmez)';
      duzeltme.forEach(k => ekle(g, k));
      kKategori.appendChild(g);
    }
    if (seciliId) kKategori.value = String(seciliId);
  }

  function hesapMeta(sel) {
    return (BT.hesap || {})[sel ? sel.value : ''] || null;
  }

  /** Tipe ve seçili hesaplara göre alan görünürlüklerini günceller */
  function hareketGorunum() {
    if (!kForm) return;
    const tip = hareketTip();
    const transfer = tip === 'transfer';
    document.getElementById('alan-kategori').hidden = transfer;
    document.getElementById('alan-transfer').hidden = !transfer;
    document.getElementById('hareket-hesap-etiket').textContent = transfer ? 'Kaynak hesap' : 'Hesap';
    document.getElementById('modal-hareket-baslik').textContent =
      document.getElementById('hareket-action').value === 'hareket_duzenle'
        ? 'Hareketi Düzenle'
        : (tip === 'gider' ? 'Gider Ekle' : tip === 'gelir' ? 'Gelir Ekle' : 'Hesaplar Arası Transfer');

    const m = hesapMeta(kHesap);
    document.getElementById('hareket-tutar-birim').textContent = m ? '(' + m.birimKod + ')' : '';

    if (transfer) {
      const km = hesapMeta(kKarsi);
      const farkli = m && km && m.birimId !== km.birimId;
      document.getElementById('alan-karsi-tutar').hidden = !farkli;
      document.getElementById('hareket-karsi-birim').textContent = km ? '(' + km.birimKod + ')' : '';
      if (!farkli) document.getElementById('hareket-karsitutar').value = '';
    }
    if (!transfer && kKategori && !kKategori.options.length) {
      kategoriDoldur(tip, null);
    }

    // Taksit alanı: yalnızca KREDİ KARTI hesabına GİDER girilirken anlamlı
    const taksitKutu = document.getElementById('alan-taksit');
    if (taksitKutu) {
      const kartaGider = !!(m && m.kartMi && tip === 'gider'
                            && document.getElementById('hareket-action').value !== 'hareket_duzenle');
      taksitKutu.hidden = !kartaGider;
      if (!kartaGider) {
        const s = document.getElementById('hareket-taksit');
        if (s) s.value = '1';
      }
      taksitOnizleme();
    }
  }

  /** "6 taksit × 1.000,00 — Ağu 2026'dan Oca 2027'ye" satırı */
  function taksitOnizleme() {
    const kutu = document.getElementById('taksit-onizleme');
    const sec = document.getElementById('hareket-taksit');
    const tutarEl = document.getElementById('hareket-tutar');
    const tarihEl = document.getElementById('hareket-tarih');
    if (!kutu || !sec || !tutarEl) return;

    const adet = parseInt(sec.value || '1', 10);
    const ham = (tutarEl.value || '').trim().replace(/\s/g, '');
    let n = NaN;
    if (ham) {
      const c = ham.includes(','), d = ham.includes('.');
      let s = ham;
      if (c && d) s = s.replace(/\./g, '').replace(',', '.');
      else if (c) s = s.replace(',', '.');
      else if (d && /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
      n = Number(s);
    }
    if (!(adet > 1) || !isFinite(n) || n <= 0) { kutu.hidden = true; return; }

    const aylik = Math.round((n / adet) * 100) / 100;
    const aylar = ['Oca','Şub','Mar','Nis','May','Haz','Tem','Ağu','Eyl','Eki','Kas','Ara'];
    let ek = '';
    if (tarihEl && tarihEl.value) {
      const p = tarihEl.value.split('-');
      if (p.length === 3) {
        const y = parseInt(p[0], 10), ay = parseInt(p[1], 10) - 1;
        const sonAy = (ay + adet - 1) % 12;
        const sonYil = y + Math.floor((ay + adet - 1) / 12);
        ek = ' · ' + aylar[ay] + ' ' + y + " → " + aylar[sonAy] + ' ' + sonYil;
      }
    }
    kutu.textContent = adet + ' taksit × ' + fmt.format(aylik) + ek
      + ' — her taksit kendi ayına gider olarak yazılır.';
    kutu.hidden = false;
  }
  ['hareket-taksit', 'hareket-tutar', 'hareket-tarih'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener(id === 'hareket-taksit' ? 'change' : 'input', taksitOnizleme);
  });

  if (kForm) {
    kForm.querySelectorAll('input[name="tip"]').forEach(r => {
      r.addEventListener('change', () => {
        if (hareketTip() !== 'transfer') kategoriDoldur(hareketTip(), null);
        hareketGorunum();
      });
    });
    if (kHesap) kHesap.addEventListener('change', hareketGorunum);
    if (kKarsi) kKarsi.addEventListener('change', hareketGorunum);
  }

  function hareketModalYeni(tip, hesapId) {
    if (!kForm) return;
    kForm.reset();
    document.getElementById('hareket-action').value = 'hareket_ekle';
    document.getElementById('hareket-id').value = '';
    const r = kForm.querySelector('input[name="tip"][value="' + tip + '"]');
    if (r) r.checked = true;
    if (hesapId && kHesap) kHesap.value = String(hesapId);
    if (tip !== 'transfer') kategoriDoldur(tip, null);
    else if (kKarsi && kHesap) {
      // Hedef hesabı kaynaktan farklı bir seçeneğe getir
      const secenek = Array.from(kKarsi.options).find(o => o.value !== kHesap.value);
      if (secenek) kKarsi.value = secenek.value;
    }
    hareketGorunum();
    openModal('modal-hareket');
  }

  document.querySelectorAll('[data-hareket-yeni]').forEach(btn => {
    btn.addEventListener('click', () => hareketModalYeni(btn.dataset.hareketYeni, btn.dataset.hesap || null));
  });

  document.querySelectorAll('[data-hareket-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!kForm) return;
      kForm.reset();
      document.getElementById('hareket-action').value = 'hareket_duzenle';
      document.getElementById('hareket-id').value = btn.dataset.id;
      const tip = ['gelir', 'gider', 'transfer'].includes(btn.dataset.tip) ? btn.dataset.tip : 'gider';
      const r = kForm.querySelector('input[name="tip"][value="' + tip + '"]');
      if (r) r.checked = true;
      if (kHesap) kHesap.value = btn.dataset.hesap || '';
      document.getElementById('hareket-tutar').value = numStr(btn.dataset.tutar);
      document.getElementById('hareket-tarih').value = btn.dataset.tarih || '';
      document.getElementById('hareket-aciklama').value = btn.dataset.aciklama || '';
      if (tip === 'transfer') {
        if (kKarsi && btn.dataset.karsi !== '0') kKarsi.value = btn.dataset.karsi;
        document.getElementById('hareket-karsitutar').value = numStr(btn.dataset.karsitutar);
      } else {
        kategoriDoldur(tip, btn.dataset.kategori !== '0' ? btn.dataset.kategori : null);
      }
      hareketGorunum();
      openModal('modal-hareket');
    });
  });

  /* Ana sayfadan gelen hızlı tuş: ?yeni=gider|gelir|transfer */
  if (BT.otoYeni && kForm && kHesap && kHesap.options.length) {
    hareketModalYeni(BT.otoYeni, null);
    // Parametreyi temizle ki yenilemede tekrar açılmasın
    const url = new URL(window.location.href);
    url.searchParams.delete('yeni');
    history.replaceState(null, '', url.toString());
  }

  /* =========================================================
   *  KATEGORİ MODALI
   * ========================================================= */
  const katForm = document.getElementById('form-kat');
  const btnYeniKat = document.getElementById('btn-yeni-kat');
  if (btnYeniKat && katForm) {
    btnYeniKat.addEventListener('click', () => {
      katForm.reset();
      document.getElementById('kat-action').value = 'kat_ekle';
      document.getElementById('kat-id').value = '';
      document.getElementById('modal-kat-baslik').textContent = 'Yeni Kategori';
      document.getElementById('kat-renk').value = '#0E9384';
      const y = document.getElementById('kat-yatirim');
      if (y) y.checked = false;
      const d = document.getElementById('kat-duzeltme');
      if (d) d.checked = false;
      katYatirimGorunum();
    });
  }

  /** "Yatırım kategorisi" kutusu hem GİDER (portföye giden) hem GELİR (bozdurma /
      anapara iadesi) tipinde geçerlidir; yalnızca düzeltme işaretliyken gizlenir.
      Metin ve açıklama seçili tipe göre değişir. */
  function katYatirimGorunum() {
    const alan = document.getElementById('kat-yatirim-alan');
    if (!katForm) return;
    const r = katForm.querySelector('input[name="tip"]:checked');
    const gelirMi = !!r && r.value === 'gelir';
    const d = document.getElementById('kat-duzeltme');
    const duzeltmeMi = !!(d && d.checked);
    const y = document.getElementById('kat-yatirim');
    if (alan) {
      alan.hidden = duzeltmeMi;
      if (alan.hidden && y) y.checked = false;
    }
    const metin = document.getElementById('kat-yatirim-metin');
    if (metin) {
      metin.innerHTML = gelirMi
        ? 'Bu bir <strong>yatırım bozumu / anapara iadesi</strong> kategorisidir (gelir değil)'
        : 'Bu bir <strong>yatırım</strong> kategorisidir (harcama değil)';
    }
    const notG = document.getElementById('kat-yatirim-not-gider');
    const notL = document.getElementById('kat-yatirim-not-gelir');
    if (notG) notG.hidden = gelirMi;
    if (notL) notL.hidden = !gelirMi;
  }
  if (katForm) {
    katForm.querySelectorAll('input[name="tip"]').forEach(r => r.addEventListener('change', katYatirimGorunum));
    const d = document.getElementById('kat-duzeltme');
    if (d) d.addEventListener('change', () => {
      // Bir kategori aynı anda hem yatırım hem düzeltme olamaz
      if (d.checked) { const y = document.getElementById('kat-yatirim'); if (y) y.checked = false; }
      katYatirimGorunum();
    });
  }
  document.querySelectorAll('[data-kat-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!katForm) return;
      katForm.reset();
      document.getElementById('kat-action').value = 'kat_duzenle';
      document.getElementById('kat-id').value = btn.dataset.id;
      document.getElementById('modal-kat-baslik').textContent = 'Kategoriyi Düzenle';
      document.getElementById('kat-ad').value = btn.dataset.ad || '';
      const tip = btn.dataset.tip === 'gelir' ? 'gelir' : 'gider';
      const r = katForm.querySelector('input[name="tip"][value="' + tip + '"]');
      if (r) r.checked = true;
      document.getElementById('kat-ikon').value = btn.dataset.ikon || '';
      document.getElementById('kat-renk').value = /^#[0-9A-Fa-f]{6}$/.test(btn.dataset.renk || '') ? btn.dataset.renk : '#0E9384';
      document.getElementById('kat-sira').value = btn.dataset.sira || '0';
      const y = document.getElementById('kat-yatirim');
      if (y) y.checked = btn.dataset.yatirim === '1';
      const d = document.getElementById('kat-duzeltme');
      if (d) d.checked = btn.dataset.duzeltme === '1';
      katYatirimGorunum();
      openModal('modal-kat');
    });
  });

  /* =========================================================
   *  GRAFİKLER
   * ========================================================= */
  if (!window.Chart) return;

  Chart.defaults.font.family = "'Inter', -apple-system, sans-serif";
  Chart.defaults.font.size = 11;
  Chart.defaults.color = '#626B7C';
  Chart.defaults.borderColor = '#ECEEF2';
  Chart.defaults.plugins.legend.labels.boxWidth = 12;
  Chart.defaults.plugins.legend.labels.boxHeight = 12;

  const sembol = BT.anaSembol || '';

  function doughnutTooltip(ctx) {
    const toplam = ctx.dataset.data.reduce((a, b) => a + b, 0);
    const pay = toplam > 0 ? (ctx.parsed / toplam * 100).toFixed(1) : '0';
    return ' ' + ctx.label + ': ' + fmt.format(ctx.parsed) + ' ' + sembol + ' (%' + pay + ')';
  }

  function btDoughnut(id, veri) {
    const cv = document.getElementById(id);
    if (!cv || !veri || !veri.labels.length) return;
    new Chart(cv, {
      type: 'doughnut',
      data: { labels: veri.labels, datasets: [{ data: veri.values, backgroundColor: veri.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '58%',
        plugins: { legend: { position: 'right' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  }
  btDoughnut('ch-bt-gider', BT.gider);
  btDoughnut('ch-bt-gelir', BT.gelir);
  btDoughnut('ch-bt-yatirim', BT.yatirim);

  const chTrend = document.getElementById('ch-bt-trend');
  if (chTrend && BT.trend && BT.trend.length >= 2) {
    new Chart(chTrend, {
      type: 'bar',
      data: {
        labels: BT.trend.map(a => a.ym),
        // Yatırım AYRI bir çubuktur; gider çubuğuna eklenmez
        datasets: (function () {
          const ds = [
            { label: 'Gelir', data: BT.trend.map(a => a.gelir), backgroundColor: '#158A5A', borderRadius: 3 },
            { label: 'Gider', data: BT.trend.map(a => a.gider), backgroundColor: '#C0293B', borderRadius: 3 }
          ];
          const yatirimVar = BT.yatirimVar || BT.trend.some(a => (a.yatirim || 0) > 0);
          if (yatirimVar) {
            ds.push({ label: 'Yatırım (giden)', data: BT.trend.map(a => a.yatirim || 0), backgroundColor: '#2F6FED', borderRadius: 3 });
          }
          if (BT.trend.some(a => (a.yatirimGeri || 0) > 0)) {
            ds.push({ label: 'Yatırımdan dönen', data: BT.trend.map(a => a.yatirimGeri || 0), backgroundColor: '#8B5CF6', borderRadius: 3 });
          }
          return ds;
        })()
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) + ' ' + sembol } } },
        scales: { y: { beginAtZero: true }, x: { ticks: { maxRotation: 0, maxTicksLimit: 12 } } }
      }
    });
  }
});
