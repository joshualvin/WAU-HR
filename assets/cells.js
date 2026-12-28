// Kartu Shift: click an empty In / Out cell, type the time (815, 0815 or 08:15) and press Enter. It is saved as a manual scan.
// A time typed here can be changed or cleared again until the page is reloaded; scans from the machine cannot.
(function () {
  var csrf = document.currentScript.dataset.csrf, note = document.createElement('div'), timer;
  note.className = 'celltoast no-print';
  note.setAttribute('role', 'status');
  document.body.appendChild(note);
  function say(text, bad) {
    clearTimeout(timer);
    note.textContent = text;
    note.className = 'celltoast no-print show' + (bad ? ' bad' : '');
    timer = setTimeout(function () { note.classList.remove('show'); }, bad ? 7000 : 4000);
  }
  // the same day can be in the table and in the list below it
  function cells(pid, date, jenis) { return document.querySelectorAll('[data-edit="' + pid + '|' + date + '|' + jenis + '"]'); }
  function show(pid, date, times) {
    var day = document.querySelectorAll('table.rep [data-edit^="' + pid + '|' + date + '|"]'), was = [].some.call(day, function (td) { return td.dataset.had; });
    if (day.length === 2 && was !== !!(times.in || times.out)) {   // a day without any scan before: it now counts in Jumlah Kehadiran (7th column), or no longer does
      var c = day[0].parentElement.cells[6];
      c.textContent = +c.textContent + (was ? -1 : 1);
    }
    [['100', times.in], ['101', times.out]].forEach(function (x) {
      cells(pid, date, x[0]).forEach(function (td) {
        td.dataset.had = td.textContent = x[1] || '';
        td.classList.toggle('filled', !!x[1]);
        td.classList.toggle('absen', day.length === 2 && !times.in && !times.out);
        td.classList.toggle('miss', !x[1] && !!(times.in || times.out));
        if (td.closest('#scan-kurang')) td.parentElement.classList.toggle('done', !!x[1]);
      });
    });
    var all = document.querySelectorAll('#scan-kurang tr [data-edit]').length, left = document.querySelectorAll('#scan-kurang tr:not(.done) [data-edit]').length, detail = document.querySelector('.flash.warn .detail');
    if (detail) detail.textContent = left ? 'Sisa ' + left + ' dari ' + all + ' hari.' : 'Semua sudah diisi.';
  }

  function edit(td) {
    if (td.querySelector('input')) return;
    var had = td.dataset.had || '', k = td.dataset.edit.split('|'), busy = false, closed = false, i = document.createElement('input');
    i.type = 'text'; i.inputMode = 'numeric'; i.maxLength = 5; i.value = had; i.className = 'cell'; i.autocomplete = 'off';
    i.setAttribute('aria-label', (k[2] === '100' ? 'Jam masuk ' : 'Jam pulang ') + k[1]);
    td.textContent = ''; td.appendChild(i); i.focus(); i.select();
    function close() { closed = true; td.textContent = had; }
    function save(next, leaving) {
      var v = window.clock24(i.value.trim());
      if (busy || closed) return;
      if (v === had) { close(); if (next) edit(next); return; }
      if (v !== '' && !/^([01]\d|2[0-3]):[0-5]\d$/.test(v)) { say('Isi jam 24 jam, mis. 0815 atau 17:30.', true); if (leaving) close(); else i.select(); return; }
      busy = true; i.disabled = true;
      var f = new URLSearchParams({csrf: csrf, action: 'cell', pegawai_id: k[0], date: k[1], jenis: k[2], time: v, old: had});
      fetch('scans.php', {method: 'POST', body: f}).then(function (r) { return r.text(); }).then(function (t) {
        var r; try { r = JSON.parse(t); } catch (e) { throw new Error(/^Form kedaluwarsa/.test(t) ? t : 'Belum tersimpan. Muat ulang halaman, masuk lagi bila diminta.'); }
        if (r.error) throw new Error(r.error);
        closed = true;
        show(k[0], k[1], r);
        say(v ? 'Jam ' + (k[2] === '100' ? 'masuk' : 'pulang') + ' ' + v + ' disimpan. Klik lagi untuk mengubah.' : 'Jam dihapus.');
        if (next) edit(next);
      }).catch(function (e) {
        busy = false; i.disabled = false; say(e.message === 'Failed to fetch' ? 'Belum tersimpan: server tidak terhubung.' : e.message, true);
        if (leaving) close(); else { i.focus(); i.select(); }
      });
    }
    i.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); save(); }
      else if (e.key === 'Escape') { e.stopPropagation(); close(); td.focus(); }
      else if (e.key === 'Tab') {
        var all = [].slice.call(td.closest('table').querySelectorAll('[data-edit]')), to = all[all.indexOf(td) + (e.shiftKey ? -1 : 1)];
        if (to) { e.preventDefault(); save(to); }
      }
    });
    i.addEventListener('blur', function () { if (!busy) save(null, true); });
  }
  document.addEventListener('click', function (e) { var td = e.target.closest('[data-edit]'); if (td) edit(td); });
  document.addEventListener('keydown', function (e) {   // a cell reached with Tab: Enter or a digit starts typing
    if (e.target.matches('[data-edit]') && (e.key === 'Enter' || /^\d$/.test(e.key))) { e.preventDefault(); edit(e.target); if (e.key !== 'Enter') e.target.querySelector('input').value = e.key; }
  });
})();
