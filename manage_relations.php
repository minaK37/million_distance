<?php declare(strict_types=1); ?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Relation Manager</title>
  <link rel="stylesheet" href="styles.css">
  <style>
    .tab-bar {
      display: flex;
      gap: 4px;
      margin-bottom: 12px;
    }
    .tab-btn {
      background: #fff;
      color: #1f75a5;
      border: 1px solid #c7d2de;
      border-bottom: none;
      border-radius: 8px 8px 0 0;
      padding: 6px 18px;
    }
    .tab-btn.active {
      background: #1f75a5;
      color: #fff;
      border-color: #1f75a5;
    }
    .tab-panel {
      border-top: 2px solid #1f75a5;
      padding-top: 14px;
    }
    .json-editor {
      width: 100%;
      height: 480px;
      font-family: "Consolas", "Menlo", monospace;
      font-size: 13px;
      resize: vertical;
      border-radius: 8px;
      border: 1px solid #c7d2de;
      padding: 8px;
    }
    .json-actions {
      display: flex;
      gap: 8px;
      margin-top: 8px;
    }
  </style>
</head>
<body>
  <div class="manage-wrap">
    <section class="panel">
      <div class="toolbar">
        <h1>関係データ管理</h1>
        <a class="button-link" href="index.php">マップへ戻る</a>
      </div>

      <div class="manage-grid">
        <div>
          <div class="tab-bar">
            <button type="button" class="tab-btn active" data-tab="form">フォーム入力</button>
            <button type="button" class="tab-btn" data-tab="json">JSON編集</button>
          </div>

          <div id="tab-form" class="tab-panel">
            <h2>ユーザー追加 (localStorage)</h2>
            <form id="addRelationForm" class="form-stack">
              <label>Members (comma separated ID)
                <input id="membersInput" placeholder="1,2,3" required>
              </label>
              <label>Value
                <input id="valueInput" type="number" min="0.01" max="100" step="0.01" value="1" required>
              </label>
              <label>Tag
                <input id="tagInput" maxlength="32" placeholder="ユニット" required>
              </label>
              <label>Description
                <input id="descInput" type="text" maxlength="400" placeholder="説明文">
              </label>
              <button type="submit">追加</button>
              <p class="small" id="saveResult"></p>
            </form>

            <h2>ローカル保存データ削除</h2>
            <form id="deleteRelationForm" class="form-stack">
              <label>description選択
                <select id="deleteSelect" size="8"></select>
              </label>
              <button type="submit" class="danger">選択データを削除</button>
              <p class="small" id="deleteResult"></p>
            </form>
          </div>

          <div id="tab-json" class="tab-panel" hidden>
            <h2>JSON 直接編集</h2>
            <p class="small">localStorageの内容をJSONで編集できます。保存ボタンで上書きされます。</p>
            <textarea id="jsonEditor" class="json-editor" spellcheck="false"></textarea>
            <div class="json-actions">
              <button type="button" id="jsonSaveBtn">保存</button>
              <button type="button" class="secondary" id="jsonReloadBtn">再読込</button>
            </div>
            <p class="small" id="jsonResult"></p>
          </div>
        </div>

        <div>
          <h2>キャラクター一覧</h2>
          <p class="small">Members入力欄にフォーカス中にIDをクリックすると、入力欄へ追加されます。</p>
          <div id="charList" class="char-list"></div>
        </div>
      </div>
    </section>
  </div>

  <script>
    const LOCAL_RELATIONS_KEY = 'million_distance_user_relations_v1';

    const charList      = document.getElementById('charList');
    const membersInput  = document.getElementById('membersInput');
    const addForm       = document.getElementById('addRelationForm');
    const deleteForm    = document.getElementById('deleteRelationForm');
    const deleteSelect  = document.getElementById('deleteSelect');
    const saveResult    = document.getElementById('saveResult');
    const deleteResult  = document.getElementById('deleteResult');
    const jsonEditor    = document.getElementById('jsonEditor');
    const jsonSaveBtn   = document.getElementById('jsonSaveBtn');
    const jsonReloadBtn = document.getElementById('jsonReloadBtn');
    const jsonResult    = document.getElementById('jsonResult');

    let characters  = [];
    let activeTab   = 'form'; // 'form' | 'json'

    // ── タブ切り替え ──────────────────────────────────────
    document.querySelectorAll('.tab-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        activeTab = btn.dataset.tab;
        document.querySelectorAll('.tab-btn').forEach((b) => b.classList.toggle('active', b === btn));
        document.getElementById('tab-form').hidden = (activeTab !== 'form');
        document.getElementById('tab-json').hidden = (activeTab !== 'json');
        if (activeTab === 'json') {
          loadJsonEditor();
        }
      });
    });

    // ── 共通ユーティリティ ────────────────────────────────
    function idSort(a, b) {
      return Number(a.id) - Number(b.id);
    }

    function loadLocalRelations() {
      try {
        const raw = localStorage.getItem(LOCAL_RELATIONS_KEY);
        if (!raw) return [];
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : [];
      } catch {
        return [];
      }
    }

    function saveLocalRelations(rows) {
      localStorage.setItem(LOCAL_RELATIONS_KEY, JSON.stringify(rows));
    }

    function validateTag(tag) {
      return tag.length >= 1 && tag.length <= 32;
    }

    function uniqueMembersFromInput(raw) {
      return Array.from(new Set(raw.split(',').map((s) => s.trim()).filter(Boolean)));
    }

    // ── キャラクター一覧 ──────────────────────────────────
    async function fetchCharacters() {
      const res = await fetch('api.php?action=characters', { cache: 'no-store' });
      if (!res.ok) throw new Error(`characters API ${res.status}`);
      const data = await res.json();
      return Array.isArray(data.characters) ? data.characters : [];
    }

    function renderCharacterList() {
      charList.innerHTML = '';
      characters.slice().sort(idSort).forEach((c) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'char-btn';
        btn.textContent = `ID:${c.id} ${c.nameSimple}`;
        btn.addEventListener('mousedown', (ev) => {
          ev.preventDefault();
        });
        btn.addEventListener('click', () => {
          // JSONタブがアクティブな場合は何もしない
          if (activeTab !== 'form') return;
          if (document.activeElement !== membersInput) return;
          const current = uniqueMembersFromInput(membersInput.value);
          current.push(String(c.id));
          membersInput.value = Array.from(new Set(current)).join(',');
        });
        charList.appendChild(btn);
      });
    }

    function renderDeleteOptions() {
      const rows = loadLocalRelations();
      deleteSelect.innerHTML = '';
      rows.forEach((row) => {
        const opt = document.createElement('option');
        opt.value = row.relation_id || '';
        const desc = row.description && row.description.trim() !== '' ? row.description : '(descriptionなし)';
        const members = Array.isArray(row.members) ? row.members.join(',') : '';
        opt.textContent = `${desc} / tag=${row.tag || '-'} / members=[${members}] / value=${row.value}`;
        deleteSelect.appendChild(opt);
      });
    }

    // ── JSON編集タブ ──────────────────────────────────────
    function loadJsonEditor() {
      const rows = loadLocalRelations();
      jsonEditor.value = JSON.stringify(rows, null, 2);
      jsonResult.textContent = '';
    }

    jsonReloadBtn.addEventListener('click', () => {
      loadJsonEditor();
      jsonResult.textContent = '再読込しました。';
    });

    jsonSaveBtn.addEventListener('click', () => {
      jsonResult.textContent = '';
      let parsed;
      try {
        parsed = JSON.parse(jsonEditor.value);
      } catch (e) {
        jsonResult.textContent = `JSONの形式が正しくありません: ${e.message}`;
        return;
      }
      if (!Array.isArray(parsed)) {
        jsonResult.textContent = 'JSONはルートが配列である必要があります。';
        return;
      }
      saveLocalRelations(parsed);
      renderDeleteOptions();
      jsonResult.textContent = `保存しました（${parsed.length} 件）。`;
    });

    // ── フォーム: 追加 ────────────────────────────────────
    addForm.addEventListener('submit', (ev) => {
      ev.preventDefault();
      saveResult.textContent = '';

      const members     = uniqueMembersFromInput(membersInput.value);
      const value       = Number(document.getElementById('valueInput').value);
      const tag         = document.getElementById('tagInput').value.trim();
      const description = document.getElementById('descInput').value.trim();

      if (members.length < 2 || members.length > 10) {
        saveResult.textContent = 'members は 2〜10 件で指定してください。';
        return;
      }

      const validIds = new Set(characters.map((c) => String(c.id)));
      for (const id of members) {
        if (!validIds.has(String(id))) {
          saveResult.textContent = `存在しないIDです: ${id}`;
          return;
        }
      }

      if (!Number.isFinite(value) || value <= 0 || value > 100) {
        saveResult.textContent = 'value は 0 より大きく 100 以下で指定してください。';
        return;
      }

      if (!validateTag(tag)) {
        saveResult.textContent = 'tag は 1〜32 文字で指定してください。';
        return;
      }

      if (description.length > 400) {
        saveResult.textContent = 'description は 400 文字以内にしてください。';
        return;
      }

      const rows = loadLocalRelations();
      rows.push({
        relation_id: `local_${Date.now()}_${Math.floor(Math.random() * 100000)}`,
        members,
        value,
        description,
        tag,
        source: 'local',
        createdAt: new Date().toISOString()
      });
      saveLocalRelations(rows);

      saveResult.textContent = 'localStorage に保存しました。';
      membersInput.value = '';
      document.getElementById('valueInput').value = '1';
      document.getElementById('tagInput').value = '';
      document.getElementById('descInput').value = '';
      renderDeleteOptions();
    });

    // ── フォーム: 削除 ────────────────────────────────────
    deleteForm.addEventListener('submit', (ev) => {
      ev.preventDefault();
      deleteResult.textContent = '';

      const relationId = deleteSelect.value;
      if (!relationId) {
        deleteResult.textContent = '削除対象を選択してください。';
        return;
      }

      const rows = loadLocalRelations();
      const next = rows.filter((row) => String(row.relation_id) !== String(relationId));

      if (next.length === rows.length) {
        deleteResult.textContent = '対象データが見つかりません。';
        return;
      }

      saveLocalRelations(next);
      deleteResult.textContent = 'localStorage から削除しました。';
      renderDeleteOptions();
    });

    // ── 初期化 ────────────────────────────────────────────
    async function init() {
      try {
        characters = await fetchCharacters();
        renderCharacterList();
        renderDeleteOptions();
      } catch (e) {
        saveResult.textContent = `初期化失敗: ${e.message}`;
      }
    }

    init();
  </script>
</body>
</html>
