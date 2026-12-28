// WAU ERP's date picker (wau-erp/ui/erp/js/12-datepicker.js), kept the same: every input[type=date] gets a button and a calendar, Monday first.
// The input stays for its value, min, max, required and its input / change events. Opt out with class "no-dp". Styles: .dp-* in kit.css.
// Keyboard: arrows a day / a week, Home / End the week, PageUp / PageDown a month (Shift: a year), Enter picks, Escape closes.
(function(){
  const esc = s => String(s).replace(/[&<>"]/g, c => ({"&":"&amp;", "<":"&lt;", ">":"&gt;", '"':"&quot;"}[c]));
  const PROTO = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value");
  const ICON = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><rect x="2" y="3" width="12" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="1.3"/><path d="M2 6.5h12M5.5 1.8v2.4M10.5 1.8v2.4" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>';
  const ARROW = d => `<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="${d ? "M6 3.5 10.5 8 6 12.5" : "M10 3.5 5.5 8 10 12.5"}" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
  const parse = s => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || ""); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null; };
  const loc = () => "id-ID";
  const label = s => { const d = parse(s); return d ? d.toLocaleDateString(loc(), {day:"numeric", month:"short", year:"numeric"}) : ""; };
  let pop = null, cur = null, view = null, focusDay = null;

  function enhance(inp){
    if(inp.dataset.dp || inp.classList.contains("no-dp")) return;
    inp.dataset.dp = "1";
    const b = document.createElement("button");
    b.type = "button"; b.className = "dp-trigger"; b.setAttribute("aria-haspopup", "dialog"); b.setAttribute("aria-expanded", "false");
    inp.dpName = inp.getAttribute("aria-label") || (inp.labels[0] ? inp.labels[0].textContent.trim().split("\n")[0] : "");
    inp.after(b); inp.classList.add("dp-native"); inp.tabIndex = -1;
    b.dp = inp; inp.dpBtn = b; paint(inp);
    // the screens set .value from code: keep the button in step
    Object.defineProperty(inp, "value", { configurable:true, get(){ return PROTO.get.call(this); }, set(v){ PROTO.set.call(this, v); paint(this); } });
    inp.addEventListener("focus", () => b.focus());
  }
  function paint(inp){
    const b = inp.dpBtn; if(!b) return; const v = PROTO.get.call(inp), t = label(v);
    b.disabled = inp.disabled;
    b.innerHTML = `${ICON}<span class="${t ? "" : "dp-ph"}">${esc(t || "Pilih tanggal")}</span>`;
    b.setAttribute("aria-label", `${inp.dpName ? inp.dpName + ": " : ""}${t || "Pilih tanggal"}`);
  }
  function scan(root){ (root.querySelectorAll ? root : document).querySelectorAll('input[type="date"]:not([data-dp])').forEach(enhance); }

  function open(b){
    const inp = b.dp; if(!inp || inp.disabled) return;
    close(false); cur = inp;
    const sel = parse(PROTO.get.call(inp)), today = new Date();
    focusDay = sel || clamp(new Date(today.getFullYear(), today.getMonth(), today.getDate()));
    view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1);
    pop = document.createElement("div"); pop.className = "dp-pop"; pop.setAttribute("role", "dialog"); pop.setAttribute("aria-label", "Pilih tanggal");
    (inp.closest("dialog[open]") || document.body).appendChild(pop);   // in a modal dialog: outside it everything is inert and drawn under it
    b.setAttribute("aria-expanded", "true");
    draw(); place(); pop.querySelector(".dp-day[tabindex='0']")?.focus();
  }
  function close(refocus){
    if(!pop) return; const inp = cur; pop.remove(); pop = null; cur = null;
    if(inp?.dpBtn){ inp.dpBtn.setAttribute("aria-expanded", "false"); if(refocus) inp.dpBtn.focus(); }
  }
  const bound = k => { const s = cur && cur.getAttribute(k); return parse(s); };
  function clamp(d){ const lo = bound("min"), hi = bound("max"); if(lo && d < lo) return lo; if(hi && d > hi) return hi; return d; }
  const off = d => { const lo = bound("min"), hi = bound("max"); return (lo && d < lo) || (hi && d > hi); };

  function draw(){
    const sel = parse(PROTO.get.call(cur)), todayIso = iso(new Date()), y = view.getFullYear(), m = view.getMonth();
    const first = (new Date(y, m, 1).getDay() + 6) % 7;   // Monday first, as Indonesian calendars
    const start = new Date(y, m, 1 - first), days = [];
    for(let i = 0; i < 42; i++) days.push(new Date(start.getFullYear(), start.getMonth(), start.getDate() + i));
    const wd = []; for(let i = 0; i < 7; i++) wd.push(new Date(2024, 0, 1 + i).toLocaleDateString(loc(), {weekday:"short"}).replace(".", ""));
    const months = []; for(let i = 0; i < 12; i++) months.push(new Date(2024, i, 1).toLocaleDateString(loc(), {month:"long"}));
    const lo = bound("min"), hi = bound("max"), y0 = Math.min(y - 10, lo ? lo.getFullYear() : y - 10), y1 = Math.max(y + 3, hi ? hi.getFullYear() : y + 3);
    const years = []; for(let i = y1; i >= y0; i--) years.push(i);
    const fi = iso(focusDay);
    pop.innerHTML = `<div class="dp-head">
        <button type="button" class="dp-nav" data-dp="prev" aria-label="${esc("Bulan sebelumnya")}">${ARROW(0)}</button>
        <div class="dp-cap"><label class="dp-sel"><span style="position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)">${"Bulan"}</span><select data-dp="month">${months.map((n, i) => `<option value="${i}"${i === m ? " selected" : ""}>${esc(n)}</option>`).join("")}</select></label>
          <label class="dp-sel"><span style="position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)">${"Tahun"}</span><select data-dp="year">${years.map(v => `<option${v === y ? " selected" : ""}>${v}</option>`).join("")}</select></label></div>
        <button type="button" class="dp-nav" data-dp="next" aria-label="${esc("Bulan berikutnya")}">${ARROW(1)}</button></div>
      <table class="dp-grid" role="grid"><thead><tr>${wd.map(w => `<th scope="col">${esc(w)}</th>`).join("")}</tr></thead>
        <tbody>${[0, 1, 2, 3, 4, 5].map(r => `<tr>${days.slice(r * 7, r * 7 + 7).map(d => { const v = iso(d), cls = ["dp-day"];
          if(d.getMonth() !== m) cls.push("out"); if(v === todayIso) cls.push("today"); if(sel && v === iso(sel)) cls.push("sel");
          return `<td><button type="button" class="${cls.join(" ")}" data-day="${v}" tabindex="${v === fi ? 0 : -1}"${off(d) ? " disabled" : ""} aria-label="${esc(d.toLocaleDateString(loc(), {weekday:"long", day:"numeric", month:"long", year:"numeric"}))}"${sel && v === iso(sel) ? ' aria-pressed="true"' : ""}${v === todayIso ? ' aria-current="date"' : ""}>${d.getDate()}</button></td>`; }).join("")}</tr>`).join("")}</tbody></table>
      <div class="dp-foot"><button type="button" class="btn small" data-dp="today"${off(new Date()) ? " disabled" : ""}>${"Hari ini"}</button>${cur.required ? "" : `<button type="button" class="btn small" data-dp="clear">${"Kosongkan"}</button>`}</div>`;
  }
  function place(){
    if(!pop || !cur) return; const b = cur.dpBtn;
    if(matchMedia("(max-width: 560px)").matches){ pop.classList.add("sheet"); pop.style.left = pop.style.top = ""; return; }
    pop.classList.remove("sheet");
    const r = b.getBoundingClientRect(), p = pop.getBoundingClientRect(), pad = 8;
    let top = r.bottom + 6; if(top + p.height > innerHeight - pad && r.top - p.height - 6 > pad) top = r.top - p.height - 6;
    pop.style.top = Math.max(pad, top) + "px"; pop.style.left = Math.min(Math.max(pad, r.left), innerWidth - p.width - pad) + "px";
  }
  function pick(v){
    const inp = cur; PROTO.set.call(inp, v); paint(inp); close(true);
    inp.dispatchEvent(new Event("input", {bubbles:true})); inp.dispatchEvent(new Event("change", {bubbles:true}));
  }
  function move(d){ focusDay = clamp(d); if(focusDay.getMonth() !== view.getMonth() || focusDay.getFullYear() !== view.getFullYear()) view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1);
    draw(); pop.querySelector(".dp-day[tabindex='0']")?.focus(); }

  document.addEventListener("click", e => {
    const t = e.target.closest(".dp-trigger"); if(t){ e.preventDefault(); (pop && cur === t.dp) ? close(true) : open(t); return; }
    if(!pop) return;
    if(!e.target.closest(".dp-pop")){ close(false); return; }
    const a = e.target.closest("[data-dp],[data-day]"); if(!a || a.disabled) return;
    if(a.dataset.day) pick(a.dataset.day);
    else if(a.dataset.dp === "prev"){ view = new Date(view.getFullYear(), view.getMonth() - 1, 1); focusDay = new Date(view); draw(); place(); }
    else if(a.dataset.dp === "next"){ view = new Date(view.getFullYear(), view.getMonth() + 1, 1); focusDay = new Date(view); draw(); place(); }
    else if(a.dataset.dp === "today") pick(iso(new Date()));
    else if(a.dataset.dp === "clear") pick("");
  });
  document.addEventListener("change", e => {
    const s = e.target.closest?.(".dp-pop select"); if(!s) return;
    const y = +pop.querySelector('[data-dp="year"]').value, m = +pop.querySelector('[data-dp="month"]').value;
    view = new Date(y, m, 1); focusDay = new Date(y, m, Math.min(focusDay.getDate(), new Date(y, m + 1, 0).getDate())); draw(); place();
    pop.querySelector(`[data-dp="${s.dataset.dp}"]`)?.focus();
  });
  document.addEventListener("keydown", e => {
    if(!pop) return;
    if(e.key === "Escape"){ e.preventDefault(); close(true); return; }
    if(!e.target.closest(".dp-day")) return;
    const d = new Date(focusDay), k = e.key;
    if(k === "ArrowLeft") d.setDate(d.getDate() - 1); else if(k === "ArrowRight") d.setDate(d.getDate() + 1);
    else if(k === "ArrowUp") d.setDate(d.getDate() - 7); else if(k === "ArrowDown") d.setDate(d.getDate() + 7);
    else if(k === "Home") d.setDate(d.getDate() - (d.getDay() + 6) % 7); else if(k === "End") d.setDate(d.getDate() + 6 - (d.getDay() + 6) % 7);
    else if(k === "PageUp") d.setMonth(d.getMonth() - (e.shiftKey ? 12 : 1)); else if(k === "PageDown") d.setMonth(d.getMonth() + (e.shiftKey ? 12 : 1));
    else return;
    e.preventDefault(); move(d);
  });
  document.addEventListener("focusin", e => { if(pop && !e.target.closest(".dp-pop") && !e.target.closest(".dp-trigger")) close(false); });
  addEventListener("resize", place); addEventListener("scroll", e => { if(pop && !pop.contains(e.target)) place(); }, true);
  // the browser puts typed dates back after Back, and a form's reset, without an event: show them on the buttons too
  const repaint = () => setTimeout(() => document.querySelectorAll("input[data-dp]").forEach(paint), 0);
  addEventListener("pageshow", repaint); document.addEventListener("reset", repaint);
  const start = () => { scan(document); new MutationObserver(ms => { for(const m of ms) for(const n of m.addedNodes) if(n.nodeType === 1) (n.matches?.('input[type="date"]') ? enhance(n) : scan(n)); }).observe(document.body, {childList:true, subtree:true}); };
  document.readyState === "loading" ? document.addEventListener("DOMContentLoaded", start) : start();
})();
