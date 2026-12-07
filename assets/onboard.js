// First-time setup: six screens that take a new person from a resume to a working dashboard.
// Uses the helpers in app.js (el, api, field, toast, sleep). Nothing is changed in a person's
// settings until they press Continue on a screen.
(() => {
  const root = $('setup');
  if (!root) return;
  const rerun = root.dataset.rerun === '1';
  const STEPS = ['Resume', 'Your details', 'What to look for', 'Extension', 'Target companies', 'Finish'];
  const oapi = (data) => api('onboard.php', data);
  const lines = (v) => String(v || '').split(/[\r\n,]+/).map((x) => x.trim()).filter(Boolean);
  const isIndia = (c) => /india/i.test(c || '');
  const money = (n) => '$' + Number(n).toFixed(2);

  let st = null;          // what the server has saved
  let step = 1;
  let freshRead = false;  // the resume was read in this visit, so its values win over saved ones
  let building = false, buildError = '';
  let extTimer = null;
  let draft = {};         // what the person typed on a screen, kept when they go back and forth

  // ---------- Frame ----------
  function frame(title, sub, body, opt = {}) {
    clearInterval(extTimer);
    const msg = el('span', { class: 'muted small setup-msg', id: 'setupMsg' }, opt.msg || '');
    const next = opt.next ? el('button', { class: 'dark', id: 'setupNext', disabled: !!opt.nextOff, onclick: () => run(opt.next) }, opt.nextLabel || 'Continue') : null;
    root.textContent = '';
    root.append(el('div', { class: 'setup-card' },
      el('div', { class: 'setup-steps', role: 'img', 'aria-label': `Step ${step} of ${STEPS.length}` }, STEPS.map((_, i) => el('i', { class: i < step ? 'on' : '' }))),
      el('p', { class: 'muted small' }, `Step ${step} of ${STEPS.length} · ${STEPS[step - 1]}`),
      el('h1', {}, title), el('p', { class: 'setup-sub' }, sub),
      body,
      el('div', { class: 'setup-foot', hidden: step === 1 && !next && !opt.skip },
        step > 1 ? el('button', { onclick: () => go(step - 1) }, 'Back') : null,
        el('span', { class: 'grow' }), msg,
        opt.skip ? el('button', { onclick: () => run(opt.skip) }, opt.skipLabel || 'Skip for now') : null,
        next)));
    window.scrollTo(0, 0);
  }
  const say = (text, bad) => { const m = $('setupMsg'); if (m) { m.textContent = text || ''; m.classList.toggle('err', !!bad); } };
  // Runs a button's action once, showing what went wrong in plain words.
  async function run(fn) {
    const b = $('setupNext');
    if (b) b.disabled = true;
    try { await fn(); } catch (e) { say(e.message, true); if (b) b.disabled = false; }
  }
  function go(n) { step = Math.max(1, Math.min(STEPS.length, n)); [s1, s2, s3, s4, s5, s6][step - 1](); }
  const copyBtn = (text) => el('button', { type: 'button', onclick: () => navigator.clipboard.writeText(text).then(() => toast('Copied'), () => toast('Could not copy. Select the text and copy it.')) }, 'Copy');

  // ---------- 1. Resume ----------
  function s1() {
    const have = st.resume_chars > 0;
    const paste = el('textarea', { rows: 10, placeholder: 'Paste the full text of your resume here' }, draft.paste || '');
    paste.addEventListener('input', () => { draft.paste = paste.value; });
    const pasteBox = el('div', { hidden: !draft.paste }, paste,
      el('div', { class: 'actions', style: 'margin-top:10px' }, el('button', { onclick: () => run(async () => {
        if (paste.value.trim().length < 200) throw new Error('That is too short to be a resume. Paste the full text.');
        say('Saving your resume…');
        await saveResume({ text: paste.value });
      }) }, 'Use this text')));
    const file = el('input', { type: 'file', accept: '.pdf,.docx,.txt', hidden: true, onchange: (e) => run(async () => {
      const f = e.target.files[0];
      e.target.value = '';
      if (!f) return;
      if (f.size > 6000000) throw new Error('That file is larger than 6 MB.');
      say(`Reading ${f.name}… about 20 seconds.`);
      drop.classList.add('busy');
      try {
        const bytes = new Uint8Array(await f.arrayBuffer());
        let bin = '';
        for (let i = 0; i < bytes.length; i += 8192) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
        await saveResume({ filename: f.name, data: btoa(bin) });
      } finally { drop.classList.remove('busy'); }
    }) });
    const drop = el('div', { class: 'setup-drop' }, file,
      el('b', {}, have ? 'Your resume is saved' : 'Upload your resume'),
      el('p', { class: 'muted' }, have ? `${st.resume_chars.toLocaleString()} characters on file. Continue with it, or upload a newer one.` : 'PDF, Word (.docx) or text file, up to 6 MB.'),
      el('div', { class: 'actions', style: 'justify-content:center;margin-top:12px' },
        el('button', { class: have ? '' : 'dark', onclick: () => file.click() }, have ? 'Upload a different resume' : 'Choose file'),
        el('button', { onclick: () => { pasteBox.hidden = !pasteBox.hidden; if (!pasteBox.hidden) paste.focus(); } }, 'Paste the text instead')));
    frame(rerun ? 'Your resume' : `Welcome${st.name && st.name !== st.username ? ', ' + st.name.split(' ')[0] : ''}. Start with your resume`,
      'Everything here works from your resume: which jobs match you, what the searches look for, and what the drafts say about you. It takes about five minutes to set up.',
      el('div', {}, drop, pasteBox,
        el('p', { class: 'muted small', style: 'margin-top:12px' }, 'Your resume is stored on this dashboard only and is sent to the AI to read. Nobody else who uses the dashboard can see it.')),
      { next: have ? async () => go(2) : null, nextLabel: 'Continue with this resume' });
  }
  async function saveResume(payload) {
    const r = await oapi({ action: 'resume', ...payload });
    st = r;
    if (r.resume_changed) { freshRead = false; draft = {}; }
    go(2);
  }

  // ---------- 2. Your details ----------
  async function readResume() {
    frame('Reading your resume', 'Working out your details, experience and the roles to search for. About 20 seconds.',
      el('div', { class: 'setup-wait' }, el('span', { class: 'spin' }), el('span', {}, 'The AI is reading your resume…')), {});
    try {
      st = await oapi({ action: 'read' });
      freshRead = true;
      draft.details = null;
      draft.rules = null;
    } catch (e) { draft.readError = `The AI could not read your resume just now (${e.message}). Fill in the details yourself, or try again with the button at the bottom.`; }
    s2(true);
  }
  function s2(afterRead) {
    // First visit: read the resume straight away. Coming back later: keep what is saved until asked.
    if (!afterRead && !st.read && !rerun && !draft.readError) { readResume(); return; }
    const rd = st.read || {}, pr = st.profile, d = draft.details || {};
    const useRead = freshRead || !rerun;
    const pick = (saved, read) => (useRead ? (read || saved || '') : (saved || read || ''));
    const f = {
      name: el('input', { type: 'text', value: d.name ?? (useRead ? rd.name || st.name : st.name || rd.name) ?? '' }),
      email: el('input', { type: 'text', value: d.email ?? pick(pr.email, rd.email) }),
      phone: el('input', { type: 'text', value: d.phone ?? pick(pr.phone, rd.phone) }),
      linkedin: el('input', { type: 'text', placeholder: 'https://www.linkedin.com/in/…', value: d.linkedin ?? pick(pr.linkedin, rd.linkedin) }),
      years: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: d.years ?? rd.years ?? '' }),
      summary: el('textarea', { rows: 4 }, d.summary ?? pick(pr.summary, rd.summary)),
      roles: el('textarea', { rows: 4, placeholder: 'One job title per line' }, d.roles ?? (useRead && (rd.roles || []).length ? rd.roles : st.prefs.roles.length ? st.prefs.roles : rd.roles || []).join('\n')),
      adjacent: el('textarea', { rows: 3, placeholder: 'One job title per line' }, d.adjacent ?? (useRead && (rd.roles_adjacent || []).length ? rd.roles_adjacent : st.prefs.roles_adjacent.length ? st.prefs.roles_adjacent : rd.roles_adjacent || []).join('\n'))
    };
    const keep = () => { draft.details = Object.fromEntries(Object.entries(f).map(([k, n]) => [k, n.value])); };
    Object.values(f).forEach((n) => n.addEventListener('input', keep));
    const facts = [rd.current_title, rd.years !== null && rd.years !== undefined ? `${rd.years} years of experience` : '', rd.city, rd.field].filter(Boolean);
    frame('Check your details', st.read ? 'Read from your resume. Correct anything that is wrong; the matching, searches and drafts all use these.' : 'Fill these in, or let the AI read them from your resume.',
      el('div', {},
        draft.readError ? el('p', { class: 'err', style: 'margin-bottom:12px' }, draft.readError) : null,
        facts.length ? el('div', { class: 'chips', style: 'margin-bottom:16px' }, facts.map((x) => el('span', { class: 'chip' }, x))) : null,
        el('div', { class: 'two' }, field('Full name', f.name), field('Years of experience', f.years)),
        el('div', { class: 'two' }, field('Email', f.email), field('Phone', f.phone)),
        field('LinkedIn profile', f.linkedin, 'Added under your name in the emails the dashboard drafts.'),
        field('Roles you are looking for', f.roles, 'Job titles, most fitting first. The searches and the matching use these.'),
        field('Other roles you are open to', f.adjacent, 'Differently titled jobs your experience fits. They are shown as "different title, skills transfer". Leave empty if you want only the roles above.'),
        field('Summary', f.summary, 'Written by the AI from your resume. Edit freely.'),
        el('div', { class: 'actions' }, el('button', { onclick: () => { draft.readError = ''; readResume(); } }, st.read ? 'Read my resume again' : 'Fill these in from my resume'))),
      { next: async () => {
        keep();
        st = await oapi({ action: 'details', name: f.name.value, email: f.email.value, phone: f.phone.value, linkedin: f.linkedin.value, years: f.years.value,
          summary: f.summary.value, roles: lines(f.roles.value), roles_adjacent: lines(f.adjacent.value) });
        go(3);
      } });
  }

  // ---------- 3. What to look for ----------
  function buildSearches(roles, adjacent, cities, okCities, country, remote) {
    const tidy = (s) => s.replace(/\s+/g, ' ').trim();
    const add = (list, s) => { s = tidy(s); if (s && !list.some((x) => x.toLowerCase() === s.toLowerCase())) list.push(s); };
    const c1 = cities[0] || okCities[0] || '';
    const li = [];
    if (roles[0]) add(li, `hiring ${roles[0]} ${c1 || country}`);
    if (roles[0] && remote) add(li, `hiring ${roles[0]} remote ${country}`);
    for (const r of roles.slice(1, 3)) add(li, `hiring ${r} ${c1}`);
    if (adjacent[0]) add(li, `hiring ${adjacent[0]} ${c1}`);
    if (roles[0] && cities[1]) add(li, `hiring ${roles[0]} ${cities[1]}`);
    const nk = [];
    const places = [...cities, ...okCities].slice(0, 3);
    for (const c of places) if (roles[0]) add(nk, `${roles[0]} | ${c}`);
    if (roles[0] && (remote || !places.length)) add(nk, `${roles[0]} | remote`);
    for (const r of roles.slice(1, 4)) add(nk, `${r} | ${c1 || 'remote'}`);
    if (roles[1] && remote && c1) add(nk, `${roles[1]} | remote`);
    for (const r of adjacent.slice(0, 2)) add(nk, `${r} | ${c1 || 'remote'}`);
    return { li: li.slice(0, 6), nk: nk.slice(0, 12) };
  }
  function s3() {
    const rd = st.read || {}, p = st.prefs, d = draft.rules || {};
    const useRead = !st.rules_saved && !rerun; // nothing confirmed yet, so the resume's suggestions fill the screen
    const num = (saved, read, fallback) => (useRead && read !== undefined && read !== null ? read : saved ?? fallback);
    const f = {
      pref: el('input', { type: 'text', placeholder: 'City, or cities separated by commas', value: d.pref ?? (p.locations_preferred.length ? p.locations_preferred.join(', ') : rd.city || '') }),
      ok: el('input', { type: 'text', placeholder: 'Other cities you would work in', value: d.ok ?? p.locations_ok.join(', ') }),
      country: el('input', { type: 'text', value: d.country ?? (useRead ? rd.country || p.country : p.country) }),
      remote: el('input', { type: 'checkbox', checked: d.remote ?? p.remote_ok }),
      six: el('input', { type: 'checkbox', checked: d.six ?? p.reject_six_day }),
      lo: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: d.lo ?? num(p.exp_min, rd.exp_min, 0) }),
      hi: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: d.hi ?? num(p.exp_max, rd.exp_max, 40) }),
      li: el('textarea', { rows: 5 }, d.li ?? p.searches.join('\n')),
      nk: el('textarea', { rows: 6 }, d.nk ?? p.naukri_searches.join('\n'))
    };
    // The searches follow the roles and cities until the person edits them by hand.
    let auto = d.auto ?? (useRead || (!p.searches.length && !p.naukri_searches.length));
    const nkBox = el('div', {}, field('Naukri searches', f.nk, 'One per line as: job title | city. Use "remote" as the city for work-from-home jobs.'));
    const rebuild = () => {
      const s = buildSearches(p.roles, p.roles_adjacent, lines(f.pref.value), lines(f.ok.value), f.country.value.trim() || 'India', f.remote.checked);
      f.li.value = s.li.join('\n');
      f.nk.value = s.nk.join('\n');
    };
    const keep = () => { draft.rules = { pref: f.pref.value, ok: f.ok.value, country: f.country.value, remote: f.remote.checked, six: f.six.checked, lo: f.lo.value, hi: f.hi.value, li: f.li.value, nk: f.nk.value, auto }; };
    const sync = () => { nkBox.hidden = !isIndia(f.country.value); if (auto) rebuild(); keep(); };
    [f.pref, f.ok, f.country, f.remote, f.six, f.lo, f.hi].forEach((n) => n.addEventListener('input', sync));
    [f.li, f.nk].forEach((n) => n.addEventListener('input', () => { auto = false; keep(); }));
    const yrs = rd.years !== null && rd.years !== undefined ? `You have about ${rd.years} years. ` : '';
    frame('What should we look for?', 'Jobs outside these limits are rejected whatever their match score, so you only see ones worth your time.',
      el('div', {},
        field('Preferred cities', f.pref, 'Jobs here can be tagged Best fit. Put your first choice first.'),
        el('div', { class: 'two' }, field('Also fine', f.ok, 'Tagged Close fit at best. Leave empty if none.'), field('Country', f.country)),
        el('label', { class: 'check' }, f.remote, ' Remote jobs are fine'),
        el('label', { class: 'check' }, f.six, ' Reject jobs with a 6-day work week'),
        el('div', { class: 'two' }, field('Lowest experience asked (years)', f.lo), field('Highest experience asked (years)', f.hi)),
        el('p', { class: 'muted small', style: 'margin:-6px 0 16px' }, yrs + 'A job is rejected when it asks for more than the higher number at minimum, or tops out below the lower number.'),
        el('details', { class: 'setup-more', open: !auto }, el('summary', {}, 'Searches the extension will run'),
          el('p', { class: 'muted small', style: 'margin:8px 0 12px' }, 'Built from your roles and cities. They change as you edit the cities above, until you edit them here.'),
          field('LinkedIn searches', f.li, 'One per line, up to 6. Each finds recent posts where someone says they are hiring.'),
          nkBox,
          el('div', { class: 'actions' }, el('button', { onclick: () => { auto = true; rebuild(); keep(); } }, 'Rebuild from my roles and cities')))),
      { next: async () => {
        keep();
        st = await oapi({ action: 'rules', locations_preferred: lines(f.pref.value), locations_ok: lines(f.ok.value), country: f.country.value, remote_ok: f.remote.checked,
          reject_six_day: f.six.checked, exp_min: f.lo.value, exp_max: f.hi.value, searches: lines(f.li.value.replace(/,/g, ' ')), naukri_searches: f.nk.value.split(/\r?\n/).map((x) => x.trim()).filter(Boolean),
          naukri_experience: rd.years !== null && rd.years !== undefined ? Math.floor(rd.years) : st.prefs.naukri_experience });
        maybeBuild();
        go(4);
      } });
    sync();
  }

  // ---------- 4. Extension ----------
  function s4() {
    const india = isIndia(st.prefs.country);
    const sites = india ? 'LinkedIn and Naukri' : 'LinkedIn';
    const skip = async () => { st = await oapi({ action: 'ext', choice: 'skipped' }); go(5); };
    if (!st.risk_accepted) {
      const ok = el('input', { type: 'checkbox' });
      frame('Add the browser extension', `One Chrome extension collects jobs from ${sites} for you. It is optional: the web search and company pages work without it.`,
        el('div', { class: 'warn' },
          el('p', {}, el('b', {}, 'Read this before you install it.')),
          el('p', {}, 'The extension scrolls LinkedIn for you and copies hiring posts into this dashboard' + (india ? ', and reads Naukri search results without signing in' : '') + '. LinkedIn’s rules' + (india ? ' and Naukri’s rules' : '') + ' prohibit software that automates activity or copies content from the site. LinkedIn can detect this, and it can warn you, restrict your account for days or weeks, or close it permanently.'),
          el('p', {}, 'It runs slowly and only when you press Start, which keeps the risk low, but not zero. Using it is your choice and your responsibility.'),
          el('label', { class: 'check', style: 'margin-bottom:0' }, ok, ' I understand the risk to my LinkedIn account and want to use the extension.')),
        { skip, skipLabel: 'Skip, I will use web search only', nextLabel: 'Show me how to install it', next: async () => {
          if (!ok.checked) throw new Error('Tick the box to continue, or skip this step.');
          await api('me.php', { action: 'accept_risk' });
          st = await oapi();
          s4();
        } });
      return;
    }
    const base = location.origin + location.pathname.replace(/\/[^/]*$/, '');
    const done = el('input', { type: 'checkbox', checked: st.ext_seen || st.ext === 'installed', onchange: () => say('') });
    const status = el('div', { class: 'setup-status' + (st.ext_seen ? ' ok' : '') }, st.ext_seen ? 'Connected. The extension has reached your dashboard.' : 'Waiting for the extension to connect…');
    const num = (n, title, ...kids) => el('div', { class: 'setup-num' }, el('i', {}, String(n)), el('div', {}, el('b', {}, title), ...kids));
    const copyRow = (label, value) => el('div', { class: 'setup-copy' }, el('span', { class: 'muted small' }, label), el('code', {}, value), copyBtn(value));
    frame('Install the extension', `One download covers ${sites}. It takes about two minutes, and you only do it once.`,
      el('div', {},
        num(1, 'Download and unzip it',
          el('p', { class: 'muted' }, 'Save the file, then unzip it (right-click, Extract all). Keep the folder somewhere it will stay, such as Documents.'),
          el('a', { class: 'btn dark', href: 'assets/feed-job-collector-extension.zip', download: '' }, 'Download the extension')),
        num(2, 'Add it to Chrome',
          el('p', { class: 'muted' }, 'Open a new tab and paste this address. Turn on "Developer mode" at the top right, press "Load unpacked", and choose the unzipped folder.'),
          copyRow('Address', 'chrome://extensions')),
        num(3, 'Connect it to your dashboard',
          el('p', { class: 'muted' }, 'Click the puzzle-piece icon in Chrome, then "Feed Job Collector". Paste these two values and press "Save and test connection".'),
          copyRow('Dashboard URL', base), copyRow('Extension token', st.api_token)),
        status,
        el('label', { class: 'check', style: 'margin-top:14px' }, done, ' I have installed the extension')),
      { skip, next: async () => {
        if (!done.checked && !st.ext_seen) throw new Error('Tick "I have installed the extension", or skip this step for now.');
        st = await oapi({ action: 'ext', choice: 'installed' });
        go(5);
      } });
    // Notice by itself when the extension makes its first contact.
    if (!st.ext_seen) extTimer = setInterval(async () => {
      if (step !== 4) { clearInterval(extTimer); return; }
      try {
        const now = await oapi();
        if (!now.ext_seen) return;
        st.ext_seen = true;
        clearInterval(extTimer);
        status.className = 'setup-status ok';
        status.textContent = 'Connected. The extension has reached your dashboard.';
        done.checked = true;
        say('');
      } catch {}
    }, 4000);
  }

  // ---------- 5. Target companies ----------
  // The list is built in parts, one request each, so progress shows and a refresh loses nothing.
  function maybeBuild() {
    const t = st.targets;
    if (building || t.finished || rerun) return;
    if (t.total === 0 || t.next !== 0) driveBuild(false);
  }
  async function driveBuild(restart) {
    if (building) return;
    building = true;
    buildError = '';
    if (step === 5) s5();
    let fails = 0;
    for (;;) {
      try {
        const r = await oapi({ action: 'build', restart: !!restart });
        restart = false;
        fails = 0;
        st.targets = r.targets;
        if (step === 5) s5();
        if (r.targets.finished) break;
      } catch (e) {
        restart = false;
        if (e.status === 409) { await sleep(5000); try { st.targets = (await oapi()).targets; } catch {} if (st.targets.finished) break; continue; }
        if (e.status === 402 || e.status === 400 || ++fails >= 2) { buildError = e.message; break; }
        await sleep(3000);
      }
    }
    building = false;
    if (step === 5) s5();
  }
  function s5() {
    const t = st.targets;
    const parts = Math.ceil(7 / t.per_request) + 1;
    const partNow = t.next === 'watch' ? parts : Math.min(parts, Math.floor((Number(t.next) || 0) / t.per_request) + 1);
    const preview = t.top.length ? el('div', { class: 'setup-list' }, t.top.map((c) => el('div', {}, el('b', {}, c.name), el('span', { class: 'muted small' }, c.info || '')))) : null;
    const batches = Math.ceil(t.total / 8);
    const checkNote = `Checking them for openings is a separate button on the dashboard: about ${Math.max(1, Math.round(batches * 1.1))} minutes and roughly ${money(batches * 0.1)} of AI use for the whole list.`;
    let body, opt = { next: async () => go(6) };
    if (building || (!t.finished && !rerun && !buildError && (t.total === 0 || t.next !== 0))) {
      if (!building) driveBuild(false);
      body = el('div', {},
        el('div', { class: 'run' },
          el('div', { class: 'run-top' }, el('span', { class: 'spin' }), el('b', {}, t.next === 'watch' ? 'Finding company career pages to watch' : 'Building your company list'), el('span', { class: 'grow' }), el('span', { class: 'muted small' }, `${t.total} companies so far`)),
          el('div', { class: 'run-sub' }, `Part ${partNow} of about ${parts}. This takes two to four minutes in all. Keep this page open.`),
          el('div', { class: 'bar' }, el('i', { style: `width:${Math.max(4, Math.min(96, Math.round(((partNow - 1) / parts) * 100 + 8)))}%` }))),
        preview ? el('p', { class: 'muted small', style: 'margin:16px 0 8px' }, 'Some of the companies found so far') : null, preview);
      opt = { next: async () => go(6), nextOff: true, msg: 'Continue unlocks when the list is ready.' };
    } else if (buildError || (!t.finished && !rerun)) {
      body = el('div', {},
        el('p', { class: 'err' }, 'The list stopped before it was finished: ' + (buildError || t.error || 'the connection was lost') + '.'),
        el('p', { class: 'muted', style: 'margin:8px 0 14px' }, `${t.total} companies are saved. Try again to add the rest, or continue and add more later from the Target companies page.`),
        el('div', { class: 'actions' }, el('button', { class: 'dark', onclick: () => driveBuild(false) }, 'Try again')), preview);
    } else {
      body = el('div', {},
        el('div', { class: 'setup-status ok' }, rerun && !t.finished ? `You already have ${t.total} companies on your list.` : `${t.total} companies are on your list.`),
        el('p', { class: 'muted', style: 'margin:12px 0 14px' }, `Chosen for your roles and cities: multinationals and their centres, consulting and services firms, companies in your own industry, product companies and funded startups. You can add or remove companies any time on the Target companies page. ${checkNote}`),
        preview,
        rerun ? el('div', { class: 'actions', style: 'margin-top:14px' }, el('button', { onclick: () => { if (confirm('Add more companies for your current roles and cities?\n\nThe companies you already have stay. This takes two to four minutes and costs roughly $0.20 to $0.50 of AI use.')) driveBuild(true); } }, 'Add more companies for my profile')) : null);
    }
    frame('Your target companies', 'A starting list of employers worth watching, built from your resume, roles and cities.', body, opt);
  }

  // ---------- 6. Finish ----------
  function s6() {
    const p = st.prefs, t = st.targets;
    const first = (st.name || '').split(' ')[0];
    const places = [...p.locations_preferred, ...p.locations_ok].join(', ') || 'no city set';
    const done = (text) => el('li', {}, text);
    const cap = st.cap_usd === null ? 'your AI allowance' : `your $${st.cap_usd.toFixed(0)} monthly AI allowance`;
    const finish = (search) => run(async () => {
      say('Saving…');
      await oapi({ action: 'finish' });
      // A query string makes this a full page load; with only "#jobs" the browser would stay on this screen.
      location.href = location.pathname + (search ? '?first=1' : '?ready=1') + '#jobs';
    });
    const india = isIndia(p.country);
    frame(rerun ? 'Setup saved' : `You are set up${first ? ', ' + first : ''}`, 'Here is what the dashboard now knows, and what to do next.',
      el('div', {},
        el('ul', { class: 'setup-done' },
          done(`Resume read: ${st.resume_chars.toLocaleString()} characters.`),
          done(`Looking for: ${p.roles.join(', ') || 'roles from your resume'}${p.roles_adjacent.length ? '; also open to ' + p.roles_adjacent.join(', ') : ''}.`),
          done(`Where: ${places}${p.remote_ok ? ', and remote' : ''}. Jobs asking for ${p.exp_min} to ${p.exp_max} years.`),
          done(st.ext_seen ? 'Extension connected.' : st.ext === 'installed' ? 'Extension installed. It will show as connected after its first run.' : 'Extension skipped. You can add it later under Settings.'),
          done(`${t.total} target companies on your list.`)),
        el('div', { class: 'setup-cta' },
          el('b', {}, 'Find your first jobs'),
          el('p', { class: 'muted' }, `Searches company career pages across the web for openings that fit you. It takes about three minutes and uses roughly $1 to $2.50 of ${cap}. You have used ${money(st.month_cost)} so far this month.`),
          el('div', { class: 'actions', style: 'margin-top:12px' },
            el('button', { class: 'dark', onclick: () => finish(true) }, 'Find my first jobs'),
            el('button', { onclick: () => finish(false) }, 'Go to my dashboard without searching'))),
        el('h2', { style: 'margin:22px 0 8px' }, 'What to do next'),
        el('ol', { class: 'setup-next' },
          st.ext !== 'skipped' ? el('li', {}, 'Open linkedin.com/feed, click the extension and press Start. Leave that window visible for about 30 minutes.') : null,
          st.ext !== 'skipped' && india ? el('li', {}, 'In the same extension, press Start Naukri. It opens its own tab and reads your searches.') : null,
          el('li', {}, 'Open a job to see why it fits, check your fit against the description, and draft an email or a LinkedIn message.'),
          el('li', {}, 'When you have time, press "Check target companies" on the Jobs page. It looks at every company on your list for openings.'),
          el('li', {}, 'Mark jobs as applied so Insights can show what is working.'))),
      {});
  }

  // ---------- Start ----------
  (async () => {
    try {
      st = await oapi();
      if (!st.ai_ready) { root.textContent = ''; root.append(el('div', { class: 'setup-card' }, el('h1', {}, 'Almost ready'), el('p', { class: 'setup-sub' }, 'The AI key is not set on this dashboard yet. Ask the person who invited you, then reload this page.'))); return; }
      // A new person picks up where they left off. Someone running setup again starts from the top.
      step = rerun ? 1 : Math.min(st.step, st.resume_chars ? 6 : 1);
      if (step === 6 && !st.targets.finished) step = 5;
      if (step >= 4) maybeBuild();
      go(step);
    } catch (e) { root.textContent = e.message; }
  })();
})();
