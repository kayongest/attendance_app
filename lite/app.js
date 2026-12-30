/**
 * RE_LOCATE Lite — Frontend Controller & Gemini Operations Copilot
 */
(function () {
  'use strict';

  const state = {
    csrfToken: (document.querySelector('meta[name="csrf-token"]') || {}).content || '',
    user: null,
    db: { online: false, name: 'attendance_app', error: null },
    gemini: { configured: false, default_model: 'gemini-helium', models: [] },
    telemetry: null,
    activeTab: 'onsite',
    filterQuery: '',
    interactionId: '',
    isSendingGemini: false,
  };

  const $ = (id) => document.getElementById(id);

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function applyCsrf(token) {
    if (token && typeof token === 'string') {
      state.csrfToken = token;
      const meta = document.querySelector('meta[name="csrf-token"]');
      if (meta) meta.setAttribute('content', token);
    }
  }

  async function apiGet(action) {
    const res = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
    const data = await res.json().catch(() => ({ ok: false, error: `HTTP ${res.status}` }));
    if (data && data.csrf_token) applyCsrf(data.csrf_token);
    return { status: res.status, data };
  }

  async function apiPost(action, payload) {
    const res = await fetch('api.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': state.csrfToken,
      },
      body: JSON.stringify(Object.assign({ action }, payload || {})),
    });
    const data = await res.json().catch(() => ({ ok: false, error: `HTTP ${res.status}` }));
    if (data && data.csrf_token) applyCsrf(data.csrf_token);
    return { status: res.status, data };
  }

  /* ------------------------------------------------------------------------
     Theme Handling (Synced with Full App `ability_theme`)
     ------------------------------------------------------------------------ */
  function toggleTheme() {
    const cur = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    const next = cur === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    try {
      localStorage.setItem('ability_theme', next);
      document.cookie = `ability_theme=${next}; path=/; max-age=31536000; SameSite=Lax`;
    } catch (e) {}
  }

  /* ------------------------------------------------------------------------
     Safe Markdown Renderer for Gemini Copilot Output
     ------------------------------------------------------------------------ */
  function formatInlineMd(escapedLine) {
    return escapedLine
      .replace(/`([^`]+)`/g, '<code>$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/\*([^*]+)\*/g, '<em>$1</em>');
  }

  function renderMarkdown(rawText) {
    const lines = escapeHtml(rawText || '').replace(/\r\n/g, '\n').split('\n');
    const html = [];
    let inUl = false;
    let inOl = false;
    let inTable = false;
    let tableHeaderDone = false;

    const closeLists = () => {
      if (inUl) { html.push('</ul>'); inUl = false; }
      if (inOl) { html.push('</ol>'); inOl = false; }
    };
    const closeTable = () => {
      if (inTable) { html.push('</tbody></table>'); inTable = false; tableHeaderDone = false; }
    };

    for (let i = 0; i < lines.length; i++) {
      const line = lines[i];
      const trimmed = line.trim();

      if (trimmed === '') {
        closeLists();
        closeTable();
        continue;
      }

      // Markdown table row
      if (trimmed.startsWith('|') && trimmed.endsWith('|')) {
        closeLists();
        const cells = trimmed.slice(1, -1).split('|').map((c) => c.trim());
        const isSeparator = cells.every((c) => /^:?-{2,}:?$/.test(c));
        if (isSeparator) {
          continue;
        }
        if (!inTable) {
          inTable = true;
          tableHeaderDone = false;
          html.push('<table><thead><tr>' + cells.map((c) => `<th>${formatInlineMd(c)}</th>`).join('') + '</tr></thead><tbody>');
          tableHeaderDone = true;
        } else {
          html.push('<tr>' + cells.map((c) => `<td>${formatInlineMd(c)}</td>`).join('') + '</tr>');
        }
        continue;
      } else {
        closeTable();
      }

      // Headings
      const hMatch = trimmed.match(/^(#{1,4})\s+(.*)$/);
      if (hMatch) {
        closeLists();
        const tag = hMatch[1].length <= 2 ? 'h3' : 'h4';
        html.push(`<${tag}>${formatInlineMd(hMatch[2])}</${tag}>`);
        continue;
      }

      // Unordered list
      const ulMatch = trimmed.match(/^[-*•]\s+(.*)$/);
      if (ulMatch) {
        if (inOl) { html.push('</ol>'); inOl = false; }
        if (!inUl) { html.push('<ul>'); inUl = true; }
        html.push(`<li>${formatInlineMd(ulMatch[1])}</li>`);
        continue;
      }

      // Ordered list
      const olMatch = trimmed.match(/^\d+\.\s+(.*)$/);
      if (olMatch) {
        if (inUl) { html.push('</ul>'); inUl = false; }
        if (!inOl) { html.push('<ol>'); inOl = true; }
        html.push(`<li>${formatInlineMd(olMatch[1])}</li>`);
        continue;
      }

      closeLists();
      html.push(`<p>${formatInlineMd(trimmed)}</p>`);
    }

    closeLists();
    closeTable();
    return html.join('');
  }

  /* ------------------------------------------------------------------------
     Render Status, Telemetry & Tables
     ------------------------------------------------------------------------ */
  function renderStatusBar() {
    const dbDot = $('db-status-dot');
    const dbText = $('db-status-text');
    const globalBanner = $('global-db-banner');

    if (state.db.online) {
      dbDot.className = 'dot online';
      dbText.textContent = `DB: ${state.db.name}`;
      globalBanner.classList.add('is-hidden');
    } else {
      dbDot.className = 'dot offline';
      dbText.textContent = 'DB Offline';
      globalBanner.textContent = state.db.error || 'MySQL database is offline. Start XAMPP MySQL and click Refresh.';
      globalBanner.classList.remove('is-hidden');
    }

    const gDot = $('gemini-status-dot');
    const gText = $('gemini-status-text');
    const setupNotice = $('gemini-setup-notice');
    if (state.gemini.configured) {
      gDot.className = 'dot online';
      gText.textContent = `Gemini · ${state.gemini.default_model}`;
      setupNotice.classList.add('is-hidden');
    } else {
      gDot.className = 'dot warn';
      gText.textContent = 'Gemini Key Missing';
      setupNotice.classList.remove('is-hidden');
    }

    const modelSelect = $('gemini-model-select');
    if (modelSelect && state.gemini.models.length && modelSelect.options.length === 0) {
      state.gemini.models.forEach((m) => {
        const opt = document.createElement('option');
        opt.value = m.id;
        opt.textContent = m.label;
        if (m.id === state.gemini.default_model) opt.selected = true;
        modelSelect.appendChild(opt);
      });
    }

    if (state.user) {
      $('user-chip-name').textContent = state.user.full_name || state.user.username;
      $('user-chip-meta').textContent = `${state.user.role} · ${state.user.clearance_code}`;
    }
  }

  function populateCheckpoints(t) {
    const sel = $('scan-checkpoint');
    if (!sel || !t) return;
    const prevVal = sel.value;
    const options = [];
    (t.events || []).forEach((ev) => {
      options.push({
        value: `event_venue|${ev.id}|${ev.title}`,
        label: `Event · ${ev.title}`,
      });
    });
    (t.warehouses || []).forEach((wh) => {
      options.push({
        value: `stock_warehouse|${wh.id}|${wh.name}`,
        label: `Warehouse · ${wh.name}`,
      });
    });
    if (options.length === 0) {
      options.push({ value: 'event_venue|1|Main Venue Gate', label: 'Event Venue · Main Gate' });
    }
    sel.innerHTML = options
      .map((o) => `<option value="${escapeHtml(o.value)}">${escapeHtml(o.label)}</option>`)
      .join('');
    if (prevVal && options.some((o) => o.value === prevVal)) {
      sel.value = prevVal;
    }
  }

  function matchesFilter(text) {
    const q = state.filterQuery.trim().toLowerCase();
    if (!q) return true;
    return String(text || '').toLowerCase().includes(q);
  }

  function renderTelemetry() {
    const t = state.telemetry;
    if (!t) return;

    const k = t.kpis || {};
    $('kpi-onsite').textContent = String(k.onsite_now ?? 0);
    $('kpi-staff-total').textContent = `of ${k.total_active_staff ?? 0} active staff`;
    $('kpi-checkins').textContent = String(k.today_checkins ?? 0);
    $('kpi-late').textContent = `${k.today_late ?? 0} late · ${k.today_checkouts ?? 0} check-outs`;
    $('kpi-denied-today').textContent = String(k.today_denied ?? 0);
    $('kpi-denied-7d').textContent = `${k.denied_7d ?? 0} in last 7 days`;
    $('kpi-events').textContent = String(k.active_events ?? 0);
    const totalPending = (k.pending_leave_requests || 0) + (k.pending_shift_requests || 0);
    $('kpi-requests').textContent = `${totalPending} pending requests`;

    const alertCard = $('kpi-denied-today').closest('.kpi-card');
    if (alertCard) {
      alertCard.classList.toggle('has-alerts', (k.today_denied || 0) > 0 || (k.denied_7d || 0) > 0);
    }

    $('telemetry-updated-at').textContent = `Updated ${t.generated_at ? t.generated_at.slice(11, 19) : 'now'}`;
    populateCheckpoints(t);

    // Tab counts
    const onsite = (t.onsite_crew || []).filter((r) => matchesFilter(`${r.name} ${r.badge_code} ${r.department} ${r.checkpoint_name}`));
    const logs = (t.recent_logs || []).filter((r) => matchesFilter(`${r.name} ${r.badge_code} ${r.checkpoint_name} ${r.access_status} ${r.denial_reason}`));
    const events = (t.events || []).filter((e) => matchesFilter(`${e.title} ${e.location} ${e.dispatch_status} ${e.project_manager} ${e.tech_lead}`));
    const risk = (t.workforce_risk || []).filter((r) => matchesFilter(`${r.name} ${r.department} ${r.risk_level}`));

    $('tab-count-onsite').textContent = String(onsite.length);
    $('tab-count-logs').textContent = String(logs.length);
    $('tab-count-events').textContent = String(events.length);
    $('tab-count-risk').textContent = String(risk.length);

    // 1. On-Site Crew
    $('tbody-onsite').innerHTML = onsite.length
      ? onsite.map((r) => `
          <tr>
            <td>
              <div class="cell-primary">${escapeHtml(r.name)}</div>
              <div class="cell-sub">${escapeHtml(r.badge_code)}</div>
            </td>
            <td>
              <div>${escapeHtml(r.department)}</div>
              <div class="cell-sub">${escapeHtml(r.clearance)}</div>
            </td>
            <td>${escapeHtml(r.checkpoint_name)}</td>
            <td>
              <div>${escapeHtml((r.checked_in_at || '').slice(11, 16) || '—')}</div>
              <div class="cell-sub">${r.punctuality === 'late' ? '<span class="tag tag-warn">Late</span>' : '<span class="tag tag-success">On Time</span>'}</div>
            </td>
          </tr>
        `).join('')
      : `<tr><td colspan="4" class="empty-cell">No crew currently checked in today.</td></tr>`;

    // 2. Recent Gate Logs
    $('tbody-logs').innerHTML = logs.length
      ? logs.map((r) => {
          const isDenied = r.access_status === 'denied';
          const statusTag = isDenied
            ? `<span class="tag tag-danger">Denied</span>`
            : r.scan_action === 'check_out'
              ? `<span class="tag tag-neutral">Check-Out</span>`
              : `<span class="tag tag-success">Check-In</span>`;
          return `
            <tr>
              <td>
                <div class="cell-primary">${escapeHtml(r.name)}</div>
                <div class="cell-sub">${escapeHtml(r.badge_code)}</div>
              </td>
              <td>
                ${statusTag}
                ${r.denial_reason ? `<div class="cell-sub">${escapeHtml(r.denial_reason)}</div>` : ''}
              </td>
              <td>${escapeHtml(r.checkpoint_name)}</td>
              <td>${escapeHtml((r.scanned_at || '').slice(5, 16))}</td>
            </tr>
          `;
        }).join('')
      : `<tr><td colspan="4" class="empty-cell">No recent gate scans recorded.</td></tr>`;

    // 3. Events & Requests
    $('list-events').innerHTML = events.length
      ? events.map((ev) => `
          <div class="mini-item">
            <div class="mini-item-top">
              <span class="mini-item-title">${escapeHtml(ev.title)}</span>
              <span class="tag tag-neutral">${escapeHtml(ev.dispatch_status.replace(/_/g, ' '))}</span>
            </div>
            <div class="mini-item-meta">${escapeHtml(ev.location)} · ${escapeHtml(ev.date || 'TBD')} · Call ${escapeHtml(ev.call_time)}</div>
            <div class="mini-item-meta">PM: ${escapeHtml(ev.project_manager || '—')} · Tech Lead: ${escapeHtml(ev.tech_lead || '—')}</div>
          </div>
        `).join('')
      : `<div class="mini-item"><div class="mini-item-meta">No active events found.</div></div>`;

    const leaveReqs = (t.pending_requests && t.pending_requests.leave) || [];
    const shiftReqs = (t.pending_requests && t.pending_requests.shift_relief) || [];
    const reqItems = [];
    leaveReqs.forEach((lr) => {
      reqItems.push(`
        <div class="mini-item">
          <div class="mini-item-top">
            <span class="mini-item-title">${escapeHtml(lr.name)} · ${escapeHtml(lr.leave_type)}</span>
            <span class="tag tag-warn">Leave</span>
          </div>
          <div class="mini-item-meta">${escapeHtml(lr.start_date)} to ${escapeHtml(lr.end_date)} (${escapeHtml(lr.days)}d) · ${escapeHtml(lr.department)}</div>
        </div>
      `);
    });
    shiftReqs.forEach((sr) => {
      reqItems.push(`
        <div class="mini-item">
          <div class="mini-item-top">
            <span class="mini-item-title">${escapeHtml(sr.checkpoint_name)}</span>
            <span class="tag tag-ai">Relief</span>
          </div>
          <div class="mini-item-meta">${escapeHtml(sr.requester)} &rarr; ${escapeHtml(sr.replacement)} (${escapeHtml(sr.reason_type)})</div>
        </div>
      `);
    });
    $('list-requests').innerHTML = reqItems.length
      ? reqItems.join('')
      : `<div class="mini-item"><div class="mini-item-meta">No pending leave or shift-relief requests.</div></div>`;

    // 4. Overtime & Fatigue
    $('tbody-risk').innerHTML = risk.length
      ? risk.map((r) => {
          const badge = r.risk_level === 'high'
            ? '<span class="tag tag-danger">High Risk</span>'
            : r.risk_level === 'watch'
              ? '<span class="tag tag-warn">Watch</span>'
              : '<span class="tag tag-success">Normal</span>';
          return `
            <tr>
              <td>
                <div class="cell-primary">${escapeHtml(r.name)}</div>
                <div class="cell-sub">${escapeHtml(r.department)}</div>
              </td>
              <td>${escapeHtml(r.active_days_14d)} days</td>
              <td>${escapeHtml(r.worked_hours_14d)}h · <strong>${escapeHtml(r.overtime_hours_14d)}h OT</strong></td>
              <td>${badge}</td>
            </tr>
          `;
        }).join('')
      : `<tr><td colspan="4" class="empty-cell">No 14-day attendance rollup data yet.</td></tr>`;
  }

  /* ------------------------------------------------------------------------
     Gemini Copilot Chat
     ------------------------------------------------------------------------ */
  function appendMessage(role, content, metaInfo) {
    const container = $('copilot-messages');
    const div = document.createElement('div');
    div.className = `msg msg-${role}`;

    const label = role === 'user' ? 'You' : role === 'error' ? 'Error' : `Gemini · ${(metaInfo && metaInfo.model) || state.gemini.default_model}`;
    const tokensText = metaInfo && metaInfo.usage && metaInfo.usage.total_tokens
      ? `${metaInfo.usage.total_tokens} tok`
      : (metaInfo && metaInfo.time) || '';

    const metaDiv = document.createElement('div');
    metaDiv.className = 'msg-meta';
    metaDiv.innerHTML = `<span>${escapeHtml(label)}</span>`;

    const actionsSpan = document.createElement('span');
    actionsSpan.className = 'msg-meta-actions';
    if (tokensText) {
      const tokEl = document.createElement('span');
      tokEl.textContent = tokensText;
      actionsSpan.appendChild(tokEl);
    }
    if (role === 'assistant') {
      const copyBtn = document.createElement('button');
      copyBtn.type = 'button';
      copyBtn.className = 'copy-btn';
      copyBtn.textContent = 'Copy';
      copyBtn.addEventListener('click', () => {
        navigator.clipboard.writeText(content || '').then(() => {
          copyBtn.textContent = 'Copied!';
          setTimeout(() => { copyBtn.textContent = 'Copy'; }, 1500);
        }).catch(() => {});
      });
      actionsSpan.appendChild(copyBtn);
    }
    metaDiv.appendChild(actionsSpan);
    div.appendChild(metaDiv);

    const bodyDiv = document.createElement('div');
    bodyDiv.className = 'msg-body';
    if (role === 'assistant') {
      bodyDiv.innerHTML = renderMarkdown(content);
    } else {
      bodyDiv.innerHTML = `<p>${escapeHtml(content).replace(/\n/g, '<br>')}</p>`;
    }
    div.appendChild(bodyDiv);

    container.appendChild(div);
    container.scrollTop = container.scrollHeight;
    return div;
  }

  function setCopilotBusy(busy) {
    state.isSendingGemini = busy;
    $('copilot-send-btn').disabled = busy;
    $('copilot-send-btn').textContent = busy ? 'Thinking...' : 'Send →';
    document.querySelectorAll('.preset-chip').forEach((b) => { b.disabled = busy; });
  }

  async function sendGeminiPrompt(message, preset, displayLabel) {
    if (state.isSendingGemini) return;
    const text = (message || '').trim();
    if (!text && !preset) return;

    appendMessage('user', displayLabel || text, { time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) });

    const container = $('copilot-messages');
    const thinkingEl = document.createElement('div');
    thinkingEl.className = 'msg msg-assistant';
    thinkingEl.innerHTML = `<div class="msg-meta"><span>Gemini Copilot</span><span>Live telemetry grounded</span></div><div class="thinking-dots">Analyzing live attendance_app data...</div>`;
    container.appendChild(thinkingEl);
    container.scrollTop = container.scrollHeight;

    setCopilotBusy(true);
    const model = ($('gemini-model-select') && $('gemini-model-select').value) || state.gemini.default_model;

    try {
      const { data } = await apiPost('gemini_chat', {
        message: text,
        preset: preset || '',
        model,
        previous_interaction_id: state.interactionId,
      });
      thinkingEl.remove();

      if (!data.ok) {
        appendMessage('error', data.error || 'Gemini request failed.');
      } else {
        if (data.interaction_id) {
          state.interactionId = data.interaction_id;
          $('copilot-session-meta').textContent = `Stateful thread active (${data.interaction_id.slice(0, 14)}…) · Enter to send`;
        }
        appendMessage('assistant', data.reply || '', {
          model: data.model || model,
          usage: data.usage || {},
        });
      }
    } catch (err) {
      thinkingEl.remove();
      appendMessage('error', `Network error: ${err.message || err}`);
    } finally {
      setCopilotBusy(false);
    }
  }

  function resetChatThread() {
    state.interactionId = '';
    $('copilot-session-meta').textContent = 'New stateful thread · Enter to send, Shift+Enter for newline';
    $('copilot-messages').innerHTML = `
      <div class="msg msg-assistant">
        <div class="msg-meta"><span>Gemini Copilot</span><span>New Thread</span></div>
        <div class="msg-body"><p>Started a fresh conversation thread grounded in your latest live telemetry. Ask a question or choose a quick briefing chip above.</p></div>
      </div>
    `;
  }

  /* ------------------------------------------------------------------------
     Bootstrap, Auth & Quick Scan
     ------------------------------------------------------------------------ */
  async function loadBootstrap() {
    try {
      const { data } = await apiGet('bootstrap');
      if (!data || !data.ok) return;
      state.db = data.db || state.db;
      state.gemini = data.gemini || state.gemini;
      state.user = data.user || null;
      state.telemetry = data.telemetry || null;

      if (data.authenticated) {
        $('lite-login-screen').classList.add('is-hidden');
        $('lite-app-shell').classList.remove('is-hidden');
        renderStatusBar();
        renderTelemetry();
      } else {
        $('lite-app-shell').classList.add('is-hidden');
        $('lite-login-screen').classList.remove('is-hidden');
        const warn = $('login-db-warning');
        if (!state.db.online && state.db.error) {
          warn.textContent = state.db.error;
          warn.classList.remove('is-hidden');
        } else {
          warn.classList.add('is-hidden');
        }
      }
    } catch (err) {
      console.error('Bootstrap error:', err);
    }
  }

  async function handleLogin(e) {
    e.preventDefault();
    const errEl = $('login-error');
    const btn = $('login-submit-btn');
    errEl.classList.add('is-hidden');
    btn.disabled = true;
    btn.textContent = 'Signing in...';

    try {
      const { data } = await apiPost('login', {
        identifier: $('login-identifier').value.trim(),
        password: $('login-password').value,
      });
      if (!data.ok) {
        errEl.textContent = data.error || 'Sign-in failed.';
        errEl.classList.remove('is-hidden');
      } else {
        $('login-password').value = '';
        await loadBootstrap();
      }
    } catch (err) {
      errEl.textContent = 'Network error during sign-in.';
      errEl.classList.remove('is-hidden');
    } finally {
      btn.disabled = false;
      btn.textContent = 'Sign In to RE_LOCATE Lite';
    }
  }

  async function handleLogout() {
    await apiPost('logout', {});
    state.user = null;
    state.telemetry = null;
    resetChatThread();
    await loadBootstrap();
  }

  async function handleQuickScan(e) {
    e.preventDefault();
    const badgeInput = $('scan-badge-input');
    const badgeCode = badgeInput.value.trim();
    if (!badgeCode) return;

    const [checkpointType, checkpointId, checkpointName] = ($('scan-checkpoint').value || 'event_venue|1|Main Venue Gate').split('|');
    const banner = $('scan-result-banner');
    const btn = $('scan-submit-btn');

    btn.disabled = true;
    btn.textContent = 'Scanning...';
    banner.classList.add('is-hidden');

    try {
      const { data } = await apiPost('quick_scan', {
        badge_code: badgeCode,
        checkpoint_type: checkpointType,
        checkpoint_id: checkpointId,
        checkpoint_name: checkpointName,
      });

      if (!data.ok) {
        banner.className = 'banner banner-danger';
        banner.textContent = data.error || 'Scan failed.';
      } else {
        const s = data.scan;
        if (s.access_status === 'denied') {
          banner.className = 'banner banner-danger';
          banner.textContent = `DENIED — ${s.name} (${s.badge_code}) at ${s.checkpoint_name}: ${s.denial_reason || 'Restricted'}`;
        } else {
          const actionLabel = s.action === 'check_out' ? 'CHECKED OUT' : 'CHECKED IN';
          banner.className = 'banner banner-success';
          banner.textContent = `${actionLabel} — ${s.name} (${s.badge_code}) at ${s.checkpoint_name}`;
        }
        badgeInput.value = '';
        if (data.telemetry) {
          state.telemetry = data.telemetry;
          renderTelemetry();
        }
      }
      banner.classList.remove('is-hidden');
    } catch (err) {
      banner.className = 'banner banner-danger';
      banner.textContent = `Scan error: ${err.message || err}`;
      banner.classList.remove('is-hidden');
    } finally {
      btn.disabled = false;
      btn.textContent = 'Record Scan';
    }
  }

  /* ------------------------------------------------------------------------
     Event Listeners
     ------------------------------------------------------------------------ */
  function bindEvents() {
    $('lite-login-form').addEventListener('submit', handleLogin);
    $('btn-logout').addEventListener('click', handleLogout);
    $('btn-theme-toggle').addEventListener('click', toggleTheme);
    $('btn-refresh').addEventListener('click', () => loadBootstrap());
    $('quick-scan-form').addEventListener('submit', handleQuickScan);
    $('btn-new-chat').addEventListener('click', resetChatThread);

    document.querySelectorAll('.tab-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        const tab = btn.getAttribute('data-tab');
        state.activeTab = tab;
        document.querySelectorAll('.tab-btn').forEach((b) => b.classList.toggle('active', b === btn));
        document.querySelectorAll('.tab-pane').forEach((p) => p.classList.toggle('active', p.id === `pane-${tab}`));
      });
    });

    $('ops-filter-input').addEventListener('input', (e) => {
      state.filterQuery = e.target.value || '';
      renderTelemetry();
    });

    document.querySelectorAll('.preset-chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        const preset = btn.getAttribute('data-preset');
        sendGeminiPrompt('', preset, btn.textContent.trim());
      });
    });

    $('copilot-form').addEventListener('submit', (e) => {
      e.preventDefault();
      const input = $('copilot-input');
      const text = input.value.trim();
      if (!text) return;
      input.value = '';
      sendGeminiPrompt(text, '', text);
    });

    $('copilot-input').addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        $('copilot-form').dispatchEvent(new Event('submit', { cancelable: true }));
      }
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    bindEvents();
    loadBootstrap();
  });
})();
