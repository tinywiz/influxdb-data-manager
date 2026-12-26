(function () {
  'use strict';
  var form = document.getElementById('authForm');
  if (!form) return;
  var mode = form.dataset.mode || 'login';
  var csrf = document.querySelector('meta[name="csrf-token"]').content;
  var alertBox = document.getElementById('authAlert');
  var button = document.getElementById('authSubmit');

  function showError(message) {
    alertBox.textContent = message;
    alertBox.classList.remove('d-none');
  }

  form.addEventListener('submit', async function (ev) {
    ev.preventDefault();
    alertBox.classList.add('d-none');
    var username = document.getElementById('authUsername').value.trim();
    var password = document.getElementById('authPassword').value;
    if (mode === 'setup') {
      var confirm = document.getElementById('authPasswordConfirm').value;
      if (password !== confirm) {
        showError('Lösenorden matchar inte.');
        return;
      }
    }
    button.disabled = true;
    var original = button.textContent;
    button.textContent = 'Arbetar…';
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
        throw new Error('Ogiltigt svar från servern (HTTP ' + res.status + ').');
      }
      if (!res.ok || data.error) throw new Error(data.error || 'Något gick fel.');
      window.location.reload();
    } catch (e) {
      showError(e.message || 'Något gick fel.');
      button.disabled = false;
      button.textContent = original;
    }
  });
})();
