/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Portföy modülü etkileşimleri
 * - Varsayılan sekme düzeltmesi (auth.js 'overview' bekler, burada ilk sekme 'ozet')
 * - Modallar (varlık / işlem / para birimi / kategori) ve düzenleme ön-doldurma
 * - Silme onayları (data-confirm)
 * - İşlem formunda canlı "işlem anı karşılığı" önizlemesi
 *   (geçmiş tarihli işlemlerde kullanıcı o günkü dolar kuru / altın fiyatını girer,
 *    karşılıklar buradan otomatik hesaplanır — PHP: pf_karsilikTarihli)
 * - Chart.js grafikleri (#pf-data JSON bloğundan, CSP uyumlu)
 */
document.addEventListener('DOMContentLoaded', () => {


  /* ---------- Analiz sekmesi filtreleri ----------
     Kategori / varlık / durum değiştirildiğinde formu otomatik gönderir;
     "Uygula" düğmesi JavaScript kapalıysa da çalışmaya devam eder. */
  const analizFiltre = document.querySelector('[data-analiz-filtre]');
  if (analizFiltre) {
    analizFiltre.querySelectorAll('select, input[type="checkbox"]').forEach(el => {
      el.addEventListener('change', () => {
        // Varlık seçilirse kategori yok sayılır (sunucu tarafı da aynı kuralı uygular)
        if (el.name === 'avarlik' && el.value !== '0') {
          const kat = analizFiltre.querySelector('[name="akat"]');
          if (kat) kat.value = '0';
        }
        if (el.name === 'akat' && el.value !== '0') {
          const v = analizFiltre.querySelector('[name="avarlik"]');
          if (v) v.value = '0';
        }
        analizFiltre.submit();
      });
    });
  }

  /* ---------- "Geçmiş Tarih" sekmesi ----------
     Sekmeler sayfayı yeniden yüklemeden çalışır; bu sekmenin verisi ise
     sunucuda üretilir. Panel boşsa (veri yok) sekmeye basıldığında adresi
     yükleyip seçili tarihin görünümünü getiririz. */
  const gecmisBos = document.getElementById('gecmis-bos');
  const gecmisBtn = document.querySelector('.tab-bar [data-tab-target="gecmis"]');
  if (gecmisBos && gecmisBtn && gecmisBos.dataset.url) {
    gecmisBtn.addEventListener('click', () => { window.location.href = gecmisBos.dataset.url; });
  }

  /* ---------- Veri bloğu ---------- */
  let PF = {};
  const dataEl = document.getElementById('pf-data');
  if (dataEl) {
    try { PF = JSON.parse(dataEl.textContent); } catch (e) { PF = {}; }
  }

  const fmt  = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmt4 = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 4 });

  /** "1.234,56" / "12,5" / "12.5" → sayı (PHP pf_parseDecimal ile aynı mantık) */
  function parseDec(raw) {
    if (typeof raw !== 'string') return null;
    let s = raw.trim().replace(/\s/g, '');
    if (s === '') return null;
    const hasC = s.includes(','), hasD = s.includes('.');
    if (hasC && hasD) s = s.replace(/\./g, '').replace(',', '.');
    else if (hasC) s = s.replace(',', '.');
    else if (hasD && /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    const n = Number(s);
    return isFinite(n) ? n : null;
  }

  /**
   * Güvenli değer atama: element yoksa sessizce atlar.
   * (Eski önbellekli HTML ile yeni JS karşılaşırsa tüm modal kilitlenmesin.)
   */
  function setVal(id, v) {
    const el = document.getElementById(id);
    if (el) el.value = v;
    return el;
  }

  /** Güvenli metin atama (setVal ile aynı mantık) */
  function setText(id, v) {
    const el = document.getElementById(id);
    if (el) el.textContent = v;
    return el;
  }

  /** Veritabanı ondalığını ("12.50000000") kullanıcı dostu metne çevirir */
  function numStr(v) {
    const n = parseFloat(v);
    if (!isFinite(n) || v === '' || v === null || v === undefined) return '';
    return String(n).replace('.', ',');
  }

  /* ---------- Varsayılan sekme ---------- */
  (function fixDefaultTab() {
    const panels = document.querySelectorAll('[data-tab-panel]');
    if (!panels.length) return;
    const anyActive = Array.from(panels).some(p => p.classList.contains('active'));
    if (!anyActive) {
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
    const f = m.querySelector('input:not([type="hidden"]), select, textarea');
    if (f) setTimeout(() => f.focus(), 40);
  }
  function closeModal(m) {
    m.classList.remove('open');
    document.body.classList.remove('pf-modal-acik');
  }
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
  document.querySelectorAll('[data-confirm-btn]').forEach(btn => {
    btn.addEventListener('click', e => {
      if (!window.confirm(btn.dataset.confirmBtn)) e.preventDefault();
    });
  });

  /* ---------- İşlem filtresi: seçim değişince gönder ---------- */
  const filtre = document.getElementById('filtre-varlik');
  if (filtre) filtre.addEventListener('change', () => filtre.form.submit());
  const filtreTip = document.getElementById('filtre-itip');
  if (filtreTip) filtreTip.addEventListener('change', () => filtreTip.form.submit());

  /* ---------- Varlıklar: arama + kategori grubu aç/kapat ---------- */
  const vlAra = document.querySelector('[data-vl-ara]');
  if (vlAra) {
    const trLower = t => String(t || '').toLocaleLowerCase('tr-TR');
    const bosEl = document.getElementById('vl-bos');
    vlAra.addEventListener('input', () => {
      const q = trLower(vlAra.value.trim());
      let toplam = 0;
      document.querySelectorAll('[data-vl-grup]').forEach(g => {
        let gorunen = 0;
        g.querySelectorAll('[data-vl]').forEach(v => {
          const uyar = q === '' || trLower(v.dataset.ara).includes(q);
          v.hidden = !uyar;
          if (uyar) gorunen++;
        });
        g.hidden = gorunen === 0;
        if (q !== '' && gorunen > 0) g.open = true;
        toplam += gorunen;
      });
      if (bosEl) bosEl.hidden = !(q !== '' && toplam === 0);
    });
  }
  document.querySelectorAll('[data-vl-hepsi]').forEach(btn => {
    btn.addEventListener('click', () => {
      const ac = btn.dataset.vlHepsi === 'ac';
      document.querySelectorAll('[data-vl-grup]').forEach(g => { g.open = ac; });
    });
  });

  /* =========================================================
   *  VARLIK MODALI
   * ========================================================= */
  const vForm = document.getElementById('form-varlik');
  const vDoviz = document.getElementById('varlik-doviz');
  function varlikDovizGorunum() {
    if (!vForm) return;
    const acik = vDoviz.checked;
    document.getElementById('alan-birim').hidden = acik;
    document.getElementById('alan-fiyat').hidden = acik;
    document.getElementById('alan-bagli').hidden = !acik;
  }
  if (vDoviz) vDoviz.addEventListener('change', varlikDovizGorunum);

  function varlikModalYeni() {
    if (!vForm) return;
    vForm.reset();
    setVal('varlik-action', 'varlik_ekle');
    setVal('varlik-id', '');
    setText('modal-varlik-baslik', 'Yeni Varlık');
    varlikDovizGorunum();
  }
  const btnYeniVarlik = document.getElementById('btn-yeni-varlik');
  if (btnYeniVarlik) btnYeniVarlik.addEventListener('click', () => { varlikModalYeni(); openModal('modal-varlik'); });

  document.querySelectorAll('[data-varlik-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!vForm) return;
      vForm.reset();
      setVal('varlik-action', 'varlik_duzenle');
      setVal('varlik-id', btn.dataset.id);
      setText('modal-varlik-baslik', 'Varlığı Düzenle');
      setVal('varlik-ad', btn.dataset.ad || '');
      setVal('varlik-kod', btn.dataset.kod || '');
      setVal('varlik-tur', btn.dataset.tur || '');
      setVal('varlik-renk', btn.dataset.renk || '');
      setVal('varlik-notlar', btn.dataset.notlar || '');
      // Komisyon/stopaj: 0 ise alan BOŞ kalsın ("yok" demektir, "%0" yazmak kafa karıştırır)
      const oran = v => { const n = parseFloat(v); return (isFinite(n) && n > 0) ? numStr(String(n)) : ''; };
      setVal('varlik-komisyon', oran(btn.dataset.komisyon));
      setVal('varlik-stopaj', oran(btn.dataset.stopaj));
      // Varlığa özel bayatlık eşikleri (boş = genel ayar kullanılır)
      const gun = v => { const n = parseInt(v, 10); return (isFinite(n) && n > 0) ? String(n) : ''; };
      setVal('varlik-uyari', gun(btn.dataset.uyari));
      setVal('varlik-kritik', gun(btn.dataset.kritik));
      const bagli = parseInt(btn.dataset.bagli || '0', 10);
      vDoviz.checked = bagli > 0;
      if (bagli > 0) {
        setVal('varlik-bagli', String(bagli));
      } else {
        setVal('varlik-birim', btn.dataset.birim || '');
        setVal('varlik-fiyat', numStr(btn.dataset.fiyat));
      }
      varlikDovizGorunum();
      openModal('modal-varlik');
    });
  });

  /* =========================================================
   *  İŞLEM MODALI
   * ========================================================= */
  const iForm = document.getElementById('form-islem');
  const iVarlik = document.getElementById('islem-varlik');
  const iMiktar = document.getElementById('islem-miktar');
  const iFiyat  = document.getElementById('islem-fiyat');
  const iPreview = document.getElementById('islem-preview');
  const iFiyatBirim = document.getElementById('islem-fiyat-birim');
  const iTarih  = document.getElementById('islem-tarih');
  const iTUsd   = document.getElementById('islem-tusd');
  const iTAltin = document.getElementById('islem-taltin');
  const iTKur   = document.getElementById('islem-tkur');
  const iTKurWrap = document.getElementById('islem-tkur-wrap');
  const iTKurKod  = document.getElementById('islem-tkur-kod');
  const iKarsilik = document.getElementById('islem-karsilik-onizleme');

  function islemMeta() {
    if (!iVarlik || !PF.varlik) return null;
    return PF.varlik[iVarlik.value] || null;
  }

  /* ---------- Pasif (arşivlenmiş) varlıklar ----------
     Pasif varlıklar YENİ işlem girerken seçilemez: listeden çıkarılırlar.
     Ancak eski bir işlemi düzenlerken varlığın seçili kalabilmesi için
     grup geri eklenir. (JS kapalıysa grup listede kalır — zararsız.) */
  const pasifGrup = iVarlik ? iVarlik.querySelector('optgroup[data-pasif-grup]') : null;
  const pasifGrupYeri = pasifGrup ? pasifGrup.nextSibling : null;
  function pasifGrubuGizle() {
    if (pasifGrup && pasifGrup.parentNode) pasifGrup.parentNode.removeChild(pasifGrup);
  }
  function pasifGrubuGoster() {
    if (pasifGrup && !pasifGrup.parentNode && iVarlik) iVarlik.insertBefore(pasifGrup, pasifGrupYeri);
  }
  pasifGrubuGizle();

  /**
   * Formdaki "o tarihteki" kur/fiyatlardan işlem anı karşılıklarını hesaplar
   * (PHP tarafındaki pf_karsilikTarihli ile birebir aynı mantık).
   */
  function karsilikHesapla() {
    const meta = islemMeta();
    const m = parseDec(iMiktar ? iMiktar.value : '');
    const f = parseDec(iFiyat ? iFiyat.value : '');
    if (!meta || m === null || m <= 0 || f === null || f <= 0) return null;

    const tUsd   = parseDec(iTUsd ? iTUsd.value : '');
    const tAltin = parseDec(iTAltin ? iTAltin.value : '');
    const tKur   = parseDec(iTKur ? iTKur.value : '');

    let kur;
    if (tKur !== null && tKur > 0)            kur = tKur;
    else if (meta.anaKote)                    kur = 1;
    else if (meta.usdKote && tUsd !== null && tUsd > 0) kur = tUsd;
    else                                      kur = meta.kurAna;
    if (!(kur > 0)) return null;

    const ana = m * f * kur;
    const usdKur = (tUsd !== null && tUsd > 0) ? tUsd : PF.usdKur;
    const altinF = (tAltin !== null && tAltin > 0) ? tAltin : PF.altinAna;
    return {
      ana: ana,
      usd: usdKur > 0 ? ana / usdKur : null,
      altin: altinF > 0 ? ana / altinF : null,
      // ons (USD) = gram altının dolar fiyatı × 31,1034768 → (usd / gr altın) × 31,1035
      ons: (usdKur > 0 && altinF > 0) ? (altinF / usdKur) * 31.1034768 : null,
      elle: (tUsd !== null && tUsd > 0) || (tAltin !== null && tAltin > 0) || (tKur !== null && tKur > 0),
    };
  }

  /** Gelişmiş bölümdeki canlı "sistem şunu kaydedecek" satırı */
  function karsilikOnizleme() {
    if (!iKarsilik) return;
    const k = karsilikHesapla();
    if (!k) { iKarsilik.hidden = true; return; }
    let txt = 'Kaydedilecek karşılık: ' + fmt.format(k.ana) + ' ' + (PF.anaSembol || '');
    if (k.usd !== null)   txt += ' · ' + fmt.format(k.usd) + ' ' + (PF.usdKod || 'USD');
    if (k.altin !== null) txt += ' · ' + fmt4.format(k.altin) + ' gr altın';
    if (k.ons !== null)   txt += ' · ons ≈ ' + fmt.format(k.ons) + ' ' + (PF.usdKod || 'USD');
    txt += k.elle ? ' (girdiğiniz o tarihki değerlerle)' : ' (güncel kurlarla)';
    iKarsilik.textContent = txt;
    iKarsilik.hidden = false;
  }

  /** Varlığın kote birimi ana birim değilse "o tarihteki kur" alanını göster */
  function tKurAlaniGuncelle() {
    if (!iTKurWrap) return;
    const meta = islemMeta();
    const goster = !!meta && !meta.anaKote && !meta.usdKote;
    iTKurWrap.hidden = !goster;
    if (goster && iTKurKod) iTKurKod.textContent = meta.koteKod || meta.birimKod || '';
    if (!goster && iTKur) iTKur.value = '';
  }

  function islemBirimGuncelle() {
    const meta = islemMeta();
    if (!meta || !iFiyatBirim) return;
    iFiyatBirim.textContent = '(' + meta.birimKod + ')';
    if (meta.bagli && iFiyat && iFiyat.value === '' && meta.fiyat > 0) {
      iFiyat.placeholder = 'güncel kur: ' + numStr(meta.fiyat);
    } else if (iFiyat) {
      iFiyat.placeholder = 'işlem günü fiyatı';
    }
  }

  function islemOnizleme() {
    karsilikOnizleme();
    if (!iPreview) return;
    const k = karsilikHesapla();
    if (!k) { iPreview.hidden = true; return; }
    let txt = 'İşlem anı karşılığı ≈ ' + fmt.format(k.ana) + ' ' + (PF.anaSembol || '');
    if (k.usd !== null)   txt += ' · ' + fmt.format(k.usd) + ' ' + (PF.usdKod || 'USD');
    if (k.altin !== null) txt += ' · ' + fmt4.format(k.altin) + ' gr altın';
    if (k.ons !== null)   txt += ' · ons ≈ ' + fmt.format(k.ons) + ' ' + (PF.usdKod || 'USD');
    if (!k.elle) {
      const gecmis = iTarih && iTarih.value && iTarih.value < bugun();
      txt += gecmis
        ? ' (güncel kurlarla — geçmiş tarihli işlem: Gelişmiş bölümüne o tarihteki dolar/altın fiyatını yazın)'
        : ' (güncel kurlarla)';
    } else {
      txt += ' (girdiğiniz o tarihki kur ve fiyatlarla)';
    }
    iPreview.textContent = txt;
    iPreview.hidden = false;
  }

  function bugun() {
    const d = new Date();
    const p = n => String(n).padStart(2, '0');
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
  }

  if (iVarlik) iVarlik.addEventListener('change', () => { islemBirimGuncelle(); tKurAlaniGuncelle(); islemOnizleme(); });
  if (iMiktar) iMiktar.addEventListener('input', islemOnizleme);
  if (iFiyat)  iFiyat.addEventListener('input', islemOnizleme);
  [iTUsd, iTAltin, iTKur].forEach(el => { if (el) el.addEventListener('input', islemOnizleme); });
  if (iTarih) iTarih.addEventListener('change', () => {
    // Geçmiş tarih seçilirse Gelişmiş bölümü kendiliğinden açılsın
    const adv = iForm ? iForm.querySelector('.pf-adv') : null;
    if (adv && iTarih.value && iTarih.value < bugun()) adv.open = true;
    islemOnizleme();
  });

  function islemModalYeni(varlikId) {
    if (!iForm) return;
    pasifGrubuGizle();
    iForm.reset();
    setVal('islem-action', 'islem_ekle');
    setVal('islem-id', '');
    setText('modal-islem-baslik', 'Yeni İşlem');
    if (varlikId && iVarlik) iVarlik.value = String(varlikId);
    const adv = iForm.querySelector('.pf-adv');
    if (adv) adv.open = false;
    islemBirimGuncelle();
    tKurAlaniGuncelle();
    islemOnizleme();
  }
  const btnYeniIslem = document.getElementById('btn-yeni-islem');
  if (btnYeniIslem) btnYeniIslem.addEventListener('click', () => { islemModalYeni(null); openModal('modal-islem'); });

  document.querySelectorAll('[data-islem-yeni]').forEach(btn => {
    btn.addEventListener('click', () => {
      islemModalYeni(btn.dataset.islemYeni);
      openModal('modal-islem');
    });
  });

  document.querySelectorAll('[data-islem-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!iForm) return;
      pasifGrubuGoster();   // eski işlem pasif bir varlığa aitse seçilebilsin
      iForm.reset();
      setVal('islem-action', 'islem_duzenle');
      setVal('islem-id', btn.dataset.id);
      setText('modal-islem-baslik', 'İşlemi Düzenle');
      if (iVarlik) iVarlik.value = btn.dataset.varlik || '';
      const tip = btn.dataset.tip === 'satis' ? 'satis' : 'alis';
      const radio = iForm.querySelector('input[name="tip"][value="' + tip + '"]');
      if (radio) radio.checked = true;
      iMiktar.value = numStr(btn.dataset.miktar);
      iFiyat.value  = numStr(btn.dataset.fiyat);
      setVal('islem-tarih', btn.dataset.tarih || '');
      setVal('islem-notlar', btn.dataset.notlar || '');

      // Kayıtlı karşılıklardan, işlem günündeki kur/fiyatları geri hesapla:
      //   kur    = karşılık_ana / (miktar × birim fiyat)
      //   dolar  = karşılık_ana / karşılık_usd
      //   altın  = karşılık_ana / karşılık_altin
      tKurAlaniGuncelle();
      const kAna   = parseFloat(btn.dataset.kana);
      const kUsd   = parseFloat(btn.dataset.kusd);
      const kAltin = parseFloat(btn.dataset.kaltin);
      const m = parseFloat(btn.dataset.miktar), f = parseFloat(btn.dataset.fiyat);
      const oran = (a, b) => (isFinite(a) && isFinite(b) && a > 0 && b > 0)
        ? numStr(String(Math.round((a / b) * 1e6) / 1e6)) : '';
      if (iTUsd)   iTUsd.value   = oran(kAna, kUsd);
      if (iTAltin) iTAltin.value = oran(kAna, kAltin);
      if (iTKur)   iTKur.value   = (iTKurWrap && !iTKurWrap.hidden && isFinite(m) && isFinite(f) && m > 0 && f > 0)
        ? oran(kAna, m * f) : '';

      const adv = iForm.querySelector('.pf-adv');
      if (adv) adv.open = true;
      islemBirimGuncelle();
      islemOnizleme();
      openModal('modal-islem');
    });
  });

  /* =========================================================
   *  PARA BİRİMİ MODALI
   * ========================================================= */
  const bForm = document.getElementById('form-birim');
  function birimModalYeni() {
    if (!bForm) return;
    bForm.reset();
    setVal('birim-action', 'birim_ekle');
    setVal('birim-id', '');
    setText('modal-birim-baslik', 'Yeni Para Birimi');
    document.getElementById('birim-kur').disabled = false;
    setText('birim-kur-hint', 'Boş bırakılırsa sonra Fiyatlar sekmesinden girebilirsiniz.');
  }
  const btnYeniBirim = document.getElementById('btn-yeni-birim');
  if (btnYeniBirim) btnYeniBirim.addEventListener('click', () => { birimModalYeni(); openModal('modal-birim'); });

  document.querySelectorAll('[data-birim-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!bForm) return;
      bForm.reset();
      setVal('birim-action', 'birim_duzenle');
      setVal('birim-id', btn.dataset.id);
      setText('modal-birim-baslik', 'Para Birimini Düzenle');
      setVal('birim-kod', btn.dataset.kod || '');
      setVal('birim-ad', btn.dataset.ad || '');
      setVal('birim-sembol', btn.dataset.sembol || '');
      const anaMi = btn.dataset.ana === '1';
      const kurInput = document.getElementById('birim-kur');
      kurInput.disabled = anaMi;
      kurInput.value = anaMi ? '1' : numStr(btn.dataset.kur);
      setText('birim-kur-hint', anaMi
        ? 'Ana para biriminin kuru tanım gereği daima 1\'dir.'
        : 'Boş bırakılırsa mevcut kur korunur.');
      openModal('modal-birim');
    });
  });

  /* =========================================================
   *  KATEGORİ MODALI
   * ========================================================= */
  const tForm = document.getElementById('form-tur');
  function turModalYeni() {
    if (!tForm) return;
    tForm.reset();
    setVal('tur-action', 'tur_ekle');
    setVal('tur-id', '');
    setText('modal-tur-baslik', 'Yeni Kategori');
    setVal('tur-renk', '#0E9384');
  }
  const btnYeniTur = document.getElementById('btn-yeni-tur');
  if (btnYeniTur) btnYeniTur.addEventListener('click', () => { turModalYeni(); openModal('modal-tur'); });

  document.querySelectorAll('[data-tur-duzenle]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (!tForm) return;
      tForm.reset();
      setVal('tur-action', 'tur_duzenle');
      setVal('tur-id', btn.dataset.id);
      setText('modal-tur-baslik', 'Kategoriyi Düzenle');
      setVal('tur-ad', btn.dataset.ad || '');
      setVal('tur-renk', /^#[0-9A-Fa-f]{6}$/.test(btn.dataset.renk || '') ? btn.dataset.renk : '#0E9384');
      setVal('tur-hedef', numStr(btn.dataset.hedef));
      setVal('tur-sira', btn.dataset.sira || '0');
      openModal('modal-tur');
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

  const sembol = PF.anaSembol || '';

  function doughnutTooltip(ctx) {
    const toplam = ctx.dataset.data.reduce((a, b) => a + b, 0);
    const pay = toplam > 0 ? (ctx.parsed / toplam * 100).toFixed(1) : '0';
    return ' ' + ctx.label + ': ' + fmt.format(ctx.parsed) + ' ' + sembol + ' (%' + pay + ')';
  }

  /* --- Kategori dağılımı --- */
  const chKat = document.getElementById('ch-kat');
  if (chKat && PF.kat && PF.kat.labels.length) {
    new Chart(chKat, {
      type: 'doughnut',
      data: { labels: PF.kat.labels, datasets: [{ data: PF.kat.values, backgroundColor: PF.kat.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '58%',
        plugins: { legend: { position: 'right' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  }

  /* --- Kategori içi alt dağılımlar --- */
  document.querySelectorAll('.ch-alt').forEach(cv => {
    const idx = parseInt(cv.dataset.alt, 10);
    const c = (PF.alt || [])[idx];
    if (!c) return;
    new Chart(cv, {
      type: 'doughnut',
      data: { labels: c.labels, datasets: [{ data: c.values, backgroundColor: c.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '55%',
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  });

  /* --- Portföy değeri zaman serisi --- */
  const chZaman = document.getElementById('ch-zaman');
  if (chZaman && PF.zaman && PF.zaman.length >= 2) {
    new Chart(chZaman, {
      type: 'line',
      data: {
        labels: PF.zaman.map(p => p.t),
        datasets: [{
          label: 'Portföy değeri',
          data: PF.zaman.map(p => p.v),
          borderColor: '#0E9384', backgroundColor: 'rgba(14,147,132,.10)',
          fill: true, tension: .25, pointRadius: PF.zaman.length > 60 ? 0 : 2.5, borderWidth: 2
        }]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { label: ctx => ' ' + fmt.format(ctx.parsed.y) + ' ' + sembol } }
        },
        scales: {
          x: { ticks: { maxTicksLimit: 8, maxRotation: 0 } },
          y: { ticks: { callback: v => fmt4.format(v) } }
        }
      }
    });
  }

  /* --- Hedef vs gerçekleşen dağılım --- */
  const chHedef = document.getElementById('ch-hedef');
  if (chHedef && PF.hedef) {
    new Chart(chHedef, {
      type: 'bar',
      data: {
        labels: PF.hedef.labels,
        datasets: [
          { label: 'Hedef %', data: PF.hedef.hedef, backgroundColor: 'rgba(16,25,43,.22)', borderRadius: 4 },
          { label: 'Gerçekleşen %', data: PF.hedef.gercek, backgroundColor: '#0E9384', borderRadius: 4 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': %' + fmt.format(ctx.parsed.y) } } },
        scales: { y: { beginAtZero: true, ticks: { callback: v => '%' + v } } }
      }
    });
  }

  /* --- Getiri karşılaştırma (kıyas) ---
     Varlık sayısı arttıkça çubuklar okunamayacak kadar daralıyordu.
     Artık grafik yalnızca KULLANICININ SEÇTİĞİ varlıkları (en fazla
     PF.kiyas.maks adet) çizer; seçim değişince yerinde güncellenir. */
  const chKiyas = document.getElementById('ch-kiyas');
  if (chKiyas && PF.kiyas && PF.kiyas.labels.length) {
    const K = PF.kiyas;
    const maks = K.maks || 10;
    const secici = document.getElementById('kiyas-secici');
    const sayacEl = document.getElementById('kiyas-sayac');
    const uyariEl = document.getElementById('kiyas-uyari');
    const kutular = secici ? Array.from(secici.querySelectorAll('[data-kiyas-kutu]')) : [];

    /** Seçili varlık id'lerini (checkbox sırasına göre) döndürür */
    function secililer() {
      return kutular.filter(k => k.checked).map(k => parseInt(k.value, 10));
    }

    /** Seçili id listesine göre grafik veri kümesini kurar */
    function veriKur() {
      const sec = secililer();
      const idx = sec.map(id => K.ids.indexOf(id)).filter(i => i >= 0);
      return {
        labels: idx.map(i => K.labels[i]),
        datasets: [
          { label: 'Nominal', data: idx.map(i => K.nominal[i]), backgroundColor: '#10192B', borderRadius: 3 },
          { label: 'Reel',    data: idx.map(i => K.reel[i]),    backgroundColor: '#0E9384', borderRadius: 3 },
          { label: (PF.usdKod || 'USD') + ' bazında', data: idx.map(i => K.usd[i]), backgroundColor: '#2F6FED', borderRadius: 3 },
          { label: 'Altın bazında', data: idx.map(i => K.altin[i]), backgroundColor: '#C99700', borderRadius: 3 }
        ]
      };
    }

    // Varsayılan seçim: portföydeki en büyük N varlık
    const varsayilan = Array.isArray(K.varsayilan) ? K.varsayilan : K.ids.slice(0, maks);
    kutular.forEach(k => { k.checked = varsayilan.indexOf(parseInt(k.value, 10)) >= 0; });

    const kiyasChart = new Chart(chKiyas, {
      type: 'bar',
      data: veriKur(),
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + (ctx.parsed.y === null ? '—' : (ctx.parsed.y > 0 ? '+' : '') + fmt.format(ctx.parsed.y) + '%') } } },
        scales: { y: { ticks: { callback: v => v + '%' }, grid: { color: c => c.tick.value === 0 ? '#9AA2B1' : '#ECEEF2' } } }
      }
    });

    function yenile() {
      const sec = secililer();
      if (sayacEl) sayacEl.textContent = String(sec.length);
      // Sınıra ulaşıldıysa işaretsiz kutular kilitlenir
      const dolu = sec.length >= maks;
      kutular.forEach(k => {
        k.disabled = dolu && !k.checked;
        const oge = k.closest('[data-kiyas-oge]');
        if (oge) {
          oge.classList.toggle('secili', k.checked);
          oge.classList.toggle('kilitli', k.disabled);
        }
      });
      if (uyariEl) uyariEl.hidden = !dolu;
      const d = veriKur();
      kiyasChart.data.labels = d.labels;
      kiyasChart.data.datasets.forEach((ds, i) => { ds.data = d.datasets[i].data; });
      kiyasChart.update();
    }

    kutular.forEach(k => k.addEventListener('change', yenile));
    if (secici) {
      secici.querySelectorAll('[data-kiyas-eylem]').forEach(btn => {
        btn.addEventListener('click', () => {
          const e = btn.dataset.kiyasEylem;
          if (e === 'temizle') kutular.forEach(k => { k.checked = false; });
          if (e === 'buyuk')   kutular.forEach(k => { k.checked = varsayilan.indexOf(parseInt(k.value, 10)) >= 0; });
          yenile();
        });
      });
    }
    yenile();
  }

  /* --- Geçmiş tarih: o günkü dağılım --- */
  const chGecmis = document.getElementById('ch-gecmis');
  if (chGecmis && PF.gecmis && PF.gecmis.labels.length) {
    new Chart(chGecmis, {
      type: 'doughnut',
      data: { labels: PF.gecmis.labels, datasets: [{ data: PF.gecmis.values, backgroundColor: PF.gecmis.colors, borderWidth: 2, borderColor: '#FFFFFF' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '58%',
        plugins: { legend: { position: 'right' }, tooltip: { callbacks: { label: doughnutTooltip } } }
      }
    });
  }

  /* --- Enflasyon endeksi --- */
  const chEnf = document.getElementById('ch-enf');
  if (chEnf && PF.enf && PF.enf.length) {
    const renkler = ['#C0293B', '#2F6FED', '#0E9384', '#B45309', '#7C3AED', '#65A30D'];
    const tumAylar = new Set();
    PF.enf.forEach(s => s.points.forEach(p => tumAylar.add(p.ym)));
    const labels = Array.from(tumAylar).sort();
    const datasets = PF.enf.map((s, i) => {
      const map = {};
      s.points.forEach(p => { map[p.ym] = p.v; });
      return {
        label: s.kod + ' endeksi',
        data: labels.map(l => map[l] !== undefined ? map[l] : null),
        borderColor: renkler[i % renkler.length],
        backgroundColor: 'transparent',
        spanGaps: true, tension: .2, pointRadius: 2.5, borderWidth: 2
      };
    });
    new Chart(chEnf, {
      type: 'line',
      data: { labels: labels, datasets: datasets },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + fmt.format(ctx.parsed.y) } } },
        scales: { x: { ticks: { maxTicksLimit: 10, maxRotation: 0 } } }
      }
    });
  }
});
