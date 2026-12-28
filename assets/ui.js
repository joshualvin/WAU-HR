// Small helpers for every page of the HR shell and the portal.
(function () {
  var d = document, b = d.body, timer;
  function off() { clearTimeout(timer); b.classList.remove('loading'); }
  function on() { off(); b.classList.add('loading'); timer = setTimeout(off, 15000); }   // a download leaves the page open, so the bar also stops by itself
  // a thin bar on top while the next page is on its way
  d.addEventListener('click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a || e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.target || a.hasAttribute('download')) return;
    if (a.origin !== location.origin || /[?&]csv=|filedl\.php/.test(a.search + a.pathname) || (a.hash && a.pathname === location.pathname && a.search === location.search)) return;
    on();
  });
  // a form is sent once: a second click while the first is on its way would save the same thing twice
  d.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented) return;
    if (f.target) return;
    if ((f.method || '').toLowerCase() === 'post') {
      if (f.dataset.sent) { e.preventDefault(); return; }
      f.dataset.sent = '1';
      setTimeout(function () { delete f.dataset.sent; }, 15000);
    }
    on();
  });
  window.addEventListener('pageshow', function () {
    off();
    d.querySelectorAll('form[data-sent]').forEach(function (f) { delete f.dataset.sent; });
  });
  // tabs wider than a phone: the open one in the middle, so its neighbours can be seen
  d.querySelectorAll('.p-top nav a.on, .tabs a.on').forEach(function (a) {
    var p = a.parentElement;
    p.scrollLeft += a.getBoundingClientRect().left - p.getBoundingClientRect().left - (p.clientWidth - a.offsetWidth) / 2;
  });
  // phone menu: tap beside it or press Escape to close it
  d.addEventListener('click', function (e) { if (b.classList.contains('drawer') && !e.target.closest('.rail, .only-mobile')) b.classList.remove('drawer'); });
  d.addEventListener('keydown', function (e) { if (e.key === 'Escape') b.classList.remove('drawer'); });
})();
