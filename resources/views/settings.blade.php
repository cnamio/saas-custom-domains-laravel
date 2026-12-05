<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Acme Sites: custom domain settings</title>
  <style>
    :root { color-scheme: light dark; --fg: #14161a; --muted: #5b6270; --bg: #f6f7f9; --card: #fff; --line: #dde1e7; --accent: #2156f0; }
    @media (prefers-color-scheme: dark) { :root { --fg: #eef0f3; --muted: #a0a7b4; --bg: #111317; --card: #1a1d23; --line: #2c313a; } }
    * { box-sizing: border-box; }
    body { margin: 0; font: 16px/1.5 system-ui, sans-serif; color: var(--fg); background: var(--bg); }
    main { max-width: 720px; margin: 0 auto; padding: 32px 16px; }
    .eyebrow { color: var(--muted); margin: 0; font-size: 14px; }
    h1 { margin: 4px 0 8px; }
    .lead, .hint { color: var(--muted); }
    .hint { font-size: 14px; }
    .card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 20px; margin: 16px 0; }
    .banner { border: 1px dashed var(--accent); border-radius: 10px; padding: 12px 16px; font-size: 14px; }
    label { font-weight: 600; display: block; margin-bottom: 6px; }
    .row { display: flex; gap: 8px; flex-wrap: wrap; }
    input { flex: 1 1 240px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: transparent; color: inherit; }
    button { padding: 10px 16px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; font: inherit; cursor: pointer; }
    button:disabled { opacity: .6; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 8px 4px; border-bottom: 1px solid var(--line); }
    .badge { padding: 2px 8px; border-radius: 99px; font-size: 13px; }
    .badge.pending { background: #fff3cd; color: #6b4e00; }
    .badge.active { background: #d8f5e1; color: #0d5a26; }
    .badge.failed { background: #fde2e1; color: #8a1c17; }
    .error { color: #c0261d; }
  </style>
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <script src="https://connect.cnamio.com/sdk/v1.js"></script>
</head>
<body>
<main>
  <p class="eyebrow">Acme Sites · Settings</p>
  <h1>Custom domain</h1>
  <p class="lead">Signed in as <strong>{{ $customer['name'] }}</strong>. Serve your site at your own domain, such as <code>shop.yourbrand.com</code>.</p>

  @if ($mode === 'sandbox')
  <p class="banner"><strong>Sandbox mode.</strong> No Cnamio account is configured, so this runs on Cnamio's sandbox: nothing real is read or
    written. Any domain connects; <code>conflict.example.com</code> has a record in the way; <code>pending.example.com</code> never propagates.</p>
  @endif

  <form id="connect-form" class="card">
    <label for="domain">Your domain</label>
    <div class="row">
      <input id="domain" name="domain" placeholder="shop.yourbrand.com" autocomplete="off" required>
      <button type="submit" id="connect-button">Connect domain</button>
    </div>
    <p class="hint">Use a subdomain (shop.yourbrand.com): DNS does not allow a CNAME at the bare domain.</p>
    <p class="error" id="message" role="alert" hidden></p>
  </form>

  <section class="card">
    <h2>Your domains</h2>
    <p class="hint" id="empty">No domain yet.</p>
    <table id="domains" hidden><thead><tr><th>Domain</th><th>Status</th></tr></thead><tbody></tbody></table>
    <p class="hint">HTTPS for a connected domain is issued by your hosting, not by Cnamio.</p>
  </section>
</main>
<script>
  const CSRF = { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content };
  const LABEL = { pending: 'Waiting for DNS', active: 'Connected', failed: 'Not connected (expired)' };
  let opened = null, timer = null;

  function show(message) { const el = document.getElementById('message'); el.textContent = message || ''; el.hidden = !message; }

  async function refresh() {
    const r = await fetch('/api/domains', { headers: { Accept: 'application/json' } });
    if (!r.ok) return;
    const { domains } = await r.json();
    const body = document.querySelector('#domains tbody');
    body.replaceChildren(...domains.map(d => {
      const tr = document.createElement('tr');
      const name = document.createElement('td'); name.innerHTML = '<code></code>'; name.firstChild.textContent = d.domain;
      const status = document.createElement('td'); const badge = document.createElement('span');
      badge.className = 'badge ' + d.status; badge.textContent = LABEL[d.status] || d.status; status.append(badge);
      if (d.health && d.health !== 'healthy') status.append(' · records ' + d.health);
      tr.append(name, status); return tr;
    }));
    document.getElementById('domains').hidden = domains.length === 0;
    document.getElementById('empty').hidden = domains.length > 0;
    // Poll while something is waiting for DNS.
    clearTimeout(timer);
    if (domains.some(d => d.status === 'pending' && d.jobId)) timer = setTimeout(refresh, 5000);
  }

  document.getElementById('connect-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = document.getElementById('connect-button');
    button.disabled = true; show('');
    try {
      const r = await fetch('/api/cnamio/session', {
        method: 'POST', headers: { 'Content-Type': 'application/json', ...CSRF },
        body: JSON.stringify({ domain: document.getElementById('domain').value }),
      });
      const session = await r.json();
      if (!r.ok) return show(session.message || 'Custom domains are unavailable right now.');
      if (!window.cnamio) return show('The Cnamio connect window did not load. Check your network or Content-Security-Policy.');
      opened = session.prefilledDomain;
      const { mode, ...config } = session; // token, applicationId, dnsRecords, prefilledDomain, userId
      window.cnamio.connectDomain({ ...config, applicationName: 'Acme Sites', locale: 'en' });
      refresh();
    } finally { button.disabled = false; }
  });

  // The connect window reports here. Automatic: the records were written. Manual: the customer says they added them.
  // Either way DNS is not confirmed yet: only Cnamio's domain.added (webhook or status) means "connected".
  window.addEventListener('onCnamioSuccess', async (e) => {
    const detail = e.detail || {};
    if (!detail.jobId) return;
    await fetch('/api/domains/job', {
      method: 'POST', headers: { 'Content-Type': 'application/json', ...CSRF },
      body: JSON.stringify({ domain: detail.domain || opened, jobId: detail.jobId }),
    });
    refresh();
  });
  window.addEventListener('onCnamioClose', refresh);
  refresh();
</script>
</body>
</html>
