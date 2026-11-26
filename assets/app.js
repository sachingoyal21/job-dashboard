const $ = (id) => document.getElementById(id);
const TABS = [
  ['mail', 'Mail apply'],
  ['dm', 'LinkedIn DM'],
  ['link', 'Apply link / form'],
  ['other', 'Unclear how to apply'],
  ['unscored', 'Not scored yet']
];
const TAGS = { best_fit: 'Best fit', close_fit: 'Close fit', maybe_fit: 'Maybe fit', not_fit: 'Not a fit' };
const TAG_ORDER = { best_fit: 0, close_fit: 1, maybe_fit: 2, not_fit: 3 };
const STATUSES = {
  new: 'New', to_apply: 'To apply', applied: 'Applied', followed_up: 'Followed up',
  interview: 'Interview', offer: 'Offer', rejected: 'Rejected', skipped: 'Skipped'
};
const OPEN = ['new', 'to_apply'];
let jobs = [];
let aiReady = false;
let tab = localStorage.getItem('tab') || 'mail';

function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (v !== null && v !== undefined) e.setAttribute(k, v);
  }
  for (const k of kids) if (k !== null && k !== undefined && k !== '') e.append(k);
  return e;
}
const safeUrl = (u) => (typeof u === 'string' && /^https?:\/\//i.test(u) ? u : '');
const link = (u, text) => (safeUrl(u) ? el('a', { class: 'btn', href: safeUrl(u), target: '_blank', rel: 'noopener noreferrer' }, text) : null);

async function api(path, data) {
  const res = await fetch('api/' + path, data
    ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) }
    : {});
  if (res.status === 401) { location.reload(); throw new Error('Logged out'); }
  const out = await res.json().catch(() => ({ error: 'Server error ' + res.status }));
  if (!res.ok) throw new Error(out.error || 'Server error ' + res.status);
  return out;
}

function tabsOf(j) {
  if (j.ai_done !== 1) return ['unscored'];
  const t = [];
  if (j.apply_methods.includes('email')) t.push('mail');
  if (j.apply_methods.includes('dm')) t.push('dm');
  if (j.apply_methods.includes('link')) t.push('link');
  return t.length ? t : ['other'];
}

function passes(j, ignoreTab) {
  if (!ignoreTab && !tabsOf(j).includes(tab)) return false;
  if (j.ai_done === 1) {
    const ft = $('fTag').value;
    if (ft === 'fit' && !['best_fit', 'close_fit', 'maybe_fit'].includes(j.tag)) return false;
    if (ft !== 'fit' && ft !== 'all' && j.tag !== ft) return false;
  }
  const fs = $('fStatus').value;
  if (fs === 'open' && !OPEN.includes(j.status)) return false;
  if (fs === 'applied' && (OPEN.includes(j.status) || j.status === 'skipped')) return false;
  if (fs === 'skipped' && j.status !== 'skipped') return false;
  const q = $('q').value.trim().toLowerCase();
  if (q) {
    const hay = [j.role, j.company, j.author, j.headline, j.post_text, j.location_text, j.notes, j.apply_email].join(' ').toLowerCase();
    if (!hay.includes(q)) return false;
  }
  return true;
}

function expLabel(j) {
  if (j.exp_min === null && j.exp_max === null) return 'Experience not stated';
  if (j.exp_max === null) return `${j.exp_min}+ yrs`;
  return `${j.exp_min ?? 0}–${j.exp_max} yrs`;
}

async function setStatus(j, status) {
  await api('update.php', { id: j.post_id, status });
  j.status = status;
  render();
}

function card(j) {
  const scored = j.ai_done === 1;
  const top = el('div', { class: 'top' },
    el('span', { class: 'tag ' + (scored ? j.tag : 'none') }, scored ? (TAGS[j.tag] || j.tag) : (j.ai_done === -1 ? 'AI could not read' : 'Waiting for AI')),
    el('span', { class: 'role' }, scored ? (j.role || 'Role not stated') : (j.author || 'Post')),
    scored && j.company ? el('span', {}, '· ' + j.company) : null,
    scored && j.domain_match ? el('span', { class: 'star', title: 'In your domain' }, '★ your domain') : null
  );
  const c = el('div', { class: 'card' }, top);
  if (scored) {
    c.append(el('div', { class: 'facts' },
      el('span', { class: 'chip' }, expLabel(j)),
      el('span', { class: 'chip' }, j.location_text || 'Location not stated'),
      j.work_mode && j.work_mode !== 'unknown' ? el('span', { class: 'chip' }, j.work_mode) : null,
      ...j.reasons.map((r) => el('span', { class: 'chip' }, r))
    ));
    if (j.summary) c.append(el('div', { class: 'summary' }, j.summary));
  }
  c.append(el('div', { class: 'by' },
    `Posted by ${j.author || 'unknown'}${j.posted_ago ? ' · ' + j.posted_ago : ''} · collected ${(j.captured_at || '').slice(0, 10)}` +
    (j.apply_email ? ` · ${j.apply_email}` : '')));
  c.append(el('details', { class: 'full' }, el('summary', {}, 'Read full post'), el('pre', {}, j.post_text || '')));

  const a = el('div', { class: 'actions' });
  if (tab === 'mail') a.append(el('button', { class: 'primary', onclick: () => openDraft(j, 'email') }, j.draft_body ? 'Open email draft' : 'Draft email'));
  if (tab === 'dm') a.append(el('button', { class: 'primary', onclick: () => openDraft(j, 'dm') }, j.dm_body ? 'Open DM draft' : 'Draft DM'));
  if (tab === 'link') {
    const l = link(j.apply_link, 'Open apply link');
    if (l) { l.classList.add('primary'); l.style.cssText = 'background:#0a66c2;border-color:#0a66c2;color:#fff'; a.append(l); }
  }
  const post = link(j.url, 'Open post');
  if (post) a.append(post);
  const sel = el('select', { onchange: (e) => setStatus(j, e.target.value) },
    ...Object.entries(STATUSES).map(([v, t]) => el('option', v === j.status ? { value: v, selected: '' } : { value: v }, t)));
  a.append(sel);
  if (OPEN.includes(j.status)) {
    a.append(el('button', { onclick: () => setStatus(j, 'applied') }, 'Mark applied'));
    a.append(el('button', { onclick: () => setStatus(j, 'skipped') }, 'Skip'));
  }
  a.append(el('input', {
    class: 'notes', type: 'text', placeholder: 'Notes', value: j.notes || '',
    onchange: async (e) => { j.notes = e.target.value; await api('update.php', { id: j.post_id, notes: j.notes }); }
  }));
  c.append(a);
  return c;
}

function render() {
  const nav = $('tabs');
  nav.textContent = '';
  for (const [id, label] of TABS) {
    const n = jobs.filter((j) => tabsOf(j).includes(id) && passes(j, true)).length;
    if ((id === 'other' || id === 'unscored') && n === 0 && tab !== id) continue;
    nav.append(el('button', { class: id === tab ? 'on' : '', onclick: () => { tab = id; localStorage.setItem('tab', id); render(); } },
      label, el('span', { class: 'count' }, String(n))));
  }
  const rows = jobs.filter((j) => passes(j)).sort((x, y) =>
    (TAG_ORDER[x.tag] ?? 9) - (TAG_ORDER[y.tag] ?? 9) ||
    (y.domain_match || 0) - (x.domain_match || 0) ||
    String(y.captured_at).localeCompare(String(x.captured_at)));
  const list = $('list');
  list.textContent = '';
  if (!rows.length) list.append(el('div', { class: 'empty' }, jobs.length ? 'Nothing here with these filters.' : 'No job posts yet. Run the extension on your LinkedIn feed.'));
  for (const j of rows.slice(0, 300)) list.append(card(j));

  const scored = jobs.filter((j) => j.ai_done === 1);
  const waiting = jobs.filter((j) => j.ai_done === 0).length;
  const count = (t) => scored.filter((j) => j.tag === t).length;
  $('stats').textContent = `${scored.length} jobs · ${count('best_fit')} best · ${count('close_fit')} close · ${count('maybe_fit')} maybe` + (waiting ? ` · ${waiting} waiting for AI` : '');
  const failed = jobs.filter((j) => j.ai_done === -1).length;
  $('btnScore').disabled = !waiting && !failed;
  $('btnScore').textContent = waiting ? `Score ${waiting} new posts` : failed ? `Retry ${failed} unread posts` : 'All posts scored';
}

async function load() {
  const d = await api('jobs.php');
  jobs = d.jobs;
  aiReady = d.ai_ready;
  render();
}

async function scoreAll() {
  $('btnScore').disabled = true;
  try {
    if (jobs.some((j) => j.ai_done === -1)) { await api('score.php', { retry: true }); await load(); }
    for (let i = 0; i < 60; i++) {
      const before = jobs.filter((j) => j.ai_done === 0).length;
      if (!before) break;
      $('msg').textContent = `AI is reading posts… ${before} left`;
      const r = await api('score.php', {});
      await load();
      if (r.error) throw new Error(r.error);
      if (!r.scored) break;
      if (!r.scored && !r.remaining) break;
    }
    $('msg').textContent = 'Scoring finished.';
  } catch (e) {
    $('msg').textContent = 'Scoring stopped: ' + e.message;
  }
  render();
}

// ---------- Draft dialog ----------
let cur = null;
async function writeDraft() {
  const { job, type } = cur;
  $('dlgMsg').textContent = 'Writing…';
  $('dlgRedo').disabled = true;
  try {
    const d = await api('draft.php', { id: job.post_id, type });
    if (type === 'dm') job.dm_body = d.body;
    else { job.draft_subject = d.subject; job.draft_body = d.body; }
    $('dlgSubject').value = d.subject || '';
    $('dlgBody').value = d.body;
    $('dlgMsg').textContent = 'Check it and edit anything before sending.';
  } catch (e) {
    $('dlgMsg').textContent = e.message;
  }
  $('dlgRedo').disabled = false;
}

function openDraft(job, type) {
  cur = { job, type, sent: false };
  const email = type === 'email';
  $('dlgTitle').textContent = (email ? 'Email for ' : 'LinkedIn message for ') + (job.role || 'this role');
  $('dlgTo').textContent = email ? 'To: ' + (job.apply_email || 'no email found') : 'To: ' + (job.author || 'the poster');
  $('dlgSubject').style.display = email ? '' : 'none';
  $('dlgSubject').value = job.draft_subject || '';
  $('dlgBody').value = (email ? job.draft_body : job.dm_body) || '';
  $('dlgGo').textContent = email ? 'Open in Gmail' : 'Copy and open profile';
  $('dlgMsg').textContent = '';
  $('dlg').showModal();
  if (!$('dlgBody').value) writeDraft();
}

async function saveDraft() {
  if (!cur) return;
  const { job, type } = cur;
  const body = $('dlgBody').value;
  if (type === 'dm') {
    if (body === (job.dm_body || '')) return;
    job.dm_body = body;
    await api('update.php', { id: job.post_id, dm_body: body });
  } else {
    const subject = $('dlgSubject').value;
    if (body === (job.draft_body || '') && subject === (job.draft_subject || '')) return;
    job.draft_body = body;
    job.draft_subject = subject;
    await api('update.php', { id: job.post_id, draft_subject: subject, draft_body: body });
  }
}

async function go() {
  const { job, type } = cur;
  if (cur.sent) {
    await setStatus(job, 'applied');
    $('dlg').close();
    return;
  }
  await saveDraft();
  if (type === 'email') {
    const u = 'https://mail.google.com/mail/?view=cm&fs=1&to=' + encodeURIComponent(job.apply_email || '') +
      '&su=' + encodeURIComponent($('dlgSubject').value) + '&body=' + encodeURIComponent($('dlgBody').value);
    window.open(u, '_blank', 'noopener');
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

if ($('list')) {
  $('dlgRedo').addEventListener('click', writeDraft);
  $('dlgCopy').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText($('dlgBody').value); $('dlgMsg').textContent = 'Copied.'; } catch { $('dlgMsg').textContent = 'Could not copy.'; }
  });
  $('dlgClose').addEventListener('click', async () => { await saveDraft().catch(() => {}); $('dlg').close(); render(); });
  $('dlgGo').addEventListener('click', () => go().catch((e) => { $('dlgMsg').textContent = e.message; }));
  $('btnScore').addEventListener('click', scoreAll);
  $('btnRefresh').addEventListener('click', () => load());
  for (const id of ['q', 'fTag', 'fStatus']) $(id).addEventListener('input', render);
  if (!TABS.some(([id]) => id === tab)) tab = 'mail';
  load().catch((e) => { $('msg').textContent = e.message; });
}
