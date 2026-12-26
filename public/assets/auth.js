(function () {
  'use strict';
  var form = document.getElementById('authForm');
  if (!form) return;
  var mode = form.dataset.mode || 'login';
  var csrf = document.querySelector('meta[name="csrf-token"]').content;
  var alertBox = document.getElementById('authAlert');
  var button = document.getElementById('authSubmit');
  var I18N = {};
  var localeReady = fetch('api.php?action=locale', {
    credentials: 'same-origin', headers: { 'Accept': 'application/json' }
  }).then(function (res) { return res.json(); }).then(function (data) {
    if (data && data.locale) {
      document.documentElement.lang = data.locale;
      I18N = (data.strings && typeof data.strings === 'object') ? data.strings : {};
    }
  }).catch(function () { /* Swedish source text remains usable */ });

  function T(text, params) {
    var out = Object.prototype.hasOwnProperty.call(I18N, text) ? I18N[text] : text;
    if (params) {
      Object.keys(params).forEach(function (key) {
        out = out.split('{' + key + '}').join(String(params[key]));
      });
    }
    return out;
  }

  function showError(message) {
    alertBox.textContent = message;
    alertBox.classList.remove('d-none');
  }

  form.addEventListener('submit', async function (ev) {
    ev.preventDefault();
    await localeReady;
    alertBox.classList.add('d-none');
    var username = document.getElementById('authUsername').value.trim();
    var password = document.getElementById('authPassword').value;
    if (mode === 'setup') {
      var confirm = document.getElementById('authPasswordConfirm').value;
      if (password !== confirm) {
        showError(T('Lösenorden matchar inte.'));
        return;
      }
    }
    button.disabled = true;
    var original = button.textContent;
    button.textContent = T('Arbetar…');
    try {
      var action = mode === 'setup' ? 'setup' : 'login';
      var res = await fetch('api.php?action=' + action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, 'Accept': 'application/json' },
        body: JSON.stringify({ username: username, password: password })
      });
      var data;
      try {
        data = await res.json();
      } catch (e) {
        var type = res.headers.get('Content-Type') || T('okänd innehållstyp');
        var hint = res.status >= 500
          ? T('Servern returnerade en felsida i stället för appens JSON-svar. Felet kan ha uppstått vid PHP-start eller databasåtkomst. Kontrollera PHP-/Apache- eller containerloggen.')
          : T('Servern returnerade ett tomt eller ogiltigt API-svar. Kontrollera PHP-/Apache- eller containerloggen om problemet fortsätter.');
        throw new Error(T('Ogiltigt svar från servern (HTTP {status}, {type}). ', { status: res.status, type: type }) + hint);
      }
      if (!res.ok || data.error) throw new Error(data.error || T('Något gick fel.'));
      window.location.reload();
    } catch (e) {
      showError(e.message || T('Något gick fel.'));
      button.disabled = false;
      button.textContent = original;
    }
  });
})();
