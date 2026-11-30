const $ = (id) => document.getElementById(id);
const TABS = [['mail', 'Mail apply'], ['dm', 'LinkedIn DM'], ['link', 'Apply link / form'], ['other', 'Unclear how to apply'], ['unscored', 'Being read by AI']];
const TAGS = { best_fit: 'Best fit', close_fit: 'Close fit', maybe_fit: 'Maybe fit', not_fit: 'Not a fit' };
const TAG_ORDER = { best_fit: 0, close_fit: 1, maybe_fit: 2, not_fit: 3 };
const STATUSES = { new: 'New', to_apply: 'To apply', applied: 'Applied', followed_up: 'Followed up', interview: 'Interview', offer: 'Offer', rejected: 'Rejected', skipped: 'Skipped' };
const SOURCES = { feed: 'LinkedIn feed', search: 'LinkedIn search', web: 'Web search', careers: 'Company page', target: 'Target company' };
const OPEN = ['new', 'to_apply'];
let jobs = [], counts = {}, pending = 0, loadedAll = false, me = null, scoring = false;
let tab = localStorage.getItem('tab') || 'mail';

function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (v !== null && v !== undefined && v !== false) e.setAttribute(k, v === true ? '' : v);
  }
  for (const k of kids.flat()) if (k !== null && k !== undefined && k !== '' && k !== false) e.append(k);
  return e;
}
const safeUrl = (u) => (typeof u === 'string' && /^https?:\/\//i.test(u) ? u : '');
const link = (u, text, cls = 'btn') => (safeUrl(u) ? el('a', { class: cls, href: safeUrl(u), target: '_blank', rel: 'noopener noreferrer' }, text) : null);

async function api(path, data) {
  const res = await fetch('api/' + path, data ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) } : {});
  if (res.status === 401) { location.reload(); throw new Error('Logged out'); }
  const out = await res.json().catch(() => ({ error: 'Server error ' + res.status }));
  if (!res.ok) throw new Error(out.error || 'Server error ' + res.status);
  return out;
}

// ---------- Jobs ----------
function tabsOf(j) {
  if (j.ai_done !== 1) return ['unscored'];
  const t = [];
  if (j.apply_methods.includes('email')) t.push('mail');
  if (j.apply_methods.includes('dm')) t.push('dm');
  if (j.apply_methods.includes('link')) t.push('link');
  return t.length ? t : ['other'];
}

function passes(j) {
  if (j.ai_done === 1) {
    const ft = $('fTag').value;
    if (ft === 'fit' && !['best_fit', 'close_fit', 'maybe_fit'].includes(j.tag)) return false;
    if (ft !== 'fit' && ft !== 'all' && j.tag !== ft) return false;
  }
  const fs = $('fStatus').value;
  if (fs === 'open' && !OPEN.includes(j.status)) return false;
  if (fs === 'applied' && (OPEN.includes(j.status) || j.status === 'skipped')) return false;
  if (fs === 'skipped' && j.status !== 'skipped') return false;
  const src = $('fSource').value;
  if (src !== 'all' && j.source !== src) return false;
  const q = $('q').value.trim().toLowerCase();
  if (q && ![j.role, j.company, j.author, j.location_text, j.notes, j.apply_email, j.summary].join(' ').toLowerCase().includes(q)) return false;
  return true;
}

function expLabel(j) {
  if (j.exp_min === null && j.exp_max === null) return 'Experience not stated';
  if (j.exp_max === null) return `${j.exp_min}+ yrs`;
  return `${j.exp_min ?? 0}–${j.exp_max} yrs`;
}

async function setStatus(j, status) {
  await api('update.php', { id: j.id, status });
  j.status = status;
  render();
}

async function showText(j, pre) {
  if (pre.dataset.loaded) return;
  pre.textContent = 'Loading…';
  try { pre.textContent = (await api('jobs.php?id=' + encodeURIComponent(j.id))).post_text || ''; pre.dataset.loaded = '1'; } catch (e) { pre.textContent = e.message; }
}

async function showPoints(j, box, redo) {
  box.hidden = false;
  box.textContent = 'Writing resume points for this job…';
  try {
    let points = '';
    if (!redo && j.has_points) points = (await api('jobs.php?id=' + encodeURIComponent(j.id))).resume_points || '';
    if (!points) { points = (await api('draft.php', { id: j.id, type: 'points' })).points; j.has_points = 1; }
    box.textContent = '';
    box.append(el('pre', {}, points), el('div', { class: 'actions' },
      el('button', { onclick: () => navigator.clipboard.writeText(points).catch(() => {}) }, 'Copy'),
      el('button', { onclick: () => showPoints(j, box, true) }, 'Write again')));
  } catch (e) { box.textContent = e.message; }
}

function card(j) {
  const scored = j.ai_done === 1;
  const c = el('div', { class: 'card' }, el('div', { class: 'top' },
    scored && j.match_score !== null ? el('span', { class: 'score ' + j.tag }, j.match_score + '%') : null,
    el('span', { class: 'tag ' + (scored ? j.tag : 'none') }, scored ? (TAGS[j.tag] || j.tag) : (j.ai_done === -1 ? 'AI could not read' : 'AI is reading')),
    el('span', { class: 'role' }, scored ? (j.role || 'Role not stated') : (j.author || 'Post')),
    scored && j.company ? el('span', {}, '· ' + j.company) : null));
  if (scored) {
    c.append(el('div', { class: 'facts' },
      el('span', { class: 'chip' }, expLabel(j)),
      el('span', { class: 'chip' }, j.location_text || 'Location not stated'),
      j.work_mode && j.work_mode !== 'unknown' ? el('span', { class: 'chip' }, j.work_mode) : null,
      j.reasons.filter((r) => !/match \d+%/.test(r) || r.startsWith('✗')).map((r) => el('span', { class: 'chip' }, r))));
    if (j.summary) c.append(el('div', { class: 'summary' }, j.summary));
    if (j.strengths.length || j.gaps.length) {
      c.append(el('div', { class: 'fitgrid' },
        j.strengths.length ? el('div', {}, el('b', {}, 'Fits'), el('ul', {}, j.strengths.map((s) => el('li', {}, s)))) : null,
        j.gaps.length ? el('div', {}, el('b', {}, 'Gaps'), el('ul', {}, j.gaps.map((s) => el('li', {}, s)))) : null));
    }
  }
  c.append(el('div', { class: 'by' },
    `${SOURCES[j.source] || j.source}${j.author ? ' · ' + j.author : ''}${j.posted_ago ? ' · posted ' + j.posted_ago : ''} · collected ${(j.captured_at || '').slice(0, 10)}` + (j.apply_email ? ` · ${j.apply_email}` : '')));
  const pre = el('pre', {});
  c.append(el('details', { class: 'full', ontoggle: (e) => { if (e.target.open) showText(j, pre); } }, el('summary', {}, 'Read full post'), pre));

  const points = el('div', { class: 'points', hidden: true });
  const a = el('div', { class: 'actions' });
  if (scored && tab === 'mail') a.append(el('button', { class: 'primary', onclick: () => openDraft(j, 'email') }, j.has_draft ? 'Open email draft' : 'Draft email'));
  if (scored && tab === 'dm') a.append(el('button', { class: 'primary', onclick: () => openDraft(j, 'dm') }, j.has_dm ? 'Open DM draft' : 'Draft DM'));
  if (scored && tab === 'link') a.append(link(j.apply_link, 'Open apply link', 'btn primary'));
  if (scored) a.append(el('button', { onclick: () => showPoints(j, points, false) }, 'Resume points'));
  a.append(link(j.url, ['web', 'careers', 'target'].includes(j.source) ? 'Open job page' : 'Open post'));
  if (!j.url) a.append(link(j.author_url, 'Poster profile'));
  a.append(el('select', { onchange: (e) => setStatus(j, e.target.value) },
    Object.entries(STATUSES).map(([v, t]) => el('option', { value: v, selected: v === j.status }, t))));
  if (OPEN.includes(j.status)) {
    a.append(el('button', { onclick: () => setStatus(j, 'applied') }, 'Mark applied'), el('button', { onclick: () => setStatus(j, 'skipped') }, 'Skip'));
  }
  a.append(el('input', { class: 'notes', type: 'text', placeholder: 'Notes', value: j.notes || '',
    onchange: async (e) => { j.notes = e.target.value; await api('update.php', { id: j.id, notes: j.notes }); } }));
  c.append(a, points);
  return c;
}

function render() {
  const nav = $('tabs');
  nav.textContent = '';
  for (const [id, label] of TABS) {
    const n = jobs.filter((j) => tabsOf(j).includes(id) && passes(j)).length;
    if ((id === 'other' || id === 'unscored') && n === 0 && tab !== id) continue;
    nav.append(el('button', { class: id === tab ? 'on' : '', onclick: () => { tab = id; localStorage.setItem('tab', id); render(); } }, label, el('span', { class: 'count' }, String(n))));
  }
  const rows = jobs.filter((j) => tabsOf(j).includes(tab) && passes(j)).sort((x, y) =>
    (TAG_ORDER[x.tag] ?? 9) - (TAG_ORDER[y.tag] ?? 9) || (y.match_score || 0) - (x.match_score || 0) || String(y.captured_at).localeCompare(String(x.captured_at)));
  const list = $('list');
  list.textContent = '';
  if (!rows.length) list.append(el('div', { class: 'empty' }, jobs.length ? 'Nothing here with these filters.' : 'No job posts yet. Run the extension on LinkedIn, or press "Find jobs on the web".'));
  for (const j of rows.slice(0, 200)) list.append(card(j));
  const c = (t) => counts[t] || 0;
  $('stats').textContent = `${c('best_fit')} best · ${c('close_fit')} close · ${c('maybe_fit')} maybe · ${c('not_fit')} not a fit` + (pending ? ` · AI is reading ${pending}` : '');
}

async function load() {
  const wantAll = ['not_fit', 'all'].includes($('fTag').value);
  const d = await api('jobs.php' + (wantAll ? '?all=1' : ''));
  jobs = d.jobs; counts = d.counts; pending = d.pending; loadedAll = d.all;
  render();
  if (pending && d.ai_ready && !d.over_cap) scoreLoop();
  if (d.over_cap) $('msg').textContent = 'Your monthly AI limit is used up. It resets on the 1st.';
}

// Scores waiting posts in the background while the dashboard is open.
async function scoreLoop() {
  if (scoring) return;
  scoring = true;
  try {
    for (let i = 0; i < 80 && pending; i++) {
      const r = await api('score.php', {});
      if (r.error) { $('msg').textContent = 'AI reading stopped: ' + r.error; break; }
      const d = await api('jobs.php' + (loadedAll ? '?all=1' : ''));
      jobs = d.jobs; counts = d.counts; pending = d.pending;
      render();
      if (!r.scored) break;
    }
  } catch (e) { $('msg').textContent = 'AI reading stopped: ' + e.message; }
  scoring = false;
}

// ---------- Draft dialog ----------
let cur = null;
async function writeDraft() {
  const { job, type } = cur;
  $('dlgMsg').textContent = 'Looking up the company and writing… this takes about 20 seconds.';
  $('dlgRedo').disabled = true;
  try {
    const d = await api('draft.php', { id: job.id, type });
    if (cur && cur.job === job) {
      $('dlgSubject').value = d.subject || '';
      $('dlgBody').value = d.body;
      cur.saved = { subject: d.subject || '', body: d.body };
      $('dlgNote').textContent = d.company_note && !/^none/i.test(d.company_note) ? 'Company point used: ' + d.company_note : '';
      $('dlgMsg').textContent = `${d.body.trim().split(/\s+/).length} words. Check it and edit anything before sending.`;
    }
    if (type === 'dm') job.has_dm = 1; else job.has_draft = 1;
  } catch (e) { $('dlgMsg').textContent = e.message; }
  $('dlgRedo').disabled = false;
}

async function openDraft(job, type) {
  cur = { job, type, sent: false, saved: { subject: '', body: '' } };
  const email = type === 'email';
  $('dlgTitle').textContent = (email ? 'Email for ' : 'LinkedIn message for ') + (job.role || 'this role');
  $('dlgTo').textContent = email ? 'To: ' + (job.apply_email || 'no email found') : 'To: ' + (job.author || 'the poster');
  $('dlgSubject').style.display = email ? '' : 'none';
  $('dlgSubject').value = ''; $('dlgBody').value = ''; $('dlgNote').textContent = ''; $('dlgMsg').textContent = '';
  $('dlgGo').textContent = email ? 'Open in Gmail' : 'Copy and open profile';
  $('dlg').showModal();
  if (email ? job.has_draft : job.has_dm) {
    try {
      const d = await api('jobs.php?id=' + encodeURIComponent(job.id));
      $('dlgSubject').value = d.draft_subject || '';
      $('dlgBody').value = (email ? d.draft_body : d.dm_body) || '';
      cur.saved = { subject: $('dlgSubject').value, body: $('dlgBody').value };
      if (d.company_note && !/^none/i.test(d.company_note)) $('dlgNote').textContent = 'Company point used: ' + d.company_note;
    } catch (e) { $('dlgMsg').textContent = e.message; }
  }
  if (!$('dlgBody').value) writeDraft();
}

async function saveDraft() {
  if (!cur) return;
  const { job, type, saved } = cur;
  const body = $('dlgBody').value, subject = $('dlgSubject').value;
  if (body === saved.body && subject === saved.subject) return;
  await api('update.php', type === 'dm' ? { id: job.id, dm_body: body } : { id: job.id, draft_subject: subject, draft_body: body });
  cur.saved = { subject, body };
}

async function go() {
  const { job, type } = cur;
  if (cur.sent) { await setStatus(job, 'applied'); $('dlg').close(); return; }
  await saveDraft();
  if (type === 'email') {
    window.open('https://mail.google.com/mail/?view=cm&fs=1&to=' + encodeURIComponent(job.apply_email || '') + '&su=' + encodeURIComponent($('dlgSubject').value) + '&body=' + encodeURIComponent($('dlgBody').value), '_blank', 'noopener');
    $('dlgMsg').textContent = 'Gmail opened with the email filled in. Attach your resume and send, then mark it applied here.';
  } else {
    try { await navigator.clipboard.writeText($('dlgBody').value); } catch {}
    const u = safeUrl(job.author_url) || safeUrl(job.url);
    if (u) window.open(u, '_blank', 'noopener');
    $('dlgMsg').textContent = 'Message copied. Paste it in LinkedIn and send, then mark it applied here.';
  }
  cur.sent = true;
  $('dlgGo').textContent = 'Mark as applied';
}

// ---------- Settings ----------
function field(label, input, hint) { return el('label', { class: 'field' }, el('span', {}, label), input, hint ? el('small', { class: 'muted' }, hint) : null); }

async function renderSettings() {
  const root = $('v-settings');
  root.textContent = 'Loading…';
  me = await api('me.php');
  const p = me.prefs, pr = me.profile || {};
  const f = {
    name: el('input', { type: 'text', value: me.name || '' }),
    resume: el('textarea', { rows: 14, placeholder: 'Paste the full text of your resume here' }, me.resume_text || ''),
    summary: el('textarea', { rows: 4 }, pr.summary || ''),
    phone: el('input', { type: 'text', value: pr.phone || '' }), email: el('input', { type: 'text', value: pr.email || '' }), linkedin: el('input', { type: 'text', value: pr.linkedin || '' }),
    pref: el('input', { type: 'text', value: p.locations_preferred.join(', ') }), ok: el('input', { type: 'text', value: p.locations_ok.join(', ') }),
    country: el('input', { type: 'text', value: p.country }),
    remote: el('input', { type: 'checkbox', checked: p.remote_ok }), six: el('input', { type: 'checkbox', checked: p.reject_six_day }), web: el('input', { type: 'checkbox', checked: p.web_search }),
    expMin: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: p.exp_min }), expMax: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: p.exp_max }),
    minMatch: el('input', { type: 'number', min: 0, max: 100, value: p.min_match }),
    searches: el('textarea', { rows: 5 }, p.searches.join('\n')), watch: el('textarea', { rows: 5, placeholder: 'Press "Suggest companies for my profile", or add lines like greenhouse:companyslug Company name' }, p.watchlist.join('\n')),
    feedMin: el('input', { type: 'number', min: 0, max: 30, value: p.feed_minutes }), searchMin: el('input', { type: 'number', min: 0, max: 30, value: p.search_minutes })
  };
  const msg = el('span', { class: 'muted' });
  const collect = () => ({
    name: f.name.value, resume_text: f.resume.value,
    profile: { summary: f.summary.value, phone: f.phone.value, email: f.email.value, linkedin: f.linkedin.value },
    prefs: { locations_preferred: f.pref.value, locations_ok: f.ok.value, country: f.country.value, remote_ok: f.remote.checked, reject_six_day: f.six.checked, web_search: f.web.checked,
      exp_min: f.expMin.value, exp_max: f.expMax.value, min_match: f.minMatch.value, searches: f.searches.value, watchlist: f.watch.value, feed_minutes: f.feedMin.value, search_minutes: f.searchMin.value }
  });
  const save = async (rescore) => {
    msg.textContent = 'Saving…';
    try {
      me = await api('me.php', { action: 'save', rescore, ...collect() });
      if (!me.resume_changed) { msg.textContent = rescore ? 'Saved. Open jobs will be re-read with the new settings.' : 'Saved.'; return; }
      msg.textContent = 'New resume saved. Rebuilding your profile, LinkedIn searches and company watchlist from it… about a minute.';
      const r = await api('me.php', { action: 'retarget' });
      f.summary.value = r.summary || f.summary.value;
      f.searches.value = (r.searches || []).join('\n');
      f.watch.value = (r.watchlist || []).join('\n');
      msg.textContent = 'Done. Profile, searches and watchlist now follow the new resume. Open jobs are being re-read and old drafts were cleared.';
    } catch (e) { msg.textContent = e.message; }
  };
  const upload = el('input', { type: 'file', accept: '.pdf,.docx,.txt', hidden: true, onchange: async (e) => {
    const file = e.target.files[0];
    if (!file) return;
    if (file.size > 6000000) { msg.textContent = 'That file is larger than 6 MB.'; return; }
    msg.textContent = 'Reading ' + file.name + '…';
    try {
      const bytes = new Uint8Array(await file.arrayBuffer());
      let bin = '';
      for (let i = 0; i < bytes.length; i += 8192) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
      const r = await api('me.php', { action: 'extract_resume', filename: file.name, data: btoa(bin) });
      f.resume.value = r.text;
      msg.textContent = 'Resume text loaded from ' + file.name + '. Check it, then press Save to switch your matching and drafts to it.';
    } catch (err) { msg.textContent = err.message; }
    e.target.value = '';
  } });
  const suggest = async () => {
    msg.textContent = 'Looking for companies that hire for your profile in your locations and checking their careers pages… about a minute.';
    try {
      const r = await api('me.php', { action: 'suggest_watchlist' });
      f.watch.value = (r.watchlist || []).join('\n');
      msg.textContent = r.companies.length ? 'Added: ' + r.companies.join(' · ') : 'No company with a readable careers board and open roles in your locations was found this time.';
    } catch (e) { msg.textContent = e.message; }
  };
  const build = async () => {
    await save(false);
    msg.textContent = 'AI is reading your resume…';
    try {
      const r = await api('me.php', { action: 'build_profile' });
      f.summary.value = r.summary;
      if (!f.searches.value.trim()) f.searches.value = r.suggested_searches.join('\n');
      msg.textContent = 'Profile built. Suggested searches: ' + r.suggested_searches.join(' · ');
    } catch (e) { msg.textContent = e.message; }
  };

  const tg = me.targets || { total: 0, checked: 0, with_jobs: 0, lines: [] };
  const fTargets = el('textarea', { rows: 10, placeholder: 'One company per line: Company | note | High, Medium or Low' }, tg.lines.join('\n'));
  const tMsg = el('span', { class: 'muted' }, `${tg.total} companies · ${tg.checked} checked so far · openings found at ${tg.with_jobs}`);
  const targetsPanel = el('div', { class: 'panel' }, el('h2', {}, 'Target companies'),
    el('p', { class: 'muted' }, 'Every day the web search checks the next 16 companies on this list for openings that fit your resume and locations, highest priority first, then starts over. Results appear under the "Target company" source.'),
    field('Companies', fTargets, 'One per line: Company | note | High, Medium or Low'),
    el('div', { class: 'actions' },
      el('button', { class: 'primary', onclick: async () => { tMsg.textContent = 'Saving…'; try { me = await api('me.php', { action: 'save_targets', targets: fTargets.value }); tMsg.textContent = `Saved. ${me.targets.total} companies on your list.`; } catch (e) { tMsg.textContent = e.message; } } }, 'Save list'),
      el('button', { onclick: async () => { tMsg.textContent = 'Checking the next 8 companies… about a minute.'; try { const r = await api('me.php', { action: 'check_targets' }); tMsg.textContent = `Checked ${r.checked.join(', ')}. ${r.added} new openings added.`; } catch (e) { tMsg.textContent = e.message; } } }, 'Check the next 8 now'),
      tMsg));

  const ext = el('div', { class: 'panel' }, el('h2', {}, 'LinkedIn extension'));
  if (me.risk_accepted) {
    ext.append(el('p', {}, 'Dashboard URL: ', el('code', {}, location.origin + location.pathname.replace(/\/[^/]*$/, ''))),
      el('p', {}, 'Extension token: ', el('code', {}, me.api_token)),
      el('p', {}, el('a', { class: 'btn', href: 'assets/feed-job-collector-extension.zip' }, 'Download the extension'),
        ' Unzip it, open chrome://extensions, turn on Developer mode, press "Load unpacked" and pick the folder.'));
  } else {
    const ok = el('input', { type: 'checkbox' });
    ext.append(el('div', { class: 'warn' },
      el('p', {}, el('b', {}, 'Read this before using the extension.')),
      el('p', {}, 'The extension scrolls LinkedIn for you and copies hiring posts into this dashboard. LinkedIn’s rules prohibit software that automates activity or copies content from its site. LinkedIn can detect this, and it can warn you, restrict your account for days or weeks, or close it permanently.'),
      el('p', {}, 'The web job search and company pages on this dashboard work without the extension and carry no LinkedIn risk. Using the extension is your choice and your responsibility.'),
      el('label', { class: 'check' }, ok, ' I understand the risk to my LinkedIn account and want to use the extension.'),
      el('button', { onclick: async () => { if (!ok.checked) return; await api('me.php', { action: 'accept_risk' }); renderSettings(); } }, 'Show my extension token')));
  }
  const pw = el('input', { type: 'password', placeholder: 'New password (8+ characters)' });
  const pwMsg = el('span', { class: 'muted' });

  root.textContent = '';
  root.append(el('div', { class: 'settings' },
    el('div', { class: 'panel' }, el('h2', {}, 'Your resume'),
      el('p', { class: 'muted' }, 'Jobs are matched against this text, and drafts use only facts from it. Upload a PDF, Word or text file, or paste the text. Saving a changed resume rebuilds your profile, searches and watchlist, re-reads open jobs and clears old drafts.'),
      field('Name', f.name),
      el('div', { class: 'actions' }, upload, el('button', { class: 'primary', onclick: () => upload.click() }, 'Upload resume'), el('button', { onclick: build }, 'Rebuild profile summary')),
      field('Resume', f.resume),
      field('Profile summary', f.summary, 'Written by the AI from your resume. Edit freely.'),
      el('div', { class: 'three' }, field('Phone', f.phone), field('Email', f.email), field('LinkedIn', f.linkedin))),
    el('div', { class: 'panel' }, el('h2', {}, 'Matching rules'),
      el('div', { class: 'three' }, field('Preferred locations', f.pref, 'Comma separated. Can reach Best fit.'), field('Also acceptable', f.ok, 'Capped at Close fit.'), field('Country', f.country)),
      el('label', { class: 'check' }, f.remote, ' Remote jobs are fine'),
      el('label', { class: 'check' }, f.six, ' Reject 6-day work weeks'),
      el('div', { class: 'three' }, field('Reject jobs asking less than (years)', f.expMin), field('Reject jobs asking more than (years)', f.expMax), field('Minimum match %', f.minMatch)),
      el('p', { class: 'muted' }, 'Jobs in any other city are rejected. A job passes experience unless its maximum is below your lower number or its minimum is above your upper number.')),
    el('div', { class: 'panel' }, el('h2', {}, 'Where jobs come from'),
      field('LinkedIn searches', f.searches, 'One per line, up to 6. The extension scrolls your feed first, then these.'),
      el('div', { class: 'three' }, field('Feed minutes', f.feedMin), field('Search minutes (total)', f.searchMin), el('span', {})),
      el('label', { class: 'check' }, f.web, ' Daily AI web search for recent openings'),
      field('Company watchlist', f.watch, 'Checked daily for new roles in your locations. One per line: greenhouse:slug Name, lever:slug Name or ashby:slug Name.'),
      el('div', { class: 'actions' }, el('button', { onclick: suggest }, 'Suggest companies for my profile'))),
    el('div', { class: 'actions sticky' }, el('button', { class: 'primary', onclick: () => save(false) }, 'Save'), el('button', { onclick: () => save(true) }, 'Save and re-read open jobs'), msg),
    targetsPanel,
    ext,
    el('div', { class: 'panel' }, el('h2', {}, 'Account'),
      el('p', { class: 'muted' }, `AI usage this month: $${me.month_cost.toFixed(2)}` + (me.cap_usd === null ? '' : ` of $${me.cap_usd.toFixed(0)}`)),
      el('div', { class: 'actions' }, pw, el('button', { onclick: async () => { try { await api('me.php', { action: 'password', password: pw.value }); pw.value = ''; pwMsg.textContent = 'Password changed.'; } catch (e) { pwMsg.textContent = e.message; } } }, 'Change password'), pwMsg))));
}

// ---------- Admin ----------
async function renderAdmin() {
  const root = $('v-admin');
  root.textContent = 'Loading…';
  const d = await api('admin.php');
  const msg = el('div', { class: 'muted' });
  const act = async (data) => { try { const r = await api('admin.php', data); if (r.join_path) msg.textContent = 'Send this link: ' + location.origin + location.pathname.replace(/\/[^/]*$/, '/') + r.join_path; else renderAdmin(); } catch (e) { msg.textContent = e.message; } };
  const uName = el('input', { type: 'text', placeholder: 'username' }), fName = el('input', { type: 'text', placeholder: 'Full name' }), cap = el('input', { type: 'number', value: 25, min: 0, max: 200 });
  root.textContent = '';
  root.append(el('div', { class: 'settings' },
    el('div', { class: 'panel' }, el('h2', {}, 'People'),
      el('table', {}, el('tr', {}, ['User', 'Status', 'Jobs', 'AI this month', 'Cap', ''].map((h) => el('th', {}, h))),
        d.users.map((u) => el('tr', {},
          el('td', {}, `${u.name || ''} (${u.username})` + (u.is_admin ? ' · admin' : '')), el('td', {}, u.status), el('td', {}, String(u.jobs)),
          el('td', {}, '$' + u.month_cost.toFixed(2)), el('td', {}, u.cap_usd === null ? 'none' : '$' + u.cap_usd),
          el('td', {}, u.is_admin ? null : [
            el('button', { onclick: () => { const v = prompt('Monthly cap in USD', u.cap_usd ?? 25); if (v !== null) act({ action: 'cap', id: u.id, cap_usd: v }); } }, 'Cap'),
            el('button', { onclick: () => act({ action: u.status === 'disabled' ? 'enable' : 'disable', id: u.id }) }, u.status === 'disabled' ? 'Enable' : 'Disable'),
            el('button', { onclick: () => act({ action: 'reinvite', id: u.id }) }, 'New invite link')])))),
      el('h2', {}, 'Invite someone'),
      el('div', { class: 'actions' }, uName, fName, el('span', {}, 'Cap $'), cap, el('button', { class: 'primary', onclick: () => act({ action: 'invite', username: uName.value, name: fName.value, cap_usd: cap.value }) }, 'Create invite link')),
      msg),
    el('div', { class: 'panel' }, el('h2', {}, 'AI usage this month'),
      el('p', { class: 'muted' }, 'Model: ' + d.model),
      el('table', {}, el('tr', {}, ['Kind', 'Calls', 'Cost'].map((h) => el('th', {}, h))), d.usage_by_kind.map((k) => el('tr', {}, el('td', {}, k.kind), el('td', {}, String(k.calls)), el('td', {}, '$' + k.cost.toFixed(2))))),
      d.last_ai_error ? el('p', { class: 'err' }, 'Last AI error: ' + d.last_ai_error) : null)));
}

// ---------- Routing ----------
function route() {
  const v = ['settings', 'admin'].includes(location.hash.slice(1)) ? location.hash.slice(1) : 'jobs';
  for (const name of ['jobs', 'settings', 'admin']) $('v-' + name).hidden = name !== v;
  document.querySelectorAll('#views a').forEach((a) => a.classList.toggle('on', a.getAttribute('href') === '#' + v));
  if (v === 'settings') renderSettings().catch((e) => { $('v-settings').textContent = e.message; });
  else if (v === 'admin') renderAdmin().catch((e) => { $('v-admin').textContent = e.message; });
  else load().catch((e) => { $('msg').textContent = e.message; });
}

if ($('list')) {
  $('dlgRedo').addEventListener('click', writeDraft);
  $('dlgCopy').addEventListener('click', async () => { try { await navigator.clipboard.writeText($('dlgBody').value); $('dlgMsg').textContent = 'Copied.'; } catch { $('dlgMsg').textContent = 'Could not copy.'; } });
  $('dlgClose').addEventListener('click', async () => { await saveDraft().catch(() => {}); $('dlg').close(); cur = null; render(); });
  $('dlgGo').addEventListener('click', () => go().catch((e) => { $('dlgMsg').textContent = e.message; }));
  $('btnFind').addEventListener('click', async () => {
    $('btnFind').disabled = true;
    $('msg').textContent = 'Searching the web for recent openings… this can take a minute or two.';
    try { const r = await api('me.php', { action: 'find_jobs' }); $('msg').textContent = `Found ${r.web} new from web search and ${r.careers} from company pages.`; await load(); }
    catch (e) { $('msg').textContent = e.message; }
    $('btnFind').disabled = false;
  });
  $('fTag').addEventListener('input', () => { if (['not_fit', 'all'].includes($('fTag').value) && !loadedAll) load().catch(() => {}); else render(); });
  for (const id of ['q', 'fStatus', 'fSource']) $(id).addEventListener('input', render);
  if (!TABS.some(([id]) => id === tab)) tab = 'mail';
  window.addEventListener('hashchange', route);
  route();
  setInterval(() => { if (!$('v-jobs').hidden && !scoring && !document.hidden && !$('dlg').open) load().catch(() => {}); }, 60000);
}
