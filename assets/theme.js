// Light / dark: the choice made in the top bar (kept in this browser), or the device's own setting. Loaded in <head>, so a page never shows the other theme first.
(function () {
  var KEY = 'wauhr.theme', root = document.documentElement, device = matchMedia('(prefers-color-scheme: dark)'), choice = '';
  function read() { try { choice = localStorage.getItem(KEY) || ''; } catch (e) {} }
  function apply() {
    root.dataset.theme = choice || (device.matches ? 'dark' : 'light');
    var s = document.getElementById('tema'); if (s) s.value = choice;
  }
  read(); apply();
  device.onchange = apply;
  addEventListener('pageshow', function () { read(); apply(); });   // also when the browser shows an earlier page again
  addEventListener('storage', function (e) { if (e.key === KEY) { read(); apply(); } });   // other open tabs follow
  document.addEventListener('change', function (e) {
    if (e.target.id !== 'tema') return;
    choice = e.target.value; apply();
    try { localStorage.setItem(KEY, choice); } catch (e2) {}
  });
})();
