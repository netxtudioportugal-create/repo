// Progressive enhancement only: every flow works without JavaScript.
(function () {
  // Onboarding: enable the start button once the notice is acknowledged.
  var ack = document.getElementById('ack');
  var ackBtn = document.getElementById('ackBtn');
  if (ack && ackBtn) {
    var sync = function () { ackBtn.disabled = !ack.checked; };
    ack.addEventListener('change', sync);
    sync();
  }

  // Timed set: display the server deadline. The server enforces it either way.
  var timer = document.getElementById('timer');
  if (timer && timer.dataset.endsAt) {
    var ends = Date.parse(timer.dataset.endsAt);
    var form = document.getElementById('finishForm');
    var warnBox = document.getElementById('timeWarning');
    var warnings = {};
    try { warnings = JSON.parse(timer.dataset.warnings || '{}'); } catch (e) { warnings = {}; }
    var shown = warnBox && !warnBox.hidden ? warnBox.textContent : '';
    var tick = function () {
      var ms = Math.max(0, ends - Date.now());
      var m = Math.floor(ms / 60000), s = Math.floor((ms % 60000) / 1000);
      timer.textContent = m + ':' + String(s).padStart(2, '0');
      // The smallest warning point not yet passed below: 15, 5 or 1 minutes left.
      var text = '';
      Object.keys(warnings).map(Number).sort(function (a, b) { return b - a; }).forEach(function (at) {
        if (ms / 1000 <= at) text = warnings[at];
      });
      if (warnBox && text && text !== shown) {
        warnBox.textContent = text;
        warnBox.hidden = false;
        shown = text;
      }
      if (ms <= 0) {
        clearInterval(id);
        if (form) form.submit();
      }
    };
    var id = setInterval(tick, 1000);
    tick();
  }

  // Device time zone, for showing record times in the viewer's own zone.
  // Display only: stored times are always UTC and set by the server.
  try {
    var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (tz && document.cookie.indexOf('tz=' + encodeURIComponent(tz)) === -1) {
      document.cookie = 'tz=' + encodeURIComponent(tz) + '; path=/; max-age=31536000; samesite=lax' + (location.protocol === 'https:' ? '; secure' : '');
    }
  } catch (e) { /* no Intl: times are shown in the reference zone only */ }

  // Language menu: close on Escape.
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector('details.langwrap[open]');
    if (open) { open.removeAttribute('open'); open.querySelector('summary').focus(); }
  });
})();
