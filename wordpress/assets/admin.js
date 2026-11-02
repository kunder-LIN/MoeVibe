(() => {
  const updateCommands = () => {
    const input = document.getElementById('mv-cli-login');
    const client = document.getElementById('mv-cli-client');
    const purpose = document.getElementById('mv-cli-purpose');
    if (!input || !client || !purpose) return;
    const commands = JSON.parse(client.selectedOptions[0].dataset.commands);
    input.value = purpose.value ? commands.profiles[purpose.value] : commands.login;
    for (const key of ['status', 'plugins', 'access', 'mcp']) {
      const field = document.getElementById('mv-cli-' + key); if (field) field.value = commands[key];
    }
    input.closest('.mv-endpoint').querySelector('[role="status"]').textContent = '已更新登入指令，請複製後執行。';
  };
  document.getElementById('mv-cli-purpose')?.addEventListener('change', updateCommands);
  document.getElementById('mv-cli-client')?.addEventListener('change', updateCommands);
  document.querySelector('[data-collapse="connections"]')?.addEventListener('click', () => {
    document.querySelectorAll('details[data-connection]').forEach(details => { details.open = false; });
  });
  const revealHash = () => {
    const target = document.getElementById(location.hash.slice(1));
    if (target?.matches('details[data-connection]')) { target.open = true; target.scrollIntoView({ block: 'start' }); }
  };
  revealHash(); window.addEventListener('hashchange', revealHash);
  document.querySelectorAll('details[data-connection]').forEach(details => {
    const dirty = event => {
      details.querySelector('.mv-dirty').hidden = false; details.dataset.dirty = '1';
      const form = event?.target?.closest('form'); if (form) form.dataset.dirty = '1';
    };
    details.addEventListener('input', dirty); details.addEventListener('change', dirty);
    details.addEventListener('click', event => { if (event.target.closest('[data-profile],[data-preset],[data-source-targets]')) dirty(event); });
  });
  window.addEventListener('beforeunload', event => {
    if (document.querySelector('[data-connection] form[data-dirty]:not([data-submitted])')) { event.preventDefault(); event.returnValue = ''; }
  });
  document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
      const input = document.getElementById(button.dataset.copy);
      const status = button.closest('.mv-endpoint').querySelector('[role="status"]');
      try {
        await navigator.clipboard.writeText(input.value);
        status.textContent = button.dataset.copyMessage || '已複製連線網址';
      } catch {
        input.focus(); input.select();
        status.textContent = '請按 Ctrl+C 或 Command+C 複製';
      }
    });
  });
  document.querySelectorAll('[data-preset]').forEach((button) => {
    button.addEventListener('click', () => {
      const field = button.closest('.mv-scopes');
      field.querySelectorAll('input[type="checkbox"]:not(:disabled)').forEach((input) => {
        input.checked = input.value === 'read' || button.dataset.preset === 'all' || (button.dataset.preset === 'inventory' && input.dataset.readonly === '1');
      });
      field.querySelector('[data-selection-status]').textContent = '已選取 ' + field.querySelectorAll('input:checked:not(:disabled)').length + ' 項；儲存後依授權狀態生效。';
      field.querySelector('input[name="profile"]').value = 'custom';
      field.querySelectorAll('[data-profile]').forEach(b => { b.classList.remove('is-selected'); b.setAttribute('aria-pressed', 'false'); });
      field.dispatchEvent(new Event('moevibe-selection'));
    });
  });
  document.querySelectorAll('.mv-scopes').forEach(field => {
    const inputs = [...field.querySelectorAll('input[name="scopes[]"]')];
    const profile = field.querySelector('input[name="profile"]');
    const sourceInput = field.querySelector('input[name="limits[source_targets]"]');
    const sourceSummary = field.querySelector('[data-code-scope-summary]');
    const prepareNewProfile = () => {
      if (['developer','full-access'].includes(profile.value) && field.dataset.newConnection === 'true' && sourceInput && !sourceInput.value) {
        sourceInput.value = field.querySelector('[data-source-targets]')?.dataset.sourceTargets || '';
      }
    };
    const update = () => {
      if (sourceSummary) {
        sourceSummary.hidden = !['developer','full-access'].includes(profile.value);
        const count = (sourceInput?.value || '').split(',').filter(s => s.trim()).length;
        sourceSummary.textContent = count ? '開發範圍：目前選取 ' + count + ' 個套件；可在自訂設定調整。部署的 PHP 會在 WordPress 執行。' : '可建立新的程式工作區；編修現有套件前，請在自訂設定選擇開發範圍。';
      }
      field.querySelector('[data-selection-status]').textContent = '已選取 ' + inputs.filter(i => i.checked && !i.disabled).length + ' 種權限；以本次同意與資料範圍為準。';
      const sensitive = inputs.filter(i => i.checked && ['content:read:private', 'users:personal', 'code:deploy', 'theme-draft:publish', 'plugins:update:custom', 'bridge:update', 'site:admin'].includes(i.value)).map(i => ({ 'content:read:private': '私人內容', 'users:personal': '指定個人資料', 'code:deploy': 'PHP／JS 程式部署', 'theme-draft:publish': '佈景部署', 'plugins:update:custom': '本機 ZIP 程式更新', 'bridge:update': 'MoeVibe 連線與授權程式更新', 'site:admin': '完整原生後台（不受 MCP 資料範圍與逐筆核准限制）' })[i.value]);
      field.querySelector('[data-sensitive-summary]').textContent = sensitive.length ? '這組用途包含：' + sensitive.join('、') + '。請核對資料範圍；部署後的 PHP 具有 WordPress 執行環境的權限。' : '這組用途未開放私人內容、個資讀取或程式部署。';
      const expanded = field.closest('form').querySelector('[data-expanded-consent]');
      if (expanded && field.dataset.requested) {
        const requested = JSON.parse(field.dataset.requested), selected = inputs.filter(i => i.checked && !i.disabled).map(i => i.value);
        const needed = selected.some(scope => !requested.includes(scope)), signature = selected.join(' '), check = expanded.querySelector('input');
        if (expanded.dataset.selection !== signature) check.checked = false;
        expanded.dataset.selection = signature; expanded.hidden = !needed; check.required = needed;
      }
    };
    field.querySelectorAll('[data-profile]').forEach(button => button.addEventListener('click', () => {
      const scopes = JSON.parse(button.dataset.scopes); inputs.forEach(i => { i.checked = !i.disabled && scopes.includes(i.value); });
      profile.value = button.dataset.profile;
      prepareNewProfile();
      field.querySelectorAll('[data-profile]').forEach(b => { const active = b === button; b.classList.toggle('is-selected', active); b.setAttribute('aria-pressed', String(active)); });
      update();
    }));
    inputs.forEach(i => i.addEventListener('change', () => {
      profile.value = 'custom';
      field.querySelectorAll('[data-profile]').forEach(b => { b.classList.remove('is-selected'); b.setAttribute('aria-pressed','false'); });
      update();
    }));
    sourceInput?.addEventListener('input', update);
    field.addEventListener('moevibe-selection', update);
    field.closest('form').querySelector('[data-consent-target]')?.addEventListener('change', event => {
      const config = JSON.parse(event.target.selectedOptions[0].dataset.config);
      field.dataset.newConnection = event.target.value === '' ? 'true' : 'false';
      inputs.forEach(i => { i.checked = !i.disabled && config.scopes.includes(i.value); }); profile.value = config.profile.id || 'custom';
      field.querySelectorAll('[data-profile]').forEach(b => { const selected = b.dataset.profile === profile.value; b.classList.toggle('is-selected', selected); b.setAttribute('aria-pressed', String(selected)); });
      field.querySelectorAll('.mv-data-range input').forEach(input => { const key = input.name.match(/^limits\[(.+)\]$/)?.[1]; if (key) input.value = (config.limits[key] || []).join(','); });
      field.closest('form').querySelectorAll('input[name="mode"]').forEach(input => { input.checked = input.value === config.mode; }); prepareNewProfile();update();
      const autonomous = field.closest('form').querySelector('[data-autonomous-consent]');
      if (autonomous) { autonomous.dataset.existing = String(config.mode === 'autonomous'); autonomous.querySelector('input').checked = false; }
    });
    field.querySelector('[data-source-targets]')?.addEventListener('click', event => { sourceInput.value = event.currentTarget.dataset.sourceTargets; update(); });
    field.querySelector('[data-named-preset]')?.addEventListener('change', event => {
      const option = event.target.selectedOptions[0]; if (!option?.dataset.presetValue) return;
      const preset = JSON.parse(option.dataset.presetValue); inputs.forEach(i => { i.checked = !i.disabled && preset.scopes.includes(i.value); });
      profile.value = preset.profile?.id || 'custom';
      Object.entries(preset.limits || {}).forEach(([key, value]) => { const input = [...field.querySelectorAll('.mv-data-range input')].find(i => i.name === 'limits[' + key + ']'); if (input) input.value = value.join(','); });
      field.querySelectorAll('[data-profile]').forEach(b => { const active = b.dataset.profile === profile.value; b.classList.toggle('is-selected', active); b.setAttribute('aria-pressed', String(active)); });
      const mode = [...field.closest('form').querySelectorAll('input[name="mode"]')].find(i => i.value === preset.mode); if (mode) mode.checked = true;
      if (mode) mode.dispatchEvent(new Event('change'));
      update();
    });
    prepareNewProfile();update();
  });
  document.querySelectorAll('.mv-form').forEach((form) => {
    const consent = form.querySelector('[data-autonomous-consent]');
    if (consent) {
      const refresh = () => {
        const needed = form.querySelector('input[name="mode"]:checked')?.value === 'autonomous' && consent.dataset.existing !== 'true';
        consent.hidden = !needed; const input = consent.querySelector('input'); input.required = needed;
        if (!needed) input.checked = false;
      };
      form.querySelectorAll('input[name="mode"]').forEach(input => input.addEventListener('change', refresh));
      form.querySelector('[data-consent-target]')?.addEventListener('change', refresh);
      refresh();
    }
    form.addEventListener('submit', (event) => {
      if (form.dataset.submitted) { event.preventDefault(); return; }
      form.dataset.submitted = '1';
      // Keep the clicked button enabled: its decision field must be submitted.
      form.setAttribute('aria-busy', 'true');
    });
  });
  document.querySelectorAll('.mv-preview-progress').forEach(card => {
    const label = card.querySelector('.mv-preview-state');
    const names = { submitting: '提交中', queued: '排隊中', running: '執行中', passed: '通過', failed: '失敗', cancelled: '已取消', interrupted: '已中斷', unknown: '結果待確認' };
    const active = ['submitting', 'queued', 'running'];
    let state = label.textContent;
    const poll = async () => {
      label.textContent = names[state] || state;
      if (!active.includes(state) || typeof ajaxurl !== 'string') return;
      try {
        const response = await fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'moevibe_preview_progress', _ajax_nonce: card.dataset.nonce, preview_id: card.dataset.preview }) });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error();
        state = result.data.status; label.textContent = (names[state] || state) + ' · ' + result.data.elapsed_seconds + ' 秒';
        if (active.includes(state)) setTimeout(poll, 5000);
      } catch { label.textContent = '連線中斷；可按查詢進度確認原工作'; }
    };
    setTimeout(poll, 1500);
  });
})();
