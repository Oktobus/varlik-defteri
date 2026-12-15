/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * ÇIKTI sayfası — yalnızca "Yazdır" düğmesi.
 * Rapor tamamen sunucu tarafında (PHP) render edilir; grafikler saf SVG,
 * çubuklar saf CSS'tir — bu dosya olmasa da rapor eksiksiz görüntülenir
 * ve yazdırılabilir. Tek iş: window.print() tetiklemek.
 */
document.addEventListener('DOMContentLoaded', () => {
  const btn = document.getElementById('ci-btn-print');
  if (btn) btn.addEventListener('click', () => window.print());

  // Dönem seçimi değişince formu otomatik gönder (CSP: inline onchange yasak)
  const hazir = document.getElementById('ci-hazir');
  const yilAy = document.getElementById('ci-yilay');

  /** "Yıl / ay seç…" seçilince yıl+ay kutuları görünür olur */
  function yilAyGorunum() {
    if (!hazir || !yilAy) return;
    yilAy.hidden = hazir.value !== 'secim';
  }
  if (hazir) {
    hazir.addEventListener('change', () => {
      yilAyGorunum();
      // "Yıl / ay seç…" ilk seçildiğinde hemen gönderme; kullanıcı önce
      // yıl/ay seçsin. Diğer hazır seçeneklerde doğrudan raporu yenile.
      if (hazir.value !== 'secim') hazir.form.submit();
    });
    yilAyGorunum();
  }
  document.querySelectorAll('#ci-yil, #ci-ay').forEach(s => {
    s.addEventListener('change', () => s.form.submit());
  });
});
