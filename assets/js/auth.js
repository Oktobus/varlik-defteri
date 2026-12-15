/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
document.addEventListener('DOMContentLoaded', () => {

  /* ---------- Parola göster/gizle ---------- */
  document.querySelectorAll('.toggle-pass').forEach(btn => {
    btn.addEventListener('click', () => {
      const input = document.getElementById(btn.dataset.target);
      if (!input) return;
      const isPass = input.type === 'password';
      input.type = isPass ? 'text' : 'password';
      btn.textContent = isPass ? 'GİZLE' : 'GÖSTER';
    });
  });

  /* ---------- Parola güç ölçer ---------- */
  const passInput = document.getElementById('password');
  const strengthBars = document.querySelectorAll('.strength-meter span');
  const strengthHint = document.getElementById('strength-hint');

  function scorePassword(pw) {
    let score = 0;
    if (pw.length >= 8) score++;
    if (pw.length >= 12) score++;
    if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
    if (/[0-9]/.test(pw)) score++;
    if (/[^A-Za-z0-9]/.test(pw)) score++;
    return Math.min(score, 4);
  }

  if (passInput && strengthBars.length) {
    passInput.addEventListener('input', () => {
      const score = scorePassword(passInput.value);
      const colors = ['#C0293B', '#C0293B', '#B45309', '#0E9384', '#0E9384'];
      const labels = ['Çok zayıf', 'Zayıf', 'Orta', 'İyi', 'Güçlü'];
      strengthBars.forEach((bar, i) => {
        bar.style.background = i < score ? colors[score] : 'var(--border)';
      });
      if (strengthHint) {
        strengthHint.textContent = passInput.value.length ? labels[score] : '';
        strengthHint.className = 'field-hint ' + (score >= 3 ? 'ok' : (score >= 1 ? 'muted' : 'err'));
      }
    });
  }

  /* ---------- Kullanıcı adı uygunluk kontrolü (AJAX) ---------- */
  const usernameInput = document.getElementById('username');
  const usernameHint = document.getElementById('username-hint');
  let usernameTimer = null;

  if (usernameInput && usernameHint) {
    usernameInput.addEventListener('input', () => {
      const val = usernameInput.value.trim();
      clearTimeout(usernameTimer);
      usernameInput.classList.remove('valid', 'invalid');

      if (!val) {
        usernameHint.textContent = '';
        return;
      }

      if (!/^[a-zA-Z0-9_]{3,20}$/.test(val)) {
        usernameHint.textContent = '3-20 karakter, sadece harf/rakam/_ kullanılabilir';
        usernameHint.className = 'field-hint err';
        usernameInput.classList.add('invalid');
        return;
      }

      usernameHint.textContent = 'kontrol ediliyor...';
      usernameHint.className = 'field-hint muted';

      usernameTimer = setTimeout(() => {
        fetch('ajax/check_username.php?username=' + encodeURIComponent(val))
          .then(r => r.json())
          .then(data => {
            if (data.available) {
              usernameHint.textContent = '✓ kullanılabilir';
              usernameHint.className = 'field-hint ok';
              usernameInput.classList.add('valid');
            } else {
              usernameHint.textContent = '✕ bu kullanıcı adı alınmış';
              usernameHint.className = 'field-hint err';
              usernameInput.classList.add('invalid');
            }
          })
          .catch(() => {
            usernameHint.textContent = '';
          });
      }, 450);
    });
  }

  /* ---------- Kayıt formu: parola eşleşme kontrolü ---------- */
  const form = document.getElementById('register-form');
  const pass2 = document.getElementById('password_confirm');
  if (form && passInput && pass2) {
    form.addEventListener('submit', (e) => {
      if (passInput.value !== pass2.value) {
        e.preventDefault();
        const hint = document.getElementById('confirm-hint');
        if (hint) {
          hint.textContent = 'Parolalar eşleşmiyor';
          hint.className = 'field-hint err';
        }
      }
    });
    pass2.addEventListener('input', () => {
      const hint = document.getElementById('confirm-hint');
      if (!hint) return;
      if (!pass2.value) { hint.textContent = ''; return; }
      if (pass2.value === passInput.value) {
        hint.textContent = '✓ eşleşiyor';
        hint.className = 'field-hint ok';
      } else {
        hint.textContent = 'parolalar eşleşmiyor';
        hint.className = 'field-hint err';
      }
    });
  }

  /* ---------- 6 haneli PIN kutuları (otomatik ilerleme + yapıştırma desteği) ---------- */
  const pinGroups = document.querySelectorAll('.pin-boxes');
  pinGroups.forEach((group, groupIdx) => {
    const inputs = Array.from(group.querySelectorAll('input'));
    const hiddenTarget = document.getElementById(group.dataset.hiddenInput || '');

    function syncHidden() {
      if (hiddenTarget) {
        hiddenTarget.value = inputs.map(i => i.value).join('');
      }
    }

    inputs.forEach((input, idx) => {
      input.addEventListener('input', () => {
        input.value = input.value.replace(/[^0-9]/g, '').slice(0, 1);
        if (input.value && idx < inputs.length - 1) {
          inputs[idx + 1].focus();
        }
        syncHidden();
        if (inputs.every(i => i.value.length === 1)) {
          const formEl = group.closest('form');
          if (formEl) {
            formEl.dispatchEvent(new Event('pin-complete'));
          }
        }
      });

      input.addEventListener('keydown', (e) => {
        if (e.key === 'Backspace' && !input.value && idx > 0) {
          inputs[idx - 1].focus();
        }
      });

      input.addEventListener('paste', (e) => {
        e.preventDefault();
        const pasted = (e.clipboardData || window.clipboardData).getData('text').replace(/[^0-9]/g, '');
        pasted.split('').slice(0, inputs.length).forEach((ch, i) => {
          if (inputs[i]) inputs[i].value = ch;
        });
        syncHidden();
        const nextEmpty = inputs.find(i => !i.value);
        (nextEmpty || inputs[inputs.length - 1]).focus();
      });
    });

    if (inputs[0] && groupIdx === 0) {
      setTimeout(() => inputs[0].focus(), 150);
    }
  });

  /* ---------- Avatar dropdown menüsü (masaüstü) ---------- */
  const avatarBtn = document.getElementById('avatar-btn');
  const dropdownPanel = document.getElementById('dropdown-panel');
  if (avatarBtn && dropdownPanel) {
    avatarBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      dropdownPanel.classList.toggle('open');
    });
    document.addEventListener('click', (e) => {
      if (!dropdownPanel.contains(e.target) && e.target !== avatarBtn) {
        dropdownPanel.classList.remove('open');
      }
    });
  }

  /* ---------- Mobil sağdan açılan menü ---------- */
  const menuBtn = document.getElementById('menu-btn');
  const mobileMenu = document.getElementById('mobile-menu');
  const mobileOverlay = document.getElementById('mobile-menu-overlay');
  const mobileMenuClose = document.getElementById('mobile-menu-close');

  function openMobileMenu() {
    if (mobileMenu) mobileMenu.classList.add('open');
    if (mobileOverlay) mobileOverlay.classList.add('open');
  }
  function closeMobileMenu() {
    if (mobileMenu) mobileMenu.classList.remove('open');
    if (mobileOverlay) mobileOverlay.classList.remove('open');
  }
  if (menuBtn) menuBtn.addEventListener('click', openMobileMenu);
  if (mobileMenuClose) mobileMenuClose.addEventListener('click', closeMobileMenu);
  if (mobileOverlay) mobileOverlay.addEventListener('click', closeMobileMenu);

  /* ---------- Profil fotoğrafı önizleme (ayarlar sayfası) ---------- */
  const photoInput = document.getElementById('profile_photo_input');
  const photoPreview = document.getElementById('photo-preview-img');
  if (photoInput && photoPreview) {
    photoInput.addEventListener('change', () => {
      const file = photoInput.files && photoInput.files[0];
      if (!file) return;
      const reader = new FileReader();
      reader.onload = (e) => {
        photoPreview.innerHTML = '<img src="' + e.target.result + '" alt="Önizleme">';
      };
      reader.readAsDataURL(file);
      const label = document.getElementById('file-selected-name');
      if (label) label.textContent = file.name;
    });
  }

  /* ---------- Dashboard sekmeleri (Genel Bakış / Ayarlar) ---------- */
  const tabButtons = document.querySelectorAll('[data-tab-target]');
  const tabPanels = document.querySelectorAll('[data-tab-panel]');
  function activateTab(name) {
    tabButtons.forEach(b => b.classList.toggle('active', b.dataset.tabTarget === name));
    tabPanels.forEach(p => p.classList.toggle('active', p.dataset.tabPanel === name));
  }
  if (tabButtons.length) {
    tabButtons.forEach(btn => {
      btn.addEventListener('click', () => {
        activateTab(btn.dataset.tabTarget);
        closeMobileMenu();
        if (dropdownPanel) dropdownPanel.classList.remove('open');
        history.replaceState(null, '', '?tab=' + btn.dataset.tabTarget);
      });
    });
    const initialTab = new URLSearchParams(window.location.search).get('tab') || 'overview';
    activateTab(initialTab);
  }

  /* ---------- Saat (İstanbul) ---------- */
  const clockEl = document.getElementById('live-clock');
  if (clockEl) {
    function tick() {
      const now = new Date();
      clockEl.textContent = now.toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
    tick();
    setInterval(tick, 1000);
  }
});
