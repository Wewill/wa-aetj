(function () {
  'use strict';

  var STORAGE_HIDDEN = 'wa_aetj_modal_hidden';
  var STORAGE_LANG   = 'wa_aetj_modal_lang';

  document.addEventListener('DOMContentLoaded', function () {
    var overlay = document.getElementById('wa-aetj-modal-overlay');
    if (!overlay) return;

    if (localStorage.getItem(STORAGE_HIDDEN) === '1') return;

    var savedLang = localStorage.getItem(STORAGE_LANG) || 'fr';
    applyLang(overlay, savedLang);

    overlay.classList.add('is-visible');
    document.body.classList.add('wa-aetj-modal-open');

    // Language buttons
    overlay.querySelectorAll('.wa-aetj-lang-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var lang = btn.getAttribute('data-lang');
        applyLang(overlay, lang);
        localStorage.setItem(STORAGE_LANG, lang);
      });
    });

    // "Don't show again" toggle
    var toggle = document.getElementById('wa-aetj-dont-show');
    if (toggle) {
      toggle.addEventListener('change', function () {
        if (toggle.checked) {
          localStorage.setItem(STORAGE_HIDDEN, '1');
        } else {
          localStorage.removeItem(STORAGE_HIDDEN);
        }
      });
    }

    // Close on overlay backdrop click
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) closeModal(overlay);
    });

    // Close on button click (navigation)
    overlay.querySelectorAll('.wa-aetj-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        closeModal(overlay);
      });
    });

    // Close on Escape
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeModal(overlay);
    });
  });

  function applyLang(overlay, lang) {
    // Update language buttons state
    overlay.querySelectorAll('.wa-aetj-lang-btn').forEach(function (btn) {
      var active = btn.getAttribute('data-lang') === lang;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });

    // Toggle lang-specific blocks (content + buttons)
    ['wa-aetj-lang-fr', 'wa-aetj-lang-uk'].forEach(function (cls) {
      var elLang = cls === 'wa-aetj-lang-fr' ? 'fr' : 'uk';
      overlay.querySelectorAll('.' + cls + ':not(.wa-aetj-lang-btn)').forEach(function (el) {
        el.hidden = elLang !== lang;
      });
    });

    // Update "don't show" label text
    var label = overlay.querySelector('.wa-aetj-dont-show-text');
    if (label) {
      label.textContent = label.getAttribute('data-' + lang) || label.getAttribute('data-fr');
    }
  }

  function closeModal(overlay) {
    overlay.classList.remove('is-visible');
    document.body.classList.remove('wa-aetj-modal-open');
  }
})();
