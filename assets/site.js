/* Autoservis Pazdera — otevírací doba a formulář. Bez knihoven. */
(() => {
  const d = document;
  const $ = (s, c = d) => c.querySelector(s);
  const $$ = (s, c = d) => [...c.querySelectorAll(s)];
  const CFG = window.PAZDERA || {};

  /* ── otevírací doba: teď otevřeno / zavřeno ──────────── */
  const H = CFG.hours;
  if (H) {
    const fmt = new Intl.DateTimeFormat('cs-CZ', { timeZone: 'Europe/Prague', weekday: 'short', hour: '2-digit', minute: '2-digit', year: 'numeric', month: 'numeric', day: 'numeric', hourCycle: 'h23' });
    const now = () => {
      const p = Object.fromEntries(fmt.formatToParts(new Date()).map((x) => [x.type, x.value]));
      const map = { po: 1, út: 2, st: 3, čt: 4, pá: 5, so: 6, ne: 7 };
      return { dow: map[p.weekday.toLowerCase().replace('.', '')] || 1, min: +p.hour * 60 + +p.minute, y: +p.year, m: +p.month, d: +p.day };
    };
    const toMin = (s) => { const [h, m] = s.split(':').map(Number); return h * 60 + m; };
    const t2s = (m) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`;
    const DN4 = ['', 'v pondělí', 'v úterý', 've středu', 've čtvrtek', 'v pátek', 'v sobotu', 'v neděli'];
    // státní svátky ČR
    const easter = (y) => { const a = y % 19, b = Math.floor(y / 100), c = y % 100, d2 = Math.floor(b / 4), e = b % 4, f = Math.floor((b + 8) / 25), g = Math.floor((b - f + 1) / 3), h = (19 * a + b - d2 - g + 15) % 30, i = Math.floor(c / 4), k = c % 4, l = (32 + 2 * e + 2 * i - h - k) % 7, m = Math.floor((a + 11 * h + 22 * l) / 451); const mo = Math.floor((h + l - 7 * m + 114) / 31), da = ((h + l - 7 * m + 114) % 31) + 1; return new Date(Date.UTC(y, mo - 1, da)); };
    const holiday = (y, m, dd) => {
      if (['1-1', '5-1', '5-8', '7-5', '7-6', '9-28', '10-28', '11-17', '12-24', '12-25', '12-26'].includes(`${m}-${dd}`)) return true;
      const e = easter(y).getTime(), t = Date.UTC(y, m - 1, dd), day = 864e5;
      return t === e - 2 * day || t === e + day;
    };
    const state = () => {
      const n = now();
      if (holiday(n.y, n.m, n.d)) return { s: 'closed', t: 'Dnes je svátek, provoz si ověřte telefonem' };
      const today = (H[n.dow] || []).map((r) => r.split('-').map(toMin));
      for (const [a, b] of today) if (n.min >= a && n.min < b) return { s: 'open', t: `Teď otevřeno, do ${t2s(b)}` };
      const next = today.find(([a]) => a > n.min);
      if (next) {
        const lunch = today.some(([, b]) => b <= n.min);
        return lunch ? { s: 'pause', t: `Polední pauza, znovu od ${t2s(next[0])}` } : { s: 'closed', t: `Teď zavřeno, otevírám v ${t2s(next[0])}` };
      }
      for (let i = 1; i <= 7; i++) {
        const dw = ((n.dow - 1 + i) % 7) + 1, r = H[dw];
        if (r && r.length) return { s: 'closed', t: `Teď zavřeno, otevírám ${i === 1 ? 'zítra' : DN4[dw]} v ${t2s(toMin(r[0].split('-')[0]))}` };
      }
      return { s: 'closed', t: 'Teď zavřeno' };
    };
    const paint = () => {
      const st = state(), n = now();
      $$('[data-open-status]').forEach((el) => { el.dataset.state = st.s; $('span', el).textContent = st.t; });
      $$('[data-days]').forEach((el) => el.classList.toggle('is-today', el.dataset.days.split(',').map(Number).includes(n.dow)));
    };
    paint(); setInterval(paint, 60000);
  }

  /* ── recenze: posouvají se, jen když jich je víc ─────── */
  $$('[data-rev]').forEach((box) => {
    const track = $('.rev__track', box), items = $$('.rev__item', track), dots = $$('.rev__dots i', box);
    if (items.length < 2) return;
    let i = 0, hold = false, t;
    const x = (k) => items[k].offsetLeft - items[0].offsetLeft;
    const mark = () => dots.forEach((dt, k) => dt.classList.toggle('is-on', k === i));
    const go = (k) => {
      i = (k + items.length) % items.length; const L = x(i);
      track.scrollTo({ left: L, behavior: 'smooth' }); mark();
      // pojistka pro prohlížeče, kde plynulé posouvání nedoběhne
      setTimeout(() => { if (Math.abs(track.scrollLeft - L) > 2) track.scrollTo({ left: L }); }, 900);
    };
    track.addEventListener('scroll', () => {
      clearTimeout(t);
      t = setTimeout(() => { let b = 0; items.forEach((_, k) => { if (Math.abs(x(k) - track.scrollLeft) < Math.abs(x(b) - track.scrollLeft)) b = k; }); i = b; mark(); }, 80);
    }, { passive: true });
    $('[data-rev-prev]', box).addEventListener('click', () => go(i - 1));
    $('[data-rev-next]', box).addEventListener('click', () => go(i + 1));
    ['mouseenter', 'focusin', 'touchstart'].forEach((ev) => box.addEventListener(ev, () => { hold = true; }, { passive: true }));
    ['mouseleave', 'focusout'].forEach((ev) => box.addEventListener(ev, () => { hold = false; }));
    mark();
    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) setInterval(() => { if (!hold && !d.hidden) go(i + 1); }, 7000);
  });

  /* ── výběr termínu (kalendář + časy) ─────────────────── */
  const pad = (n) => String(n).padStart(2, '0');
  const iso = (dt) => `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`;
  const DNY = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'];
  const MES = ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];
  $$('[data-pick]').forEach((box) => {
    const hours = CFG.hours || {}, step = +box.dataset.slot || 60, horizon = +box.dataset.horizon || 42;
    const cal = $('[data-pick-cal]', box), slotsEl = $('[data-pick-slots]', box), sel = $('[data-pick-sel]', box);
    const inD = $('input[name="datum"]', box), inT = $('input[name="cas"]', box);
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const first = new Date(today); first.setDate(first.getDate() + 1);
    const last = new Date(today); last.setDate(last.getDate() + horizon);
    let taken = new Set(), view = new Date(first.getFullYear(), first.getMonth(), 1), day = null;
    const daySlots = (dt) => {
      const out = [];
      (hours[((dt.getDay() + 6) % 7) + 1] || []).forEach((rg) => {
        const [a, b] = rg.split('-').map((t) => { const [h, m] = t.split(':'); return +h * 60 + +m; });
        for (let t = a; t + step <= b; t += step) out.push(`${pad(Math.floor(t / 60))}:${pad(t % 60)}`);
      });
      return out;
    };
    const free = (dt) => daySlots(dt).filter((t) => !taken.has(`${iso(dt)} ${t}`));
    const pickable = (dt) => dt >= first && dt <= last && free(dt).length > 0;
    const renderSlots = () => {
      if (!day) { slotsEl.innerHTML = '<p class="pick__hint">Nejdřív vyberte den v kalendáři.</p>'; return; }
      const list = daySlots(day);
      slotsEl.innerHTML = `<p class="pick__day">${DNY[day.getDay()]} ${day.getDate()}. ${day.getMonth() + 1}.</p><div class="pick__times">${list.map((t) => {
        const busy = taken.has(`${iso(day)} ${t}`);
        return `<button type="button" class="pick__t" data-t="${t}"${busy ? ' disabled' : ''} aria-pressed="${inD.value === iso(day) && inT.value === t}">${t.replace(/^0/, '')}${busy ? '<small>obsazeno</small>' : ''}</button>`;
      }).join('')}</div>`;
    };
    const renderCal = () => {
      const y = view.getFullYear(), m = view.getMonth();
      const start = new Date(y, m, 1), offset = (start.getDay() + 6) % 7, days = new Date(y, m + 1, 0).getDate();
      const canPrev = new Date(y, m, 0) >= first, canNext = new Date(y, m + 1, 1) <= last;
      let cells = '';
      for (let k = 0; k < offset; k++) cells += '<span></span>';
      for (let n = 1; n <= days; n++) {
        const dt = new Date(y, m, n), ok = pickable(dt), on = day && iso(dt) === iso(day);
        cells += `<button type="button" class="pick__d${on ? ' is-on' : ''}" data-d="${iso(dt)}"${ok ? '' : ' disabled'} aria-label="${DNY[dt.getDay()]} ${n}. ${m + 1}."${on ? ' aria-pressed="true"' : ''}>${n}</button>`;
      }
      cal.innerHTML = `<div class="pick__head"><button type="button" class="pick__nav" data-nav="-1"${canPrev ? '' : ' disabled'} aria-label="Předchozí měsíc">‹</button><strong>${MES[m]} ${y}</strong><button type="button" class="pick__nav" data-nav="1"${canNext ? '' : ' disabled'} aria-label="Další měsíc">›</button></div><div class="pick__grid"><b>Po</b><b>Út</b><b>St</b><b>Čt</b><b>Pá</b><b>So</b><b>Ne</b>${cells}</div>`;
    };
    const show = () => {
      sel.textContent = inD.value && inT.value ? `Vybraný termín: ${DNY[new Date(inD.value + 'T12:00').getDay()]} ${+inD.value.slice(8)}. ${+inD.value.slice(5, 7)}. v ${inT.value.replace(/^0/, '')}` : '';
      box.classList.toggle('is-done', !!(inD.value && inT.value));
    };
    cal.addEventListener('click', (e) => {
      const nb = e.target.closest('[data-nav]'); if (nb) { view = new Date(view.getFullYear(), view.getMonth() + +nb.dataset.nav, 1); renderCal(); return; }
      const db = e.target.closest('[data-d]'); if (!db || db.disabled) return;
      day = new Date(db.dataset.d + 'T00:00'); renderCal(); renderSlots();
      if (matchMedia('(max-width: 860px)').matches) slotsEl.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    });
    slotsEl.addEventListener('click', (e) => {
      const tb = e.target.closest('[data-t]'); if (!tb || tb.disabled) return;
      inD.value = iso(day); inT.value = tb.dataset.t; box.removeAttribute('aria-invalid'); renderSlots(); show();
    });
    box.refresh = async () => {
      try { const r = await fetch(box.dataset.takenUrl, { headers: { Accept: 'application/json' } }); const j = await r.json(); taken = new Set(j.taken || []); } catch (_) { /* bez serveru: všechny termíny volné */ }
      if (inD.value && taken.has(`${inD.value} ${inT.value}`)) { inD.value = ''; inT.value = ''; show(); }
      renderCal(); renderSlots();
    };
    renderCal(); renderSlots(); box.refresh();
    const pf = box.closest('[data-pick-form]');
    if (pf) pf.addEventListener('submit', (e) => { if (!inD.value || !inT.value) { e.preventDefault(); box.setAttribute('aria-invalid', 'true'); const er = $('[data-form-err]', pf); if (er) { er.textContent = 'Vyberte prosím den a čas.'; er.hidden = false; } } });
  });

  /* ── formulář: rezervace termínu ─────────────────────── */
  const form = $('[data-form]');
  if (form) {
    const q = new URLSearchParams(location.search);
    const err = $('[data-form-err]', form);
    form.addEventListener('input', (e) => { if (e.target.getAttribute('aria-invalid') === 'true') e.target.setAttribute('aria-invalid', 'false'); });
    const done = (html) => { $('[data-form-body]', form).innerHTML = html; form.scrollIntoView({ block: 'nearest' }); };
    const okMsg = `<div class="form__msg" role="status"><h3>Díky, žádost dorazila.</h3><p>Ozvu se vám, jakmile to půjde. Když to spěchá, zavolejte na <a href="tel:${CFG.phoneIntl}">${CFG.phone}</a>.</p></div>`;
    form.addEventListener('submit', async (e) => {
      e.preventDefault(); err.hidden = true;
      let bad = null;
      $$('.field [required]', form).forEach((f) => { const v = f.value.trim(); const inv = !v || (f.type === 'tel' && v.replace(/\D/g, '').length < 9); f.setAttribute('aria-invalid', String(inv)); if (inv && !bad) bad = f; });
      if (bad) { err.textContent = 'Vyplňte prosím jméno, telefon a e-mail, ať vám můžu termín potvrdit.'; err.hidden = false; bad.focus(); return; }
      const pick = $('[data-pick]', form);
      if (pick && (!form.datum.value || !form.cas.value)) { err.textContent = 'Vyberte prosím v kalendáři den a čas.'; err.hidden = false; pick.setAttribute('aria-invalid', 'true'); pick.scrollIntoView({ block: 'center', behavior: 'smooth' }); return; }
      const data = new FormData(form);
      if (data.get('web')) return; // past na roboty
      const btn = $('button[type="submit"]', form); btn.disabled = true;
      try {
        const r = await fetch(form.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (j.error === 'slot') { err.textContent = 'Tento termín si mezitím někdo zarezervoval. Vyberte prosím jiný.'; err.hidden = false; if (pick && pick.refresh) pick.refresh(); return; }
        if (j.error === 'email') { err.textContent = 'Zkontrolujte prosím e-mail, na ten vám přijde potvrzení.'; err.hidden = false; form.email.focus(); return; }
        if (!r.ok || !j.ok) throw new Error(j.error || 'send');
        window.pzTrack && window.pzTrack('generate_lead', { form: 'rezervace' });
        done(`<div class="form__msg" role="status"><h3>Díky, rezervace dorazila.</h3><p>Termín ${j.slot || ''} vám potvrdím e-mailem, případně navrhnu jiný. Když to spěchá, zavolejte na <a href="tel:${CFG.phoneIntl}">${CFG.phone}</a>.</p></div>`);
      } catch (_) {
        // záloha: otevřít e-mail s vyplněnou zprávou
        const lines = [['Jméno', 'jmeno'], ['Telefon', 'telefon'], ['E-mail', 'email'], ['Auto', 'vuz'], ['Služba', 'sluzba'], ['Den', 'datum'], ['Čas', 'cas'], ['Popis', 'zprava']]
          .map(([l, k]) => (data.get(k) ? `${l}: ${data.get(k)}` : null)).filter(Boolean).join('\n');
        location.href = `mailto:${CFG.email}?subject=${encodeURIComponent('Žádost z webu — ' + (data.get('jmeno') || ''))}&body=${encodeURIComponent(lines)}`;
        done(`<div class="form__msg" role="status"><h3>Otevřel se vám e-mail s vyplněnou žádostí.</h3><p>Stačí ho odeslat. Kdyby se nic neotevřelo, napište na <a href="mailto:${CFG.email}">${CFG.email}</a> nebo zavolejte <a href="tel:${CFG.phoneIntl}">${CFG.phone}</a>.</p></div>`);
      } finally { btn.disabled = false; }
    });
    if (q.get('odeslano') === '1') done(okMsg);
    if (q.get('chyba') === '1') { err.textContent = `Žádost se nepodařilo odeslat. Zavolejte prosím na ${CFG.phone}, nebo napište na ${CFG.email}.`; err.hidden = false; }
  }
})();

// Oživení: postupné najetí prvků při posouvání a stín hlavičky
(() => {
  const top = document.querySelector('.top');
  const onScroll = () => top && top.classList.toggle('is-scrolled', scrollY > 8);
  addEventListener('scroll', onScroll, { passive: true }); onScroll();
  if (!('IntersectionObserver' in window) || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const els = document.querySelectorAll('.sec > .wrap > h2, .svcs > li, .atf__photo, .atf__txt, .gal figure, .rev, .panel, .road, .steps, .tips');
  document.querySelectorAll('.svc__ic svg > *, .svcp__ic svg > *').forEach((n) => n.setAttribute('pathLength', '1'));
  const io = new IntersectionObserver((es) => es.forEach((e) => { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } }), { rootMargin: '0px 0px -8% 0px' });
  els.forEach((el) => {
    const sib = el.parentElement ? [...el.parentElement.children].indexOf(el) : 0;
    el.style.setProperty('--d', `${Math.min(sib, 6) * 0.08}s`);
    el.classList.add('rv'); io.observe(el);
  });
})();

// Menu Služby: na dotyku / bez myši se otevírá klepnutím, zavře se mimo nebo klávesou Esc
(() => {
  const dd = document.querySelector('[data-dd]');
  if (!dd) return;
  const btn = dd.querySelector('.dd__btn');
  const set = (o) => { dd.classList.toggle('is-open', o); btn.setAttribute('aria-expanded', String(o)); };
  const hoverMenu = matchMedia('(hover: hover) and (min-width: 861px)');
  btn.addEventListener('click', (e) => { if (hoverMenu.matches || matchMedia('(max-width: 860px)').matches) return; if (!dd.classList.contains('is-open')) { e.preventDefault(); set(true); } });
  dd.addEventListener('mouseenter', () => hoverMenu.matches && btn.setAttribute('aria-expanded', 'true'));
  dd.addEventListener('mouseleave', () => { if (hoverMenu.matches) btn.setAttribute('aria-expanded', 'false'); });
  document.addEventListener('click', (e) => { if (!dd.contains(e.target)) set(false); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { set(false); btn.focus(); } });
})();

// Zvětšení fotek po kliknutí (šipky, Esc, swipe)
(() => {
  const imgs = [...document.querySelectorAll('.gal img, .atf__photo img, .svcp__photo img')];
  if (!imgs.length) return;
  const box = document.createElement('div');
  box.className = 'lb'; box.hidden = true;
  box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-label', 'Zvětšená fotka');
  box.innerHTML = '<figure class="lb__fig"><img alt=""><figcaption></figcaption></figure><button class="lb__x" type="button" aria-label="Zavřít">×</button><button class="lb__nav lb__prev" type="button" aria-label="Předchozí fotka">‹</button><button class="lb__nav lb__next" type="button" aria-label="Další fotka">›</button>';
  document.body.appendChild(box);
  const big = box.querySelector('img'), cap = box.querySelector('figcaption');
  let i = 0, last = null;
  const show = (n) => {
    i = (n + imgs.length) % imgs.length;
    const el = imgs[i];
    big.src = el.currentSrc || el.src; big.alt = el.alt;
    const fc = el.closest('figure')?.querySelector('figcaption');
    cap.textContent = fc ? fc.textContent : el.alt;
  };
  const open = (n) => { last = document.activeElement; show(n); box.hidden = false; requestAnimationFrame(() => box.classList.add('is-on')); document.documentElement.style.overflow = 'hidden'; box.querySelector('.lb__x').focus(); };
  const close = () => { box.classList.remove('is-on'); document.documentElement.style.overflow = ''; setTimeout(() => { box.hidden = true; }, 200); last && last.focus(); };
  imgs.forEach((el, n) => {
    el.tabIndex = 0; el.setAttribute('role', 'button'); el.classList.add('zoomable');
    el.setAttribute('aria-label', `Zvětšit fotku: ${el.alt}`);
    el.addEventListener('click', () => open(n));
    el.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(n); } });
  });
  const multi = imgs.length > 1;
  box.querySelectorAll('.lb__nav').forEach((b) => { b.hidden = !multi; });
  box.querySelector('.lb__prev').addEventListener('click', () => show(i - 1));
  box.querySelector('.lb__next').addEventListener('click', () => show(i + 1));
  box.querySelector('.lb__x').addEventListener('click', close);
  box.addEventListener('click', (e) => { if (e.target === box || e.target.classList.contains('lb__fig')) close(); });
  document.addEventListener('keydown', (e) => {
    if (box.hidden) return;
    if (e.key === 'Escape') close();
    if (multi && e.key === 'ArrowLeft') show(i - 1);
    if (multi && e.key === 'ArrowRight') show(i + 1);
  });
  let x0 = null;
  box.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; }, { passive: true });
  box.addEventListener('touchend', (e) => { if (x0 === null || !multi) return; const dx = e.changedTouches[0].clientX - x0; if (Math.abs(dx) > 50) show(i + (dx < 0 ? 1 : -1)); x0 = null; });
})();

// Hamburger menu na mobilu
(() => {
  const top = document.querySelector('.top'), b = document.querySelector('.burger');
  if (!top || !b) return;
  const set = (o) => { top.classList.toggle('is-menu', o); b.setAttribute('aria-expanded', String(o)); b.setAttribute('aria-label', o ? 'Zavřít menu' : 'Otevřít menu'); document.documentElement.classList.toggle('menu-open', o); };
  b.addEventListener('click', () => set(!top.classList.contains('is-menu')));
  document.querySelectorAll('#menu a').forEach((a) => a.addEventListener('click', () => set(false)));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && top.classList.contains('is-menu')) { set(false); b.focus(); } });
  matchMedia('(min-width: 861px)').addEventListener('change', (m) => m.matches && set(false));
})();

/* ── Souhlas s cookies, Google Analytics 4 a mapa ───────────
   Volba se ukládá do localStorage „pazdera-souhlas“ na 12 měsíců.
   GA se načte jen po souhlasu s analytikou a jen když je vyplněné SITE.gaId.
   Mapa Google se načte jen po souhlasu s mapou (nebo kliknutím na „Zobrazit mapu“). */
(() => {
  const CFG = window.PAZDERA || {};
  const KEY = 'pazdera-souhlas', TTL = 365 * 864e5;
  const read = () => { try { const c = JSON.parse(localStorage.getItem(KEY)); return c && Date.now() - c.t < TTL ? c : null; } catch (e) { return null; } };
  let c = read();

  let gaOn = false;
  const ga = () => {
    if (gaOn || !CFG.gaId) return;
    gaOn = true;
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { dataLayer.push(arguments); };
    gtag('consent', 'default', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
    gtag('js', new Date());
    gtag('config', CFG.gaId);
    const sc = document.createElement('script');
    sc.async = true; sc.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(CFG.gaId);
    document.head.appendChild(sc);
  };
  const gaOff = () => {
    if (CFG.gaId) window['ga-disable-' + CFG.gaId] = true;
    const host = location.hostname.split('.');
    document.cookie.split(';').map((x) => x.split('=')[0].trim()).filter((n) => /^_ga/.test(n)).forEach((n) => {
      for (let i = 0; i < host.length; i++) {
        const d = host.slice(i).join('.');
        document.cookie = `${n}=; Max-Age=0; path=/; domain=${d}`;
      }
      document.cookie = `${n}=; Max-Age=0; path=/`;
    });
  };
  // měření kliknutí na telefon, e-mail a trasu (jen když GA běží)
  window.pzTrack = (ev, p) => { if (gaOn && window.gtag) gtag('event', ev, p || {}); };
  document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href]'); if (!a) return;
    const h = a.getAttribute('href');
    if (h.startsWith('tel:')) pzTrack('click_to_call');
    else if (h.startsWith('mailto:')) pzTrack('click_email');
    else if (/google\.[a-z]+\/maps/.test(h)) pzTrack('click_route');
  });

  const maps = () => document.querySelectorAll('[data-map]').forEach((m) => {
    if (m.querySelector('iframe')) return;
    m.innerHTML = `<iframe src="${m.dataset.src}" title="${m.dataset.title}" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>`;
    m.classList.add('is-on');
  });

  const apply = () => { if (c && c.a) ga(); else gaOff(); if (c && c.m) maps(); };
  const save = (a, m) => { c = { a: !!a, m: !!m, t: Date.now(), v: 1 }; try { localStorage.setItem(KEY, JSON.stringify(c)); } catch (e) {} close(); apply(); };

  // lišta
  const bar = document.createElement('div');
  bar.className = 'cc'; bar.setAttribute('role', 'dialog'); bar.setAttribute('aria-labelledby', 'cc-h'); bar.hidden = true;
  bar.innerHTML = `<div class="cc__in">
    <h2 id="cc-h">Cookies</h2>
    <p>Web potřebuje jen nezbytné ukládání. Se svolením měřím návštěvnost (Google Analytics) a zobrazuji mapu Google. <a href="${CFG.cookiesUrl || '/cookies/'}">Více o cookies</a></p>
    <div class="cc__opts" hidden>
      <label><input type="checkbox" checked disabled> Nezbytné</label>
      <label><input type="checkbox" data-cc="a"> Měření návštěvnosti</label>
      <label><input type="checkbox" data-cc="m"> Mapa Google</label>
    </div>
    <div class="cc__btns">
      <button class="btn btn--blue" type="button" data-cc-all>Přijmout vše</button>
      <button class="btn btn--line" type="button" data-cc-none>Odmítnout</button>
      <button class="btn btn--line" type="button" data-cc-set>Nastavení</button>
      <button class="btn btn--blue" type="button" data-cc-save hidden>Uložit výběr</button>
    </div>
  </div>`;
  const opts = bar.querySelector('.cc__opts'), setB = bar.querySelector('[data-cc-set]'), saveB = bar.querySelector('[data-cc-save]');
  const box = (k) => bar.querySelector(`[data-cc="${k}"]`);
  const open = (detail) => {
    box('a').checked = !!(c && c.a); box('m').checked = !!(c && c.m);
    opts.hidden = !detail; setB.hidden = !!detail; saveB.hidden = !detail;
    bar.hidden = false;
  };
  function close() { bar.hidden = true; }
  bar.querySelector('[data-cc-all]').addEventListener('click', () => save(true, true));
  bar.querySelector('[data-cc-none]').addEventListener('click', () => save(false, false));
  setB.addEventListener('click', () => open(true));
  saveB.addEventListener('click', () => save(box('a').checked, box('m').checked));
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-cc-open]')) open(true);
    if (e.target.closest('[data-map-load]')) save(c ? c.a : false, true);
  });
  const mount = () => { document.body.appendChild(bar); if (!c) open(false); apply(); };
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', mount) : mount();
})();
