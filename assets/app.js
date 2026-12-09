const $ = (id) => document.getElementById(id);
const TABS = [['all', 'All jobs'], ['mail', 'Mail apply'], ['dm', 'LinkedIn DM'], ['link', 'Apply link / form'], ['other', 'Unclear how to apply'], ['unscored', 'Being read by AI']];
const TAGS = { best_fit: 'Best fit', close_fit: 'Close fit', maybe_fit: 'Maybe fit', not_fit: 'Not a fit' };
const TAG_ORDER = { best_fit: 0, close_fit: 1, maybe_fit: 2, not_fit: 3 };
const STATUSES = { new: 'New', to_apply: 'To apply', applied: 'Applied', followed_up: 'Followed up', interview: 'Interview', offer: 'Offer', rejected: 'Rejected', skipped: 'Skipped' };
const SOURCES = { feed: 'LinkedIn feed', search: 'LinkedIn search', web: 'Web search', careers: 'Company page', target: 'Target company', naukri: 'Naukri' };
const OPEN = ['new', 'to_apply'];
let hiddenOld = 0, maxAge = 5;
let jobs = [], counts = {}, pending = 0, depthPending = 0, resumes = [], loadedAll = false, me = null, scoring = false;
const GRADES = { S: 'Shown', N: 'Named only', X: 'Nothing' };
let tab = localStorage.getItem('tab2') || 'all';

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
const ICONS = {
  chev: 'M6 9l6 6 6-6', inbox: 'M22 12h-6l-2 3h-4l-2-3H2M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11',
  building: 'M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 7h1M14 7h1M9 11h1M14 11h1M9 15h1M14 15h1'
};
function icon(name) {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('class', 'i'); svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  path.setAttribute('d', ICONS[name]);
  svg.append(path);
  return svg;
}
let toastTimer = null;
function toast(text) {
  const t = $('toast');
  t.textContent = text;
  t.classList.add('on');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('on'), 3200);
}
function emptyState(ico, title, text) {
  return el('div', { class: 'empty' }, el('div', { class: 'ico' }, icon(ico)), el('h2', {}, title), el('p', {}, text));
}
function pageHead(title, sub, ...right) {
  return el('div', { class: 'head' }, el('div', {}, el('h1', {}, title), el('p', {}, sub)), el('div', { class: 'grow' }), ...right);
}
const safeUrl = (u) => (typeof u === 'string' && /^https?:\/\//i.test(u) ? u : '');
const link = (u, text, cls = 'btn') => (safeUrl(u) ? el('a', { class: cls, href: safeUrl(u), target: '_blank', rel: 'noopener noreferrer' }, text) : null);

async function api(path, data) {
  const res = await fetch('api/' + path, data ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) } : {});
  if (res.status === 401) { location.reload(); throw new Error('Logged out'); }
  const out = await res.json().catch(() => ({ error: 'Server error ' + res.status }));
  if (!res.ok) throw Object.assign(new Error(out.error || 'Server error ' + res.status), { status: res.status, data: out });
  return out;
}

// ---------- Jobs ----------
function tabsOf(j) {
  if (j.ai_done !== 1) return ['all', 'unscored'];
  const t = [];
  if (j.apply_methods.includes('email')) t.push('mail');
  if (j.apply_methods.includes('dm')) t.push('dm');
  if (j.apply_methods.includes('link')) t.push('link');
  return ['all', ...(t.length ? t : ['other'])];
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
  toast(`Marked "${STATUSES[status]}"`);
  render();
}

async function showText(j, pre) {
  if (pre.dataset.loaded) return;
  pre.textContent = 'Loading…';
  try { pre.textContent = (await api('jobs.php?id=' + encodeURIComponent(j.id))).post_text || ''; pre.dataset.loaded = '1'; } catch (e) { pre.textContent = e.message; }
}

// The score a job is ranked by: its depth score once the depth check has run, the first-pass match score until then.
const graded = (j) => j.depth_state === 1 && j.depth_score !== null;
const scoreOf = (j) => (graded(j) ? j.depth_score : j.match_score);

// Which resume to send. The best by depth score; others within 5 points are named too, because either would do.
function applyWith(j) {
  if (resumes.length < 2 || !graded(j)) return null;
  const s = j.depth_scores || {};
  const best = resumes.find((r) => r.id === j.apply_resume && s[r.id]);
  if (!best) return null;
  const close = resumes.filter((r) => r.id !== best.id && s[r.id] && s[best.id].d - s[r.id].d <= 5);
  const text = close.length && close.length === resumes.length - 1 && resumes.length > 2 ? 'any of your resumes' : [best, ...close].map((r) => r.name).join(' or ');
  return { best, close, text };
}
// True when a job's grades were made with an older version of a resume, or before a resume was added.
const staleGrades = (j) => graded(j) && resumes.some((r) => !(j.depth_scores || {})[r.id] || j.depth_scores[r.id].v !== r.version);

async function runDepth(j) {
  j._depthBusy = true; render();
  try {
    const r = await api('draft.php', { id: j.id, type: 'fit' });
    Object.assign(j, r.job);
    j._depth = r.depth;
    toast('Depth check done');
  } catch (e) { toast(e.message); }
  j._depthBusy = false; render();
}

// The depth check of one job: every requirement the job states, graded against each resume.
function depthBox(j) {
  const box = el('div', { class: 'depth' });
  const fill = (d) => {
    box.textContent = '';
    const many = d.resumes.length > 1;
    const sel = d.resumes.find((r) => r.id === j._depthSel) || d.resumes.find((r) => r.id === j.apply_resume) || d.resumes[0];
    box.append(el('div', { class: 'dres' }, d.resumes.map((r) => el('button', { class: 'dre' + (r.id === sel.id ? ' on' : ''), onclick: () => { j._depthSel = r.id; render(); } },
      el('b', {}, many ? r.name : 'Your resume'),
      el('span', {}, `Depth ${r.depth ?? '–'}%` + (r.kw === null ? '' : ` · keywords ${r.kw}%`)),
      many && r.id === j.apply_resume ? el('span', { class: 'pill best_fit' }, 'Best for this job') : null,
      r.graded_version !== r.version ? el('span', { class: 'pill maybe_fit', title: 'This resume was changed after the check. Re-check to grade the new text.' }, 'older version graded') : null))));
    const count = { S: 0, N: 0, X: 0 };
    d.reqs.forEach((q, i) => { if (q.must) count[sel.grades[i][0]]++; });
    box.append(el('div', { class: 'muted small' },
      `Must-haves${many ? ' with ' + sel.name : ''}: ${count.S} shown, ${count.N} named only, ${count.X} nothing. Must-haves count double in the depth score.`
      + (d.limited ? ' Limited description: this was graded on a short post or listing card, not a full job description.' : '')));
    box.append(el('div', { class: 'tablebox' }, el('table', { class: 'dtable' },
      el('tr', {}, el('th', {}, 'What the job asks'), d.resumes.map((r) => el('th', {}, many ? r.name : 'Your resume'))),
      d.reqs.map((q, i) => el('tr', {},
        el('td', {}, el('div', {}, q.r), el('div', { class: 'muted small' }, `${q.must ? 'Must-have' : 'Nice to have'} · ${q.cat}`),
          sel.grades[i][1] ? el('div', { class: 'ev' }, (many ? sel.name + ': ' : '') + sel.grades[i][1]) : null),
        d.resumes.map((r) => el('td', {}, el('span', { class: 'pill g' + r.grades[i][0], title: r.grades[i][1] || '' }, GRADES[r.grades[i][0]]))))))));
    if (d.keywords.length) {
      box.append(el('div', { class: 'small' }, el('b', {}, `Keywords${many ? ' in ' + sel.name : ''}: `),
        sel.missing.length ? `${d.keywords.length - sel.missing.length} of ${d.keywords.length} found. Not found: ` : `all ${d.keywords.length} found.`,
        sel.missing.length ? el('span', { class: 'muted' }, sel.missing.join(', ')) : null));
    }
  };
  if (j._depth) { fill(j._depth); return box; }
  box.textContent = 'Loading the depth check…';
  (async () => {
    try {
      const d = (await api('jobs.php?id=' + encodeURIComponent(j.id))).depth;
      if (!d) { box.textContent = 'The stored depth check could not be read. Run it again.'; return; }
      j._depth = d;
      fill(d);
    } catch (e) { box.textContent = e.message; }
  })();
  return box;
}

function pointsBox(j) {
  const box = el('div', { class: 'points' });
  const fill = (points) => {
    box.textContent = '';
    box.append(el('pre', {}, points), el('div', { class: 'actions' },
      el('button', { onclick: () => navigator.clipboard.writeText(points).then(() => toast('Copied'), () => {}) }, 'Copy'),
      el('button', { onclick: () => { j._points = null; j.has_points = 0; j._wantPoints = true; render(); } }, 'Write again')));
  };
  if (j._points) { fill(j._points); return box; }
  box.textContent = j.has_points ? 'Loading…' : 'Writing resume points for this job… about 15 seconds.';
  (async () => {
    try {
      let points = j.has_points ? (await api('jobs.php?id=' + encodeURIComponent(j.id))).resume_points || '' : '';
      if (!points) { points = (await api('draft.php', { id: j.id, type: 'points' })).points; j.has_points = 1; }
      j._points = points;
      fill(points);
    } catch (e) { box.textContent = e.message; }
  })();
  return box;
}

let openId = null;

function detail(j) {
  const scored = j.ai_done === 1;
  const d = el('div', { class: 'detail' });
  if (scored) {
    if (j.summary) d.append(el('div', { class: 'summary' }, j.summary));
    const aw = applyWith(j);
    if (aw) d.append(el('div', {}, el('b', {}, 'Apply with: '), aw.text + '. ', el('span', { class: 'muted' }, resumes.filter((r) => j.depth_scores[r.id]).map((r) => `${r.name} ${j.depth_scores[r.id].d}%`).join(' · '))));
    if (graded(j)) d.append(depthBox(j));
    else if (j.strengths.length || j.gaps.length) {
      d.append(el('div', { class: 'fitgrid' },
        j.strengths.length ? el('div', {}, el('b', {}, 'Fits'), el('ul', {}, j.strengths.map((x) => el('li', {}, x)))) : null,
        j.gaps.length ? el('div', {}, el('b', {}, 'Gaps'), el('ul', {}, j.gaps.map((x) => el('li', {}, x)))) : null));
    }
    d.append(el('div', { class: 'chips' }, j.reasons.map((r) => el('span', { class: 'chip' }, r))));
  }
  d.append(el('div', { class: 'muted small' },
    `${j.author ? 'Posted by ' + j.author + ' · ' : ''}collected ${(j.captured_at || '').slice(0, 10)}` + (j.apply_email ? ` · ${j.apply_email}` : '')));
  const pre = el('pre', {});
  d.append(el('details', { class: 'full', ontoggle: (e) => { if (e.target.open) showText(j, pre); } }, el('summary', {}, 'Read the full post'), pre));
  const a = el('div', { class: 'actions' });
  if (scored && j.tag !== 'not_job') {
    const waiting = j.depth_state === 0 || j.depth_state === 2;
    a.append(el('button', { disabled: j._depthBusy || waiting, title: 'Grades every requirement of this job against ' + (resumes.length > 1 ? 'each of your resumes' : 'your resume') + '. One AI call, a few cents.',
      onclick: () => runDepth(j) }, j._depthBusy ? 'Checking… about 30 seconds' : waiting ? 'Depth check waiting' : graded(j) ? (staleGrades(j) ? 'Re-check with my current resumes' : 'Check again') : 'Run the depth check'),
      el('button', { onclick: () => { j._wantPoints = true; render(); } }, 'Tailor resume points'));
  }
  const jobLink = link(j.url, ['web', 'careers', 'target', 'naukri'].includes(j.source) ? 'Open job page' : 'Open post') || link(j.author_url, 'Poster profile');
  if (jobLink) a.append(jobLink);
  if (OPEN.includes(j.status)) a.append(el('button', { onclick: () => setStatus(j, 'applied') }, 'Mark applied'), el('button', { onclick: () => setStatus(j, 'skipped') }, 'Skip'));
  a.append(el('input', { class: 'notes', type: 'text', name: 'job-note', autocomplete: 'off', placeholder: 'Add a note', value: j.notes || '', 'aria-label': 'Notes',
    onchange: async (e) => { j.notes = e.target.value; await api('update.php', { id: j.id, notes: j.notes }); toast('Note saved'); } }));
  d.append(a);
  if (!OPEN.includes(j.status) && j.status !== 'skipped' && resumes.length > 1) {
    d.append(el('label', { class: 'sentwith muted small' }, 'Resume you sent: ',
      el('select', { onchange: async (e) => { j.applied_resume = e.target.value || null; await api('update.php', { id: j.id, applied_resume: e.target.value }); toast('Saved'); } },
        el('option', { value: '', selected: !j.applied_resume }, 'Not recorded'), resumes.map((r) => el('option', { value: r.id, selected: r.id === j.applied_resume }, r.name)))));
  }
  if (j._wantPoints || j._points) d.append(pointsBox(j));
  return d;
}

function row(j) {
  const scored = j.ai_done === 1;
  const open = openId === j.id;
  let primary = null;
  // On "All jobs" the button follows the job's own way to apply: email first, then link, then DM.
  const m = j.apply_methods || [];
  const kind = tab !== 'all' ? tab : m.includes('email') ? 'mail' : m.includes('link') ? 'link' : m.includes('dm') ? 'dm' : '';
  if (scored && kind === 'mail') primary = el('button', { class: 'dark', onclick: () => openDraft(j, 'email') }, j.has_draft ? 'Open draft' : 'Draft email');
  if (scored && kind === 'dm') primary = el('button', { class: 'dark', onclick: () => openDraft(j, 'dm') }, j.has_dm ? 'Open draft' : 'Draft message');
  if (scored && kind === 'link') primary = link(j.apply_link, 'Apply', 'btn dark');
  const sub = el('div', { class: 'row-sub' },
    el('span', { class: 'pill ' + (scored ? j.tag : '') }, scored ? (TAGS[j.tag] || j.tag) : (j.ai_done === -1 ? 'AI could not read' : 'AI is reading')));
  if (scored) sub.append(el('span', {}, expLabel(j)), el('span', { class: 'dot' }, j.location_text || 'Location not stated'));
  sub.append(el('span', { class: 'dot' }, SOURCES[j.source] || j.source));
  if (j.posted_ago && j.posted_ago !== 'unknown') sub.append(el('span', { class: 'dot' }, 'posted ' + j.posted_ago));
  if (graded(j) && j.kw_score !== null) sub.append(el('span', { class: 'dot', title: 'Share of the job\'s key terms found anywhere in the resume' }, `keywords ${j.kw_score}%`));
  const aw = scored ? applyWith(j) : null;
  if (aw) sub.append(el('span', { class: 'pill with', title: 'The resume with the best depth score for this job' }, 'Apply with: ' + aw.text));
  if (scored && (j.depth_state === 0 || j.depth_state === 2)) sub.append(el('span', { class: 'pill' }, 'depth check waiting'));
  if (graded(j) && j.depth_limited) sub.append(el('span', { class: 'pill', title: 'Graded on a short post or listing card, not a full job description. A high score here says less, so it is never ranked best fit.' }, 'limited description'));
  if (!OPEN.includes(j.status)) sub.append(el('span', { class: 'pill' }, STATUSES[j.status]));
  const head = el('div', { class: 'row-head', onclick: () => { openId = open ? null : j.id; render(); } },
    el('div', { class: 'score ' + (scored ? j.tag : ''), title: !scored ? '' : graded(j) ? 'Depth score: how much of what the job asks your best resume shows' : 'First-pass match score. The depth check has not run on this job.' },
      el('span', {}, scored && scoreOf(j) !== null ? scoreOf(j) + '%' : '…'), scored && scoreOf(j) !== null && j.tag !== 'not_job' ? el('small', {}, graded(j) ? 'depth' : 'first pass') : null),
    el('div', { class: 'row-main' },
      el('div', { class: 'row-title' }, scored ? (j.role || 'Role not stated') : (j.author || 'Post'), scored && j.company ? el('span', { class: 'muted' }, ' · ' + j.company) : null),
      sub),
    el('div', { class: 'row-actions', onclick: (e) => e.stopPropagation() },
      primary,
      el('select', { 'aria-label': 'Status', onchange: (e) => setStatus(j, e.target.value) },
        Object.entries(STATUSES).map(([v, t]) => el('option', { value: v, selected: v === j.status }, t))),
      el('button', { class: 'ghost sq', 'aria-label': open ? 'Hide details' : 'Show details', onclick: () => { openId = open ? null : j.id; render(); } }, icon('chev'))));
  const r = el('div', { class: 'row' + (open ? ' open' : '') }, head);
  if (open) r.append(detail(j));
  return r;
}

function render() {
  const nav = $('tabs');
  nav.textContent = '';
  for (const [id, label] of TABS) {
    const n = jobs.filter((j) => tabsOf(j).includes(id) && passes(j)).length;
    if ((id === 'other' || id === 'unscored') && n === 0 && tab !== id) continue;
    nav.append(el('button', { class: id === tab ? 'on' : '', onclick: () => { tab = id; localStorage.setItem('tab2', id); render(); } }, label, el('span', { class: 'count' }, String(n))));
  }
  const rows = jobs.filter((j) => tabsOf(j).includes(tab) && passes(j)).sort((x, y) =>
    (TAG_ORDER[x.tag] ?? 9) - (TAG_ORDER[y.tag] ?? 9) || (scoreOf(y) || 0) - (scoreOf(x) || 0) || String(y.captured_at).localeCompare(String(x.captured_at)));
  const list = $('list');
  list.textContent = '';
  if (!rows.length) {
    list.append(jobs.length
      ? emptyState('inbox', 'Nothing here', 'No jobs match this tab and these filters. Try another tab or widen the filters.')
      : emptyState('inbox', 'No jobs yet', runs.web ? 'The web search is running. Openings appear here as it finds them, in about three minutes.' : 'Press "Search the web" to look for recent openings, or run the extension on LinkedIn.'));
  } else {
    list.append(el('div', { class: 'listbox' }, rows.slice(0, 200).map(row)));
  }
  const c = (t) => counts[t] || 0;
  $('stats').textContent = `${c('best_fit')} best fit · ${c('close_fit')} close · ${c('maybe_fit')} maybe · ${c('not_fit')} not a fit` + (pending ? ` · AI is reading ${pending}` : '') + (depthPending ? ` · depth check waiting on ${depthPending}` : '') + (hiddenOld ? ` · ${hiddenOld} older than ${maxAge} days hidden` : '');
  $('navJobs').textContent = String(c('best_fit') + c('close_fit') + c('maybe_fit'));
}

async function load() {
  const wantAll = ['not_fit', 'all'].includes($('fTag').value);
  const d = await api('jobs.php' + (wantAll ? '?all=1' : ''));
  keepOpen(d.jobs);
  jobs = d.jobs; counts = d.counts; pending = d.pending; depthPending = d.depth_pending || 0; resumes = d.resumes || []; loadedAll = d.all; hiddenOld = d.hidden_old || 0; maxAge = d.max_age_days ?? 5;
  render();
  if ((pending || depthPending) && d.ai_ready && !d.over_cap) scoreLoop();
  if (d.over_cap) $('msg').textContent = 'Your monthly AI limit is used up. It resets on the 1st.';
}

// A fresh list from the server replaces the rows; what is loaded or open in a row carries over.
function keepOpen(fresh) {
  const old = new Map(jobs.map((j) => [j.id, j]));
  for (const j of fresh) {
    const o = old.get(j.id);
    if (!o) continue;
    for (const k of ['_depthSel', '_points', '_wantPoints', '_depthBusy']) if (o[k] !== undefined) j[k] = o[k];
    if (o._depth && o.depth_score === j.depth_score && JSON.stringify(o.depth_scores) === JSON.stringify(j.depth_scores)) j._depth = o._depth;
  }
}

// Reads waiting posts, then runs the depth check on the jobs that came through, in the background while the dashboard is open.
async function scoreLoop() {
  if (scoring) return;
  scoring = true;
  try {
    for (let i = 0; i < 150 && (pending || depthPending); i++) {
      const r = await api('score.php', {});
      if (r.error) { $('msg').textContent = 'AI reading stopped: ' + r.error; break; }
      const d = await api('jobs.php' + (loadedAll ? '?all=1' : ''));
      keepOpen(d.jobs);
      jobs = d.jobs; counts = d.counts; pending = d.pending; depthPending = d.depth_pending || 0; resumes = d.resumes || resumes; hiddenOld = d.hidden_old || 0;
      render();
      if (!r.scored && !r.graded) break;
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
      $('dlgNote').textContent = draftNote(d);
      $('dlgMsg').textContent = `${d.body.trim().split(/\s+/).length} words. Check it and edit anything before sending.`;
    }
    if (type === 'dm') job.has_dm = 1; else job.has_draft = 1;
  } catch (e) { $('dlgMsg').textContent = e.message; }
  $('dlgRedo').disabled = false;
}

// What the draft answers and how long it is, shown under the text.
function draftNote(d) {
  const note = d.company_note && !/^none/i.test(d.company_note) ? d.company_note : '';
  const size = d.words ? (d.subject !== undefined && d.subject !== '' ? `${d.words} words` : `${d.chars} characters`) : '';
  return [note, size].filter(Boolean).join('\n');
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
      $('dlgNote').textContent = draftNote(d);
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
    summary: el('textarea', { rows: 4 }, pr.summary || ''),
    roles: el('textarea', { rows: 3, placeholder: 'One job title per line' }, (p.roles || []).join('\n')), rolesAdj: el('textarea', { rows: 3, placeholder: 'One job title per line' }, (p.roles_adjacent || []).join('\n')),
    phone: el('input', { type: 'text', value: pr.phone || '' }), email: el('input', { type: 'text', value: pr.email || '' }), linkedin: el('input', { type: 'text', value: pr.linkedin || '' }),
    pref: el('input', { type: 'text', value: p.locations_preferred.join(', ') }), ok: el('input', { type: 'text', value: p.locations_ok.join(', ') }),
    country: el('input', { type: 'text', value: p.country }),
    remote: el('input', { type: 'checkbox', checked: p.remote_ok }), six: el('input', { type: 'checkbox', checked: p.reject_six_day }), web: el('input', { type: 'checkbox', checked: p.web_search }),
    expMin: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: p.exp_min }), expMax: el('input', { type: 'number', min: 0, max: 50, step: 0.5, value: p.exp_max }),
    minMatch: el('input', { type: 'number', min: 0, max: 100, value: p.min_match }),
    bestMatch: el('input', { type: 'number', min: 0, max: 100, value: p.best_match ?? 70 }),
    maxAgeWeb: el('input', { type: 'number', min: 0, max: 90, value: p.max_age_days_web ?? 10 }),
    searches: el('textarea', { rows: 5 }, p.searches.join('\n')), watch: el('textarea', { rows: 5, placeholder: 'Press "Suggest companies for my profile", or add lines like greenhouse:companyslug Company name' }, p.watchlist.join('\n')),
    maxAge: el('input', { type: 'number', min: 0, max: 90, value: p.max_age_days ?? 5 }),
    nkSearches: el('textarea', { rows: 5, placeholder: 'Job title | City' }, (p.naukri_searches || []).join('\n')),
    nkPages: el('input', { type: 'number', min: 1, max: 5, value: p.naukri_pages ?? 3 }), nkExp: el('input', { type: 'number', min: 0, max: 40, value: p.naukri_experience ?? '' }),
    feedMin: el('input', { type: 'number', min: 0, max: 30, value: p.feed_minutes }), searchMin: el('input', { type: 'number', min: 0, max: 30, value: p.search_minutes })
  };
  const msg = el('span', { class: 'muted' });

  // Up to three resumes. Every job is graded against each of them; the main one also drives the first pass, the searches and the profile.
  let rs = (me.resumes.length ? me.resumes : [{ id: null, name: 'Main resume', text: me.resume_text || '', version: 1, is_main: 1 }]).map((r) => ({ ...r }));
  const resBox = el('div', { class: 'resumes' }), recheckBox = el('div', { class: 'recheck' });
  const readFile = async (file, r, area) => {
    if (!file) return;
    if (file.size > 6000000) { msg.textContent = 'That file is larger than 6 MB.'; return; }
    msg.textContent = 'Reading ' + file.name + '…';
    try {
      const bytes = new Uint8Array(await file.arrayBuffer());
      let bin = '';
      for (let i = 0; i < bytes.length; i += 8192) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
      const out = await api('me.php', { action: 'extract_resume', filename: file.name, data: btoa(bin) });
      r.text = out.text; area.value = out.text;
      msg.textContent = 'Resume text loaded from ' + file.name + '. Check it, then press Save.';
    } catch (err) { msg.textContent = err.message; }
  };
  const drawResumes = () => {
    resBox.textContent = '';
    rs.forEach((r, i) => {
      const area = el('textarea', { rows: 9, placeholder: 'Paste the full text of this resume', oninput: (e) => { r.text = e.target.value; } }, r.text || '');
      const file = el('input', { type: 'file', accept: '.pdf,.docx,.txt', hidden: true, onchange: async (e) => { await readFile(e.target.files[0], r, area); e.target.value = ''; } });
      resBox.append(el('div', { class: 'resume' },
        el('div', { class: 'resume-top' },
          el('input', { type: 'text', value: r.name || '', placeholder: 'Name, for example Fintech PM', 'aria-label': 'Resume name', maxlength: 60, oninput: (e) => { r.name = e.target.value; } }),
          el('label', { class: 'check' }, el('input', { type: 'radio', name: 'main-resume', checked: !!r.is_main, onchange: () => { rs.forEach((x) => { x.is_main = x === r ? 1 : 0; }); } }), ' Main'),
          file, el('button', { onclick: () => file.click() }, 'Upload'),
          rs.length > 1 ? el('button', { onclick: () => { if (!confirm(`Remove "${r.name || 'this resume'}"? Its grades are removed too. This takes effect when you press Save.`)) return; rs.splice(i, 1); if (!rs.some((x) => x.is_main)) rs[0].is_main = 1; drawResumes(); } }, 'Remove') : null),
        area,
        r.id ? el('small', { class: 'muted' }, `Version ${r.version}. Changing the text makes a new version, so scores before and after can be compared.`) : null));
    });
    if (rs.length < (me.max_resumes || 3)) resBox.append(el('button', { onclick: () => { rs.push({ id: null, name: '', text: '', version: 1, is_main: 0 }); drawResumes(); } }, 'Add another resume'));
  };
  const drawRecheck = () => {
    const k = me.recheck || { jobs: 0, cost: 0, waiting: 0 };
    recheckBox.textContent = '';
    if (k.waiting) recheckBox.append(el('p', {}, `${k.waiting} job${k.waiting === 1 ? ' is' : 's are'} waiting for the depth check. It runs while the Jobs page is open.`));
    if (!k.jobs) { if (!k.waiting) recheckBox.append(el('p', { class: 'muted' }, 'Every open job is graded against your resumes as they are now.')); return; }
    recheckBox.append(el('p', {}, `${k.jobs} open job${k.jobs === 1 ? ' has' : 's have'} no depth check yet, or one made with an older version of your resumes.`),
      el('button', { class: 'dark', onclick: async () => {
        const mins = Math.max(1, Math.round(k.jobs / 6));
        if (!confirm(`Grade ${k.jobs} open job${k.jobs === 1 ? '' : 's'} against your saved resumes now?\n\nThis costs about $${k.cost.toFixed(2)} in AI usage and takes about ${mins} minute${mins === 1 ? '' : 's'}. It runs while the Jobs page is open. Unsaved changes on this page are not included.`)) return;
        try { me = await api('me.php', { action: 'recheck' }); location.hash = '#jobs'; toast('Depth check started'); } catch (e) { msg.textContent = e.message; }
      } }, `Re-check open jobs (about $${k.cost.toFixed(2)})`));
  };
  drawResumes(); drawRecheck();
  const collect = () => ({
    name: f.name.value, resumes: rs.map((r) => ({ id: r.id, name: r.name, text: r.text, is_main: r.is_main })),
    profile: { summary: f.summary.value, phone: f.phone.value, email: f.email.value, linkedin: f.linkedin.value },
    prefs: { locations_preferred: f.pref.value, locations_ok: f.ok.value, country: f.country.value, remote_ok: f.remote.checked, reject_six_day: f.six.checked, web_search: f.web.checked,
      exp_min: f.expMin.value, exp_max: f.expMax.value, min_match: f.minMatch.value, best_match: f.bestMatch.value, max_age_days_web: f.maxAgeWeb.value, searches: f.searches.value, watchlist: f.watch.value, feed_minutes: f.feedMin.value, search_minutes: f.searchMin.value,
      max_age_days: f.maxAge.value, naukri_searches: f.nkSearches.value, naukri_pages: f.nkPages.value, naukri_experience: f.nkExp.value,
      roles: f.roles.value.split(/\r?\n/), roles_adjacent: f.rolesAdj.value.split(/\r?\n/) }
  });
  const save = async (rescore) => {
    const k = me.recheck || {};
    if (rescore && k.reread_jobs && !confirm(`Re-read ${k.reread_jobs} jobs you have not acted on?\n\nThis only happens if your rules or main resume changed. The first pass costs about $${(k.reread_jobs * k.reread_each).toFixed(2)} in AI usage; jobs it lets through that have no depth check yet are then graded too, at about $${(k.each || 0.03).toFixed(2)} each. For a changed resume alone, "Re-check open jobs" is cheaper.`)) return;
    msg.textContent = 'Saving…';
    try {
      me = await api('me.php', { action: 'save', rescore, ...collect() });
      rs = me.resumes.map((r) => ({ ...r }));
      drawResumes(); drawRecheck();
      msg.textContent = (rescore ? 'Saved. Open jobs will be re-read with the new settings.' : 'Saved.')
        + (me.resumes_changed ? ' Your resumes changed. Nothing was re-graded: press "Re-check open jobs" when you want the new text graded.' : '')
        + (me.resume_changed ? ' Drafts written from the old main resume were cleared.' : '');
    } catch (e) { msg.textContent = e.message; }
  };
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

  const ext = el('div', { class: 'panel', id: 'p-ext' }, el('h2', {}, 'LinkedIn extension'), el('p', {}, 'Collects hiring posts from your feed and saved searches.'));
  if (me.risk_accepted) {
    ext.append(el('p', {}, 'Dashboard URL: ', el('code', {}, location.origin + location.pathname.replace(/\/[^/]*$/, ''))),
      el('p', {}, 'Extension token: ', el('code', {}, me.api_token)),
      el('p', { style: 'margin-top:10px' }, el('a', { class: 'btn', href: 'assets/feed-job-collector-extension.zip' }, 'Download the extension'),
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
  const pw = el('input', { type: 'password', name: 'new-password', autocomplete: 'new-password', placeholder: 'New password (8+ characters)' });
  const pwMsg = el('span', { class: 'muted' });

  root.textContent = '';
  const sections = [['p-resume', 'Resume'], ['p-rules', 'Matching rules'], ['p-sources', 'Job sources'], ['p-ext', 'LinkedIn extension'], ['p-account', 'Account']];
  root.append(pageHead('Settings', 'Your resume, matching rules and where jobs come from.'), el('div', { class: 'settings-wrap' },
    el('div', { class: 'subnav' }, sections.map(([id, label]) => el('a', { href: '#settings', onclick: (e) => { e.preventDefault(); document.getElementById(id).scrollIntoView({ behavior: 'smooth' }); } }, label))),
    el('div', { class: 'settings' },
    el('div', { class: 'panel', id: 'p-resume' }, el('h2', {}, 'Your resumes'),
      el('p', {}, `Keep up to ${me.max_resumes || 3} versions of your resume. Every job is graded against each one, requirement by requirement, and the job list tells you which to apply with. Drafts use only facts from the recommended resume. The main resume also drives the first read of each post, your searches and your profile. Upload a PDF, Word or text file, or paste the text.`),
      field('Name', f.name),
      resBox,
      el('div', { class: 'recheckwrap' }, el('b', {}, 'Depth check on open jobs'), el('p', { class: 'muted small' }, 'Saving a changed resume does not re-grade anything by itself, because grading costs AI usage. You start it here and see the cost first.'), recheckBox),
      field('Profile summary', f.summary, 'Written by the AI from your main resume. Edit freely.'),
      el('div', { class: 'actions', style: 'margin:-6px 0 14px' }, el('button', { onclick: build }, 'Rebuild profile summary from the main resume')),
      el('div', { class: 'two' }, field('Roles you are looking for', f.roles, 'Job titles the web search, company check and matching aim at. Leave empty to let the AI work them out from your resume.'),
        field('Other roles you are open to', f.rolesAdj, 'Differently titled jobs your experience fits.')),
      el('div', { class: 'three' }, field('Phone', f.phone), field('Email', f.email), field('LinkedIn', f.linkedin))),
    el('div', { class: 'panel', id: 'p-rules' }, el('h2', {}, 'Matching rules'), el('p', {}, 'Jobs that break these rules are rejected whatever their score. The two score bars below apply to the depth score once a job has had its depth check, and to the first-pass match score until then.'),
      el('div', { class: 'three' }, field('Preferred locations', f.pref, 'Comma separated. Can reach Best fit.'), field('Also acceptable', f.ok, 'Capped at Close fit.'), field('Country', f.country)),
      el('label', { class: 'check' }, f.remote, ' Remote jobs are fine'),
      el('label', { class: 'check' }, f.six, ' Reject 6-day work weeks'),
      el('div', { class: 'three' }, field('Reject jobs asking less than (years)', f.expMin), field('Reject jobs asking more than (years)', f.expMax), field('Minimum match %', f.minMatch)),
      el('div', { class: 'three' }, field('Hide jobs published more than (days) ago', f.maxAge, 'Strict. Older jobs are not kept or shown, unless you already marked them. 0 turns this off.'),
        field('Same limit for company career pages (days)', f.maxAgeWeb, 'For web search, career boards and target companies, whose postings stay open longer.'),
        field('Best fit starts at match %', f.bestMatch, 'Also needs a preferred location or remote, and a full description.')),
      el('p', { class: 'muted' }, 'Jobs in any other city are rejected. A job passes experience unless its maximum is below your lower number or its minimum is above your upper number.')),
    el('div', { class: 'panel', id: 'p-sources' }, el('h2', {}, 'Job sources'), el('p', {}, 'LinkedIn and Naukri searches, the web search and company career boards. Nothing runs by itself: each source runs when you press its button.'),
      field('LinkedIn searches', f.searches, 'One per line, up to 6. The extension scrolls your feed first, then these.'),
      el('div', { class: 'three' }, field('Feed minutes', f.feedMin), field('Search minutes (total)', f.searchMin), el('span', {})),
      field('Naukri searches', f.nkSearches, 'One per line as: job title | city. Use "remote" as the city for work-from-home jobs. The extension reads these when you press Start Naukri.'),
      el('div', { class: 'three' }, field('Naukri pages per search', f.nkPages, '20 jobs a page.'), field('Your experience for Naukri (years)', f.nkExp, 'Naukri shows jobs whose range includes this.'), el('span', {})),
      el('label', { class: 'check' }, f.web, ' Include the AI web search when I press "Search the web". It runs on the strongest model and costs roughly $1 to $2.50 a press; the exact figure shows under Insights, AI spend.'),
      field('Company watchlist', f.watch, 'Checked for new roles in your locations when you press "Search the web". One per line: greenhouse:slug Name, lever:slug Name or ashby:slug Name.'),
      el('div', { class: 'actions' }, el('button', { onclick: suggest }, 'Suggest companies for my profile'))),
    el('div', { class: 'savebar' }, el('button', { class: 'dark', onclick: () => save(false) }, 'Save'), el('button', { onclick: () => save(true) }, 'Save and re-read open jobs'), msg),
    ext,
    el('div', { class: 'panel', id: 'p-account' }, el('h2', {}, 'Account'),
      el('p', {}, `AI usage this month: $${me.month_cost.toFixed(2)}` + (me.cap_usd === null ? '' : ` of $${me.cap_usd.toFixed(0)}`)),
      el('p', { style: 'margin:10px 0 14px' }, el('a', { class: 'btn', href: './?setup=1' }, 'Run setup again'), el('span', { class: 'muted small', style: 'margin-left:10px' }, 'Goes through the six setup screens with what you have saved. Nothing changes until you press Continue on a screen.')),
      el('div', { class: 'actions' }, pw, el('button', { onclick: async () => { try { await api('me.php', { action: 'password', password: pw.value }); pw.value = ''; pwMsg.textContent = 'Password changed.'; } catch (e) { pwMsg.textContent = e.message; } } }, 'Change password'), pwMsg)))));
}

// ---------- Target companies ----------
// Runs are recorded on the server, so progress shows in every tab, survives a refresh,
// and a second request is refused while one is going.
let runs = { web: null, targets: null }, runsAt = 0, driving = false, webMine = false, runNote = '';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const clock = (sec) => { sec = Math.max(0, Math.round(sec)); return sec < 90 ? `${sec} sec` : `${Math.round(sec / 60)} min`; };

function setRuns(r) { if (r) { runs = { web: r.web, targets: r.targets }; runsAt = Date.now(); } drawRuns(); }
async function syncRuns() { try { setRuns((await api('me.php?runs=1')).runs); } catch {} return runs; }

// Rebuilds the banner only when its shape changes; every second it just updates the numbers,
// so the Stop button is never replaced under the pointer.
let runSig = '';
function drawRuns() {
  const bar = $('runbar');
  const since = (Date.now() - runsAt) / 1000;
  const v = {};
  if (runs.web) {
    const ran = runs.web.elapsed + since, est = Math.max(runs.web.estimate, 30), left = est - ran;
    v.wTitle = runs.web.step === 'boards' ? 'Checking your company career boards' : 'Searching the web for openings';
    v.wLeft = left > 5 ? `about ${clock(left)} left` : 'almost done';
    v.wSub = `Step ${runs.web.step === 'boards' ? 2 : 1} of 2 · running for ${clock(ran)}. You can keep using the dashboard.`;
    v.wBar = Math.min(95, Math.round((ran / est) * 100));
  }
  if (runs.targets) {
    const t = runs.targets;
    v.tTitle = `Checking target companies: ${t.done} of ${t.total}`;
    v.tLeft = `about ${clock(Math.max(0, t.remaining - Math.min(since, 60)))} left`;
    v.tSub = `${t.added} new opening${t.added === 1 ? '' : 's'} so far · running for ${clock(t.elapsed + since)}. Keep this tab open until it finishes.`;
    v.tBar = Math.max(2, Math.round((t.done / Math.max(1, t.total)) * 100));
  }
  const sig = [!!runs.web, !!runs.targets, runNote].join('|');
  if (sig !== runSig) {
    runSig = sig;
    bar.textContent = '';
    const box = (p, ...extra) => el('div', { class: 'run' },
      el('div', { class: 'run-top' }, el('span', { class: 'spin' }), el('b', { 'data-k': p + 'Title' }), el('span', { class: 'grow' }), el('span', { class: 'muted small', 'data-k': p + 'Left' }), ...extra),
      el('div', { class: 'run-sub', 'data-k': p + 'Sub' }),
      el('div', { class: 'bar' }, el('i', { 'data-k': p + 'Bar' })));
    if (runs.web) bar.append(box('w'));
    if (runs.targets) bar.append(box('t', el('button', { onclick: stopTargets }, 'Stop')));
    if (runNote) bar.append(el('div', { class: 'run' }, el('div', { class: 'run-top' }, el('span', { class: 'err' }, runNote), el('span', { class: 'grow' }), el('button', { onclick: () => { runNote = ''; drawRuns(); } }, 'Dismiss'))));
    bar.hidden = !bar.childElementCount;
  }
  for (const n of bar.querySelectorAll('[data-k]')) {
    const val = v[n.dataset.k];
    if (n.dataset.k.endsWith('Bar')) n.style.width = val + '%';
    else if (n.textContent !== val) n.textContent = val;
  }
  const set = (id, on, idle, busy) => { const n = $(id); if (!n) return; n.disabled = on; n.classList.toggle('busy', on); const lab = n.querySelector('.lab'); if (lab) lab.textContent = on ? busy : idle; };
  set('btnFind', !!runs.web, 'Search the web', 'Searching…');
  set('btnTargets', !!runs.targets, 'Check target companies', 'Checking…');
  set('tCheck', !!runs.targets, 'Check all companies', 'Checking…');
}

// Why openings a web search found were not kept, in a few words.
function webDrops(g) {
  return [[g.dup, 'already saved'], [g.old, `older than ${g.days} days`], [g.closed, 'already closed'], [g.board, 'job-board links'], [g.bad, 'no usable link'], [g.late, 'left for the next run']]
    .filter(([n]) => n).map(([n, t]) => `${n} ${t}`).join(', ');
}
const WEB_RESULT = { added: 'Kept', dup: 'Already saved', old: 'Too old', closed: 'Closed', board: 'Job-board link', bad: 'No usable link', late: 'Next run' };

async function searchWeb() {
  if (runs.web) return;
  await syncRuns();
  if (runs.web) { toast('A web search is already running'); return; }
  runs.web = { step: 'web', elapsed: 0, estimate: 180 }; runsAt = Date.now(); webMine = true; drawRuns();
  setTimeout(syncRuns, 1500); // pick up the server's own time estimate
  try {
    const r = await api('me.php', { action: 'find_jobs' });
    setRuns(r.runs);
    const g = r.log;
    toast(`Web search finished: ${r.web} new from the web` + (g ? ` (found ${g.found}; ${webDrops(g) || 'none dropped'})` : '') + `, ${r.careers} from company pages`);
    await load().catch(() => {});
  } catch (e) {
    if (e.status === 409) { setRuns(e.data.runs); toast('A web search is already running'); }
    else { await syncRuns(); if (!runs.web) { runNote = 'Web search stopped: ' + e.message; drawRuns(); } }
  }
  webMine = false;
}

async function checkAllTargets() {
  await syncRuns();
  if (runs.targets) { toast('A company check is already running'); driveTargets(); return; }
  const m = await api('me.php');
  const total = m.targets.total;
  if (!total) { toast('Add companies to your target list first'); return; }
  const batches = Math.ceil(total / 8);
  if (!confirm(`Check all ${total} target companies now?\n\nThis takes about ${Math.max(1, Math.round(batches * 1.1))} minutes and costs roughly $${(batches * 0.1).toFixed(2)} in AI usage. Keep this tab open until it finishes.`)) return;
  runs.targets = { total, done: 0, added: 0, elapsed: 0, remaining: batches * 65, busy: true }; runsAt = Date.now(); runNote = ''; drawRuns();
  driveTargets(true);
}

// Sends one batch after another until the server says the list is done or the run was stopped.
async function driveTargets(start) {
  if (driving) return;
  driving = true;
  let fails = 0, last = null;
  for (;;) {
    try {
      const r = await api('me.php', { action: 'check_targets', start: !!start });
      start = false; fails = 0; last = r;
      setRuns(r.runs);
      if (r.finished) break;
    } catch (e) {
      start = false;
      if (e.status === 409 && e.data.busy) { setRuns(e.data.runs); await sleep(6000); await syncRuns(); if (!runs.targets) break; continue; }
      if (e.status === 409) { setRuns(e.data.runs); break; }
      if (e.status === 402 || e.status === 400 || ++fails >= 3) { await api('me.php', { action: 'stop_targets' }).catch(() => {}); runNote = 'Company check stopped: ' + e.message; await syncRuns(); break; }
      await sleep(4000);
    }
  }
  driving = false;
  drawRuns();
  if (last) toast(`${last.stopped ? 'Stopped after' : 'Checked'} ${last.done} companies, ${last.added} new openings`);
  await load().catch(() => {});
  if (!$('v-targets').hidden) renderTargets().catch(() => {});
}

async function stopTargets() {
  try { setRuns((await api('me.php', { action: 'stop_targets' })).runs); toast('Stopping. The batch in progress will still finish.'); } catch (e) { toast(e.message); }
}

let tFilter = { chance: 'all', hires: 'all', q: '' };
async function renderTargets() {
  const root = $('v-targets');
  if (!root.childElementCount) root.textContent = 'Loading…';
  me = await api('me.php');
  const t = me.targets;
  $('navTargets').textContent = String(t.total);
  const msg = el('span', { class: 'muted small' });
  const editor = el('textarea', { rows: 12 }, t.lines.join('\n'));
  const editBox = el('div', { hidden: true, style: 'margin-bottom:16px' },
    field('Companies', editor, 'One per line: Company | note | High, Medium or Low. Removing a line removes the company.'),
    el('div', { class: 'actions' }, el('button', { class: 'dark', onclick: async () => {
      try { await api('me.php', { action: 'save_targets', targets: editor.value }); toast('List saved'); renderTargets(); } catch (e) { msg.textContent = e.message; }
    } }, 'Save list')));
  const check = el('button', { class: 'dark', id: 'tCheck', onclick: () => checkAllTargets().catch((e) => toast(e.message)) }, el('span', { class: 'lab' }, 'Check all companies'));
  const body = el('div', {});
  const draw = () => {
    const q = tFilter.q.toLowerCase();
    const rows = t.rows.filter((r) => (tFilter.chance === 'all' || r.chance === tFilter.chance) && (tFilter.hires === 'all' || (r.hires_here || 'unchecked') === tFilter.hires)
      && (!q || (r.name + ' ' + r.info + ' ' + (r.roles_seen || '')).toLowerCase().includes(q)));
    const order = { safe: 0, match: 1, reach: 2 };
    rows.sort((x, y) => (y.found - x.found) || ((order[x.chance] ?? 3) - (order[y.chance] ?? 3)) || (y.priority - x.priority) || x.name.localeCompare(y.name));
    body.textContent = '';
    if (!rows.length) { body.append(emptyState('building', t.total ? 'No companies match' : 'No target companies yet', t.total ? 'Change the filters to see more of your list.' : 'Press "Edit list" and add the companies you want checked.')); return; }
    body.append(el('div', { class: 'tablebox' }, el('table', {},
      el('tr', {}, ['Company', 'Your chances', 'Hires your kind of role here', 'Roles seen', 'Openings found'].map((h) => el('th', {}, h))),
      rows.map((r) => el('tr', {},
        el('td', { class: 'name' }, r.name, el('small', {}, r.info || '')),
        el('td', {}, r.chance ? el('span', { class: 'pill ' + r.chance }, r.chance[0].toUpperCase() + r.chance.slice(1)) : el('span', { class: 'muted' }, r.checked ? 'Not rated' : 'Not checked yet'), r.why ? el('div', { class: 'muted small', style: 'margin-top:4px;max-width:300px' }, r.why) : null),
        el('td', {}, r.hires_here ? el('span', { class: 'pill ' + r.hires_here }, { yes: 'Yes', no: 'No', unclear: 'Unclear' }[r.hires_here]) : el('span', { class: 'muted' }, '–')),
        el('td', { style: 'max-width:260px' }, r.roles_seen && !/^none/i.test(r.roles_seen) ? r.roles_seen : el('span', { class: 'muted' }, r.checked ? 'None seen' : '–')),
        el('td', {}, r.found ? el('a', { href: '#jobs', onclick: () => { $('fSource').value = 'target'; $('q').value = r.name.replace(/\s*\(.*$/, ''); } }, `${r.found} in Jobs`) : el('span', { class: 'muted' }, '0')))))));
  };
  const sel = (key, opts) => el('select', { onchange: (e) => { tFilter[key] = e.target.value; draw(); } }, opts.map(([v, l]) => el('option', { value: v, selected: tFilter[key] === v }, l)));
  const n = (f) => t.rows.filter(f).length;
  root.textContent = '';
  root.append(
    pageHead('Target companies', 'Checked for openings that fit your resume only when you press the button. Ratings are the AI’s estimate from what it found on the web.',
      el('button', { onclick: () => { editBox.hidden = !editBox.hidden; } }, 'Edit list'), check),
    el('div', { class: 'stats' },
      el('div', { class: 'stat' }, el('b', {}, String(t.total)), el('span', {}, 'companies on your list')),
      el('div', { class: 'stat' }, el('b', {}, String(t.checked)), el('span', {}, 'checked so far')),
      el('div', { class: 'stat' }, el('b', {}, String(n((r) => r.hires_here === 'yes'))), el('span', {}, 'hire your kind of role here')),
      el('div', { class: 'stat' }, el('b', {}, String(n((r) => r.chance === 'match' || r.chance === 'safe'))), el('span', {}, 'rated match or safe'))),
    editBox,
    el('div', { class: 'filters' },
      el('input', { type: 'search', name: 'company-filter', autocomplete: 'off', placeholder: 'Search company or role', value: tFilter.q, oninput: (e) => { tFilter.q = e.target.value; draw(); } }),
      sel('chance', [['all', 'Any chance'], ['safe', 'Safe'], ['match', 'Match'], ['reach', 'Reach']]),
      sel('hires', [['all', 'Hiring here: any'], ['yes', 'Yes'], ['no', 'No'], ['unclear', 'Unclear'], ['unchecked', 'Not checked yet']]),
      msg),
    body);
  draw();
  drawRuns();
}

// ---------- Insights ----------
function hbar(label, n, max, text, soft) {
  return el('div', { class: 'hb' }, el('span', {}, label), el('div', { class: 'track' }, el('i', { class: soft ? 'soft' : '', style: `width:${max ? Math.max(n ? 2 : 0, Math.round((n / max) * 100)) : 0}%` })), el('span', { class: 'val' }, text ?? String(n)));
}
const pct = (a, b) => (b ? Math.round((a / b) * 100) + '%' : '–');
const KINDS = { depth: 'Depth checks', score: 'Reading and first-pass matching', draft: 'Writing drafts', lookup: 'Company lookups', websearch: 'Target company check', jobsearch: 'Web search for openings', watchlist: 'Company suggestions', tailor: 'Resume points', extract: 'Reading resumes', profile: 'Building profiles', targets: 'Building company lists' };

// What the depth checks say about each resume: where it wins, and what it only names or lacks.
let gapResume = null;
function depthCards(d) {
  const dp = d.depth, many = dp.resumes.length > 1;
  const wrap = el('div', {});
  const card = (title, sub, ...kids) => el('div', { class: 'card', style: 'margin-bottom:16px' }, el('h2', {}, title), el('p', {}, sub), ...kids);
  if (!dp.graded) {
    wrap.append(card('Resume depth', 'How much of what jobs ask your resume shows, names only, or lacks.',
      el('span', { class: 'muted' }, dp.waiting ? `The depth check is waiting on ${dp.waiting} jobs. It runs while the Jobs page is open.`
        : dp.recheck ? `No job has had a depth check yet. ${dp.recheck} open jobs can be graded: start it from Settings, under your resumes.` : 'No job has had a depth check yet. New jobs are graded as they are collected.')));
    return wrap;
  }
  const withJobs = dp.resumes.filter((r) => r.jobs);
  const maxBest = Math.max(1, ...withJobs.map((r) => r.best_for));
  wrap.append(card(many ? 'Which resume wins' : 'Resume depth', `Across ${dp.graded} graded jobs. Depth is how much of what a job asks the resume shows; keywords is how many of the job's key terms appear in it.`
    + (many && dp.either ? ` On ${dp.either} of them the top two resumes are within 5 points, so either would do.` : ''),
    el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Resume', many ? 'Best for' : null, 'Average depth', 'Average keywords', 'Since the last change'].filter(Boolean).map((h) => el('th', {}, h))),
      withJobs.map((r) => el('tr', {},
        el('td', { class: 'name' }, r.name, el('small', {}, `version ${r.version} · ${r.jobs} jobs graded`)),
        many ? el('td', { style: 'min-width:150px' }, hbar('', r.best_for, maxBest, `${r.best_for} jobs`)) : null,
        el('td', {}, r.avg_depth === null ? '–' : r.avg_depth + '%'), el('td', {}, r.avg_kw === null ? '–' : r.avg_kw + '%'),
        el('td', {}, r.change ? `${r.change.before}% → ${r.change.after}% on the same ${r.change.jobs} jobs (version ${r.change.from} to ${r.change.to})` : el('span', { class: 'muted' }, 'No earlier version graded on the same jobs')))))),
    dp.waiting ? el('p', { class: 'muted small', style: 'margin-top:10px' }, `${dp.waiting} more jobs are waiting for the depth check.`) : null));

  const cur = withJobs.find((r) => r.id === gapResume) || [...withJobs].sort((a, b) => b.best_for - a.best_for)[0];
  const list = (items, empty) => {
    const max = Math.max(1, ...items.map((g) => g.jobs));
    return items.length ? items.map((g) => hbar(g.cat, g.jobs, max, `${g.jobs} job${g.jobs === 1 ? '' : 's'}` + (g.must ? ` · ${g.must} must-have` : ''))) : el('span', { class: 'muted' }, empty);
  };
  const body = el('div', { class: 'grid2', style: 'margin-bottom:0' });
  const draw = () => {
    body.textContent = '';
    body.append(
      el('div', {}, el('b', {}, 'Named only'), el('p', { class: 'muted small', style: 'margin-bottom:8px' }, 'The resume mentions it but no line shows you doing it. If you have done it, write a bullet that says what you did and what came of it.'),
        list(cur.named, 'Nothing is only named.')),
      el('div', {}, el('b', {}, 'Nothing in the resume'), el('p', { class: 'muted small', style: 'margin-bottom:8px' }, 'The resume neither shows nor names it. Add it if you have it; otherwise it is experience to gain, or a kind of job to skip.'),
        list(cur.nothing, 'Nothing is missing outright.')));
  };
  draw();
  wrap.append(card('Gaps to fix', 'What graded jobs ask for that the resume does not show, by number of jobs. Each job counts once per category.',
    many ? el('div', { class: 'actions', style: 'margin-bottom:12px' }, el('span', { class: 'muted small' }, 'Resume'),
      el('select', { 'aria-label': 'Resume', onchange: (e) => { gapResume = e.target.value; renderInsights(); } }, withJobs.map((r) => el('option', { value: r.id, selected: r.id === cur.id }, r.name)))) : null,
    body));
  return wrap;
}

async function renderInsights() {
  const root = $('v-insights');
  if (!root.childElementCount) root.textContent = 'Loading…';
  const d = await api('stats.php');
  const f = d.funnel, openFit = d.open.best_fit + d.open.close_fit + d.open.maybe_fit;
  const card = (title, sub, ...kids) => el('div', { class: 'card' }, el('h2', {}, title), el('p', {}, sub), ...kids);

  // What deserves attention, worked out from the numbers below.
  const todo = [];
  if (d.open.best_fit) todo.push(`${d.open.best_fit} best-fit job${d.open.best_fit === 1 ? ' is' : 's are'} waiting for you to apply.`);
  if (d.expiring) todo.push(`${d.expiring} open job${d.expiring === 1 ? '' : 's'} will pass the ${d.max_age_days}-day limit within a day and drop off the list.`);
  if (d.follow_up) todo.push(`${d.follow_up} application${d.follow_up === 1 ? '' : 's'} sent over a week ago with no update. Worth a follow-up.`);
  if (f.fit && !f.applied) todo.push('You have fit jobs but no applications marked yet.');
  else if (f.fit) todo.push(`You have applied to ${f.applied} of ${f.fit} fit jobs (${pct(f.applied, f.fit)}).`);
  const rej = Object.entries(d.reject).filter(([k]) => k !== 'Not a job opening').sort((a, b) => b[1] - a[1]);
  const rejTotal = rej.reduce((n, [, v]) => n + v, 0);
  if (rej.length && rejTotal) todo.push(`Most real jobs are rejected for: ${rej[0][0].toLowerCase()} (${pct(rej[0][1], rejTotal)} of rejections).`);
  const src = Object.entries(d.by_source).filter(([k, v]) => v.jobs >= 10 && ['feed', 'search', 'naukri'].includes(k)).sort((a, b) => b[1].fit / b[1].jobs - a[1].fit / a[1].jobs);
  if (src.length > 1) todo.push(`Of the sources you collect yourself, ${SOURCES[src[0][0]] || src[0][0]} gives the best share of fit jobs (${pct(src[0][1].fit, src[0][1].jobs)}); ${SOURCES[src[src.length - 1][0]] || src[src.length - 1][0]} the lowest (${pct(src[src.length - 1][1].fit, src[src.length - 1][1].jobs)}).`);
  const dp = d.depth, dres = dp.resumes.filter((r) => r.jobs), many = dp.resumes.length > 1;
  if (dp.recheck) todo.push(`${dp.recheck} open job${dp.recheck === 1 ? ' has' : 's have'} no depth check against your current resumes. Start it from Settings, under your resumes.`);
  const lead = [...dres].sort((a, b) => b.best_for - a.best_for)[0];
  if (lead && many) todo.push(`${lead.name} is the best resume for ${lead.best_for} of ${dp.graded} graded jobs.`);
  const fix = dres.map((r) => [r, r.named[0]]).filter(([, g]) => g && g.jobs >= 3).sort((a, b) => b[1].jobs - a[1].jobs)[0];
  if (fix) todo.push(`Quickest resume fix: "${fix[1].cat}" is asked for in ${fix[1].jobs} graded jobs and ${many ? fix[0].name : 'your resume'} only names it. A bullet that shows it would lift those scores.`);
  if (d.cap_usd !== null && d.month_cost > d.cap_usd * 0.8) todo.push(`AI spend is at $${d.month_cost.toFixed(2)} of your $${d.cap_usd.toFixed(0)} monthly cap.`);

  const dayKeys = Object.keys(d.days), dayMax = Math.max(1, ...dayKeys.map((k) => d.days[k].collected));
  const srcRows = Object.entries(d.by_source).sort((a, b) => b[1].fit - a[1].fit);
  const rejMax = Math.max(1, ...Object.values(d.reject));
  const applyMax = Math.max(1, ...Object.values(d.apply));
  const coMax = Math.max(1, ...Object.values(d.companies));
  const useMax = Math.max(0.01, ...d.usage.map((u) => u.cost));

  root.textContent = '';
  root.append(
    pageHead('Insights', 'Where your jobs come from, what fits, and what to act on. Counts cover everything collected so far.'),
    el('div', { class: 'stats' },
      el('div', { class: 'stat' }, el('b', {}, String(openFit)), el('span', {}, 'open fit jobs to act on')),
      el('div', { class: 'stat' }, el('b', {}, String(f.applied)), el('span', {}, 'applications sent')),
      el('div', { class: 'stat' }, el('b', {}, String(f.interview)), el('span', {}, 'reached interview')),
      el('div', { class: 'stat' }, el('b', {}, '$' + d.month_cost.toFixed(2)), el('span', {}, 'AI spend this month' + (d.cost_per_fit !== null ? ` · $${d.cost_per_fit.toFixed(2)} per fit job` : '')))),
    el('div', { class: 'card', style: 'margin-bottom:16px' }, el('h2', {}, 'Worth knowing now'), el('p', {}, 'Worked out from the numbers on this page.'),
      todo.length ? el('ul', { class: 'todo' }, todo.map((t) => el('li', {}, t))) : el('span', { class: 'muted' }, 'Nothing needs attention yet. Collect some jobs first.')),
    depthCards(d),
    el('div', { class: 'grid2' },
      card('From collected to applied', 'How many posts survive each step.',
        hbar('Posts collected', f.collected, f.collected),
        hbar('Real job openings', f.jobs, f.collected, `${f.jobs} · ${pct(f.jobs, f.collected)}`),
        hbar('Fit your rules', f.fit, f.collected, `${f.fit} · ${pct(f.fit, f.jobs)} of jobs`),
        hbar('Applied', f.applied, f.collected, `${f.applied} · ${pct(f.applied, f.fit)} of fit`),
        hbar('Interview', f.interview, f.collected, `${f.interview} · ${pct(f.interview, f.applied)} of applied`),
        hbar('Offer', f.offer, f.collected)),
      card('Last 14 days', 'Posts collected each day, and how many of them fit.',
        el('div', { class: 'cols' }, dayKeys.map((k) => { const v = d.days[k]; return el('div', { class: 'col', title: `${k}: ${v.collected} collected, ${v.fit} fit` },
          el('div', { class: 'b', style: `height:${Math.round((v.collected / dayMax) * 100)}%` }, el('i', { style: `height:${v.collected ? Math.round((v.fit / v.collected) * 100) : 0}%` })), el('span', {}, k.slice(8))); })),
        el('div', { class: 'legend' }, el('span', {}, el('i', { style: 'background:#d1d5db' }), 'Collected'), el('span', {}, el('i', { style: 'background:#111827' }), 'Fit')))),
    el('div', { class: 'card', style: 'margin-bottom:16px' }, el('h2', {}, 'Sources compared'), el('p', {}, 'Which source is worth your time. Fit rate is fit jobs out of real job openings.'),
      el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Source', 'Collected', 'Real jobs', 'Fit', 'Fit rate', 'Applied'].map((h) => el('th', {}, h))),
        srcRows.map(([k, v]) => el('tr', {}, el('td', { class: 'name' }, SOURCES[k] || k), el('td', {}, String(v.collected)), el('td', {}, String(v.jobs)), el('td', {}, String(v.fit)), el('td', {}, pct(v.fit, v.jobs)), el('td', {}, String(v.applied))))))),
    ...(d.last_web && d.last_web.log ? [el('div', { class: 'card', style: 'margin-bottom:16px' }, el('h2', {}, 'Last web search'),
      el('p', {}, `${new Date(d.last_web.at * 1000).toLocaleString()} · found ${d.last_web.log.found} openings, kept ${d.last_web.log.added}` + (webDrops(d.last_web.log) ? `; ${webDrops(d.last_web.log)}` : '') + `. Plus ${d.last_web.careers} from company career boards. Model: ${d.last_web.log.model}.` + (d.last_web.log.note ? ' ' + d.last_web.log.note : '')),
      d.last_web.log.items.length ? el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Opening', 'Company', 'Posted', 'Result'].map((h) => el('th', {}, h))),
        d.last_web.log.items.map((i) => el('tr', {}, el('td', { class: 'name' }, i.title || '(no title)'), el('td', {}, i.company), el('td', {}, i.posted), el('td', {}, WEB_RESULT[i.result] || i.result))))) : el('span', { class: 'muted' }, 'The search reported no openings.'))] : []),
    el('div', { class: 'grid2' },
      card('Why jobs are rejected', 'Counts of posts the rules turned down.', Object.entries(d.reject).sort((a, b) => b[1] - a[1]).map(([k, v]) => hbar(k, v, rejMax, String(v), k === 'Not a job opening'))),
      card('Applications by resume', 'What happened to the applications sent with each resume. Set the resume on a job after you apply if it differs from the recommended one.',
        el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Resume', 'Sent', 'Interview', 'Offer', 'Rejected', 'No reply yet'].map((h) => el('th', {}, h))),
          [...dp.resumes.filter((r) => r.applied).map((r) => [r.name, r.applied]), ...(dp.applied_other.sent ? [['Not recorded', dp.applied_other]] : [])]
            .map(([n, a]) => el('tr', {}, el('td', { class: 'name' }, n), el('td', {}, String(a.sent)), el('td', {}, String(a.interview)), el('td', {}, String(a.offer)), el('td', {}, String(a.rejected)), el('td', {}, String(a.waiting)))))),
        !dp.resumes.some((r) => r.applied) && !dp.applied_other.sent ? el('p', { class: 'muted small', style: 'margin-top:10px' }, 'No applications marked yet.') : null,
        d.median_score !== null ? el('p', { class: 'muted small', style: 'margin-top:12px' }, `Median score of your fit jobs: ${d.median_score}%.`) : null)),
    el('div', { class: 'grid2' },
      card('Open fit jobs', `What is on your list right now. ${d.hidden_old} past the age limit (${d.max_age_days} days, ${d.max_age_days_web} for company pages) are hidden.`,
        hbar('Best fit', d.open.best_fit, Math.max(1, openFit)), hbar('Close fit', d.open.close_fit, Math.max(1, openFit)), hbar('Maybe fit', d.open.maybe_fit, Math.max(1, openFit)),
        el('p', { class: 'muted small', style: 'margin:10px 0 4px' }, 'How you would apply'),
        hbar('Apply link or form', d.apply.link, applyMax, null, true), hbar('Email', d.apply.email, applyMax, null, true), hbar('LinkedIn message', d.apply.dm, applyMax, null, true), hbar('Unclear', d.apply.unclear, applyMax, null, true)),
      card('Companies with the most open fit jobs', 'Where several roles fit, one good application can go further.',
        Object.keys(d.companies).length ? Object.entries(d.companies).map(([k, v]) => hbar(k, v, coMax)) : el('span', { class: 'muted' }, 'No open fit jobs yet.'))),
    el('div', { class: 'grid2' },
      card('Target companies', `${d.targets.checked} of ${d.targets.total} checked.`,
        hbar('Hire your kind of role here', d.targets.hires, Math.max(1, d.targets.total)), hbar('Had an opening', d.targets.with_jobs, Math.max(1, d.targets.total)),
        hbar('Rated safe', d.targets.chance.safe, Math.max(1, d.targets.total), null, true), hbar('Rated match', d.targets.chance.match, Math.max(1, d.targets.total), null, true), hbar('Rated reach', d.targets.chance.reach, Math.max(1, d.targets.total), null, true)),
      card('AI spend this month', d.cap_usd === null ? 'No monthly cap on this account.' : `Cap $${d.cap_usd.toFixed(0)}.`,
        d.usage.length ? d.usage.map((u) => hbar(KINDS[u.kind] || u.kind, u.cost, useMax, `$${u.cost.toFixed(2)} · ${u.calls} calls`)) : el('span', { class: 'muted' }, 'No AI use yet this month.'))));
}

// ---------- Admin ----------
async function renderAdmin() {
  const root = $('v-admin');
  root.textContent = 'Loading…';
  const d = await api('admin.php');
  const msg = el('div', { class: 'muted small', style: 'margin-top:10px' });
  const act = async (data) => { try { const r = await api('admin.php', data); if (r.join_path) msg.textContent = 'Send this link: ' + location.origin + location.pathname.replace(/\/[^/]*$/, '/') + r.join_path; else renderAdmin(); } catch (e) { msg.textContent = e.message; } };
  const uName = el('input', { type: 'text', placeholder: 'username', style: 'max-width:160px' }), fName = el('input', { type: 'text', placeholder: 'Full name', style: 'max-width:200px' }), cap = el('input', { type: 'number', value: 25, min: 0, max: 200, style: 'max-width:90px', 'aria-label': 'Monthly cap in USD' });
  root.textContent = '';
  root.append(pageHead('People and usage', 'Invite people, set their monthly AI limit and see what the AI is costing.'),
    el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Person', 'Status', 'Jobs', 'AI this month', 'Monthly cap', ''].map((h) => el('th', {}, h))),
      d.users.map((u) => el('tr', {},
        el('td', { class: 'name' }, u.name || u.username, el('small', {}, u.username + (u.is_admin ? ' · admin' : ''))), el('td', {}, el('span', { class: 'pill ' + (u.status === 'active' ? 'yes' : u.status === 'disabled' ? 'no' : 'unclear') }, u.status)), el('td', {}, String(u.jobs)),
        el('td', {}, '$' + u.month_cost.toFixed(2)), el('td', {}, u.cap_usd === null ? 'No cap' : '$' + u.cap_usd),
        el('td', {}, u.is_admin ? null : [
          el('button', { onclick: () => { const v = prompt('Monthly cap in USD', u.cap_usd ?? 25); if (v !== null) act({ action: 'cap', id: u.id, cap_usd: v }); } }, 'Change cap'),
          el('button', { onclick: () => act({ action: u.status === 'disabled' ? 'enable' : 'disable', id: u.id }) }, u.status === 'disabled' ? 'Enable' : 'Disable'),
          el('button', { onclick: () => act({ action: 'reinvite', id: u.id }) }, 'New invite link')]))))),
    el('div', { class: 'panel', style: 'border-top:0' }, el('h2', {}, 'Invite someone'), el('p', {}, 'They choose their own password from the link, then add their resume.'),
      el('div', { class: 'actions' }, uName, fName, el('span', { class: 'muted' }, 'Cap $'), cap, el('button', { class: 'dark', onclick: () => act({ action: 'invite', username: uName.value, name: fName.value, cap_usd: cap.value }) }, 'Create invite link')),
      msg),
    el('div', { class: 'panel' }, el('h2', {}, 'AI usage this month'), el('p', {}, 'Model: ' + d.model),
      el('div', { class: 'tablebox' }, el('table', {}, el('tr', {}, ['Task', 'Calls', 'Cost'].map((h) => el('th', {}, h))), d.usage_by_kind.map((k) => el('tr', {}, el('td', {}, { depth: 'Depth checks', score: 'Matching jobs', draft: 'Writing drafts', lookup: 'Company lookups', websearch: 'Web job search', watchlist: 'Company suggestions', tailor: 'Resume points', extract: 'Reading resumes', profile: 'Building profiles', targets: 'Building company lists', jobsearch: 'Web search for openings' }[k.kind] || k.kind), el('td', {}, String(k.calls)), el('td', {}, '$' + k.cost.toFixed(2)))))),
      d.last_ai_error ? el('p', { class: 'err', style: 'margin-top:10px' }, 'Last AI error: ' + d.last_ai_error) : null));
}

// ---------- Routing ----------
function route() {
  const v = ['settings', 'admin', 'targets', 'insights'].includes(location.hash.slice(1)) ? location.hash.slice(1) : 'jobs';
  for (const name of ['jobs', 'targets', 'insights', 'settings', 'admin']) $('v-' + name).hidden = name !== v;
  document.querySelectorAll('#views a').forEach((a) => a.classList.toggle('on', a.getAttribute('href') === '#' + v));
  if (v === 'settings') renderSettings().catch((e) => { $('v-settings').textContent = e.message; });
  else if (v === 'admin') renderAdmin().catch((e) => { $('v-admin').textContent = e.message; });
  else if (v === 'insights') renderInsights().catch((e) => { $('v-insights').textContent = e.message; });
  else if (v === 'targets') renderTargets().catch((e) => { $('v-targets').textContent = e.message; });
  else load().catch((e) => { $('msg').textContent = e.message; });
}

if ($('list')) {
  $('dlgRedo').addEventListener('click', writeDraft);
  $('dlgCopy').addEventListener('click', async () => { try { await navigator.clipboard.writeText($('dlgBody').value); toast('Copied'); } catch { $('dlgMsg').textContent = 'Could not copy.'; } });
  $('dlgClose').addEventListener('click', async () => { await saveDraft().catch(() => {}); $('dlg').close(); cur = null; render(); });
  $('dlgGo').addEventListener('click', () => go().catch((e) => { $('dlgMsg').textContent = e.message; }));
  $('btnFind').addEventListener('click', () => searchWeb().catch((e) => toast(e.message)));
  $('btnTargets').addEventListener('click', () => checkAllTargets().catch((e) => toast(e.message)));
  $('fTag').addEventListener('input', () => { if (['not_fit', 'all'].includes($('fTag').value) && !loadedAll) load().catch(() => {}); else render(); });
  for (const id of ['q', 'fStatus', 'fSource']) $(id).addEventListener('input', render);
  if (!TABS.some(([id]) => id === tab)) tab = 'all';
  // Show any run already going (after a refresh, or started in another tab) and keep it moving.
  syncRuns().then(() => { if (runs.targets) driveTargets(); });
  setInterval(drawRuns, 1000);
  setInterval(async () => {
    if (document.hidden || (!runs.web && !runs.targets)) return;
    const had = !!runs.web;
    await syncRuns();
    if (had && !runs.web && !webMine) { toast('Web search finished'); load().catch(() => {}); }
    if (runs.targets && !driving) driveTargets();
  }, 6000);
  window.addEventListener('hashchange', route);
  route();
  // Arriving from setup with "Find my first jobs": start the web search once, and drop the marker so a refresh does not repeat it.
  const arrived = new URLSearchParams(location.search);
  if (arrived.has('first') || arrived.has('ready')) {
    history.replaceState(null, '', location.pathname + '#jobs');
    if (arrived.has('first')) searchWeb().catch((e) => toast(e.message));
  }
  api('me.php').then((m) => {
    $('usage').textContent = '$' + m.month_cost.toFixed(2) + (m.cap_usd === null ? ' spent' : ' of $' + m.cap_usd.toFixed(0));
    $('navTargets').textContent = String(m.targets.total);
  }).catch(() => {});
  // Refresh quietly, but never while someone is typing or has a job open.
  setInterval(() => {
    const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes((document.activeElement || {}).tagName);
    if (!$('v-jobs').hidden && !scoring && !document.hidden && !$('dlg').open && !openId && !typing) load().catch(() => {});
  }, 60000);
}
