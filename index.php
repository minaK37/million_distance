<?php declare(strict_types=1); ?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Character Distance Map</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body>
  <div class="wrap">
    <section class="panel">
      <div class="toolbar">
        <label for="originSelect">Origin</label>
        <select id="originSelect"></select>
        <a class="button-link" href="manage_relations.php">情報追加・削除ページ</a>
      </div>

      <div class="tag-wrap">
        <strong>Tag filter</strong>
        <button type="button" class="secondary" id="checkAllTags">All</button>
        <button type="button" class="secondary" id="clearTags">None</button>
      </div>
      <div id="tagList" class="tag-list"></div>

      <p id="meta"></p>
      <svg id="stage" viewBox="0 -30 980 800" aria-label="distance map"></svg>
    </section>

    <aside class="panel" id="detailBox">
      <p>点をクリックすると詳細を表示します。</p>
      <div id="detailContent"></div>
    </aside>
  </div>

  <script>
    const LOCAL_RELATIONS_KEY = 'million_distance_user_relations_v1';
    const LOCAL_ORIGIN_KEY = 'million_distance_origin_id_v1';

    const stage = document.getElementById('stage');
    const originSelect = document.getElementById('originSelect');
    const meta = document.getElementById('meta');
    const detailContent = document.getElementById('detailContent');
    const tagList = document.getElementById('tagList');
    const checkAllTagsBtn = document.getElementById('checkAllTags');
    const clearTagsBtn = document.getElementById('clearTags');

    const W = 980;
    const H = 740;
    const CX = W / 2;
    const CY = H / 2;

    const categoryColors = {
      as: getComputedStyle(document.documentElement).getPropertyValue('--cat-AS').trim() || '#ff0000',
      pr: getComputedStyle(document.documentElement).getPropertyValue('--cat-Pr').trim() || '#ff04de',
      fa: getComputedStyle(document.documentElement).getPropertyValue('--cat-Fa').trim() || '#6aa5ff',
      an: getComputedStyle(document.documentElement).getPropertyValue('--cat-An').trim() || '#ffdb0e'
    };

    const imageCache = new Map();
    let currentData = null;
    let selectedTags = new Set();
    let tagOrderPriority = [];

    function readLocalRelations() {
      try {
        const raw = localStorage.getItem(LOCAL_RELATIONS_KEY);
        if (!raw) return [];
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : [];
      } catch {
        return [];
      }
    }

    function makeSvg(tag, attrs = {}) {
      const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
      Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, String(v)));
      return el;
    }

    function escapeHtml(str) {
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/\"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function normalizePath(path) {
      if (!path) return '';
      return String(path).replace(/\\/g, '/');
    }

    function imageExists(path) {
      const url = normalizePath(path);
      if (!url) return Promise.resolve(false);
      if (imageCache.has(url)) return imageCache.get(url);

      const promise = new Promise((resolve) => {
        const img = new Image();
        img.onload = () => resolve(true);
        img.onerror = () => resolve(false);
        img.src = url;
      });
      imageCache.set(url, promise);
      return promise;
    }

    function idSort(a, b) {
      return Number(a.id) - Number(b.id);
    }

    function loadSavedOriginId() {
      try {
        const v = localStorage.getItem(LOCAL_ORIGIN_KEY);
        return v ? String(v) : '';
      } catch {
        return '';
      }
    }

    function saveOriginId(originId) {
      try {
        localStorage.setItem(LOCAL_ORIGIN_KEY, String(originId));
      } catch {
        // ignore storage errors
      }
    }

    async function fetchTagOrderPriority() {
      try {
        const res = await fetch('data/tag_order.json', { cache: 'no-store' });
        if (!res.ok) return [];
        const data = await res.json();
        if (!Array.isArray(data)) return [];
        const cleaned = data.map((v) => String(v).trim()).filter((v) => v !== '');
        return Array.from(new Set(cleaned));
      } catch {
        return [];
      }
    }

    function orderTags(availableTags) {
      const tags = availableTags.map((t) => String(t));
      const priorityIndex = new Map();
      tagOrderPriority.forEach((tag, idx) => priorityIndex.set(tag, idx));

      const prioritized = [];
      const rest = [];
      tags.forEach((tag) => {
        if (priorityIndex.has(tag)) prioritized.push(tag);
        else rest.push(tag);
      });

      prioritized.sort((a, b) => priorityIndex.get(a) - priorityIndex.get(b));
      rest.sort((a, b) => a.localeCompare(b, 'ja'));
      return prioritized.concat(rest);
    }

    async function fetchMap(originId = '') {
      const res = await fetch('api.php?action=map_runtime', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        cache: 'no-store',
        body: JSON.stringify({
          origin: originId,
          tagsProvided: tagList.children.length > 0,
          tags: Array.from(selectedTags),
          extraRelations: readLocalRelations()
        })
      });
      if (!res.ok) throw new Error(`API error: ${res.status}`);
      return await res.json();
    }

    function buildOriginSelect(characters, selectedId) {
      originSelect.innerHTML = '';
      characters.slice().sort(idSort).forEach((char) => {
        const opt = document.createElement('option');
        opt.value = char.id;
        opt.textContent = `${char.id} - ${char.nameSimple} (${char.category})`;
        if (String(char.id) === String(selectedId)) opt.selected = true;
        originSelect.appendChild(opt);
      });
    }

    function buildTagFilters(availableTags) {
      const orderedTags = orderTags(availableTags);
      const oldSelection = new Set(selectedTags);
      if (oldSelection.size === 0) {
        selectedTags = new Set(orderedTags);
      } else {
        selectedTags = new Set(orderedTags.filter((t) => oldSelection.has(t)));
      }

      tagList.innerHTML = '';
      orderedTags.forEach((tag) => {
        const label = document.createElement('label');
        label.className = 'tag-item';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.value = tag;
        cb.checked = selectedTags.has(tag);
        cb.addEventListener('change', () => {
          if (cb.checked) selectedTags.add(tag);
          else selectedTags.delete(tag);
          refresh(originSelect.value);
        });
        label.appendChild(cb);
        label.appendChild(document.createTextNode(tag));
        tagList.appendChild(label);
      });
    }

    function easeOutCubic(t) {
      return 1 - Math.pow(1 - t, 3);
    }

    function clockwiseDelta(startDeg, targetDeg) {
      return (startDeg - targetDeg + 360) % 360;
    }

    function createPointGroup(point, hasImage, imagePath) {
      const group = makeSvg('g', { 'data-id': point.id, class: 'point-group' });
      const size = 40;
      const color = categoryColors[point.category] || '#718096';

      if (hasImage) {
        const clipId = `clip_${String(point.id).replace(/[^A-Za-z0-9_]/g, '_')}`;
        const clipPath = makeSvg('clipPath', { id: clipId });
        clipPath.appendChild(makeSvg('circle', { cx: 0, cy: 0, r: size / 2 }));

        const border = makeSvg('circle', { cx: 0, cy: 0, r: size / 2 + 1.5, fill: '#fff', stroke: color, 'stroke-width': 2 });
        const image = makeSvg('image', {
          href: imagePath,
          x: -size / 2,
          y: -size / 2,
          width: size,
          height: size,
          preserveAspectRatio: 'xMidYMid slice',
          'clip-path': `url(#${clipId})`
        });

        group.appendChild(clipPath);
        group.appendChild(border);
        group.appendChild(image);
      } else {
        group.appendChild(makeSvg('circle', {
          cx: 0,
          cy: 0,
          r: size / 2,
          fill: color,
          stroke: '#fff',
          'stroke-width': 1.5
        }));
      }

      const txt = makeSvg('text', { x: 12, y: -8, class: 'node-label' });
      txt.textContent = `${point.nameSimple} (${point.score})`;
      group.appendChild(txt);
      return group;
    }

    async function draw(data) {
      stage.innerHTML = '';

      // 背景リング: 内側ほど濃い。各ガイド円で区切った帯ごとに塗る。
      // Zone 0 (r=0-80): 塗り潰し円。Zone 1-8: ストロークで帯を表現。
      const ringRadii  = [80, 120, 160, 200, 240, 280, 320, 360, 400];
      const ringAlphas = [0.22, 0.18, 0.15, 0.12, 0.10, 0.08, 0.06, 0.04, 0.02];
      stage.appendChild(makeSvg('circle', {
        cx: CX, cy: CY, r: ringRadii[0],
        fill: `rgba(147,160,173,${ringAlphas[0]})`, stroke: 'none'
      }));
      for (let z = 1; z < ringRadii.length; z++) {
        const midR = (ringRadii[z - 1] + ringRadii[z]) / 2;
        const w    = ringRadii[z] - ringRadii[z - 1];
        stage.appendChild(makeSvg('circle', {
          cx: CX, cy: CY, r: midR,
          fill: 'none',
          stroke: `rgba(147,160,173,${ringAlphas[z]})`,
          'stroke-width': w
        }));
      }

      [80,120, 160,200, 240,280, 320,360, 400].forEach((r) => {
        stage.appendChild(makeSvg('circle', { cx: CX, cy: CY, r, class: 'guide' }));
      });
      stage.appendChild(makeSvg('line', { x1: 0, y1: CY, x2: W, y2: CY, class: 'axis' }));
      stage.appendChild(makeSvg('line', { x1: CX, y1: CY - 400, x2: CX, y2: CY + 400, class: 'axis' }));

      const originColor = categoryColors[data.origin.category] || '#718096';
      const originImagePath = normalizePath(data.origin.image);
      const hasOriginImage = originImagePath && await imageExists(originImagePath);
      const originSize = 56;
      if (hasOriginImage) {
        const clipId = 'clip_origin';
        const clipPath = makeSvg('clipPath', { id: clipId });
        clipPath.appendChild(makeSvg('circle', { cx: CX, cy: CY, r: originSize / 2 }));
        stage.appendChild(clipPath);
        stage.appendChild(makeSvg('circle', {
          cx: CX,
          cy: CY,
          r: originSize / 2 + 2,
          fill: '#fff',
          stroke: originColor,
          'stroke-width': 3
        }));
        stage.appendChild(makeSvg('image', {
          href: originImagePath,
          x: CX - originSize / 2,
          y: CY - originSize / 2,
          width: originSize,
          height: originSize,
          preserveAspectRatio: 'xMidYMid slice',
          'clip-path': `url(#${clipId})`
        }));
      } else {
        stage.appendChild(makeSvg('circle', {
          cx: CX,
          cy: CY,
          r: originSize / 2,
          class: 'origin',
          fill: originColor
        }));
      }

      // const originLabel = makeSvg('text', { x: CX + 34, y: CY - 30, class: 'node-label' });
      // originLabel.textContent = `${data.origin.nameSimple} (ID:${data.origin.id})`;
      // stage.appendChild(originLabel);

      const sprites = [];
      for (const point of data.points) {
        const imagePath = normalizePath(point.image);
        const hasImage = imagePath && await imageExists(imagePath);
        const group = createPointGroup(point, hasImage, imagePath);

        const startAngle = point.y >= 0 ? 90 : -90;
        const targetAngle = Number(point.angleDeg);
        const radius = Number(point.radius);

        const startRad = startAngle * Math.PI / 180;
        const sx = CX + radius * Math.cos(startRad);
        const sy = CY - radius * Math.sin(startRad);
        group.setAttribute('transform', `translate(${sx}, ${sy}) scale(0.92)`);
        group.addEventListener('click', () => showDetail(point));
        stage.appendChild(group);

        sprites.push({ group, radius, startAngle, targetAngle });
      }

      const duration = 1000;
      const started = performance.now();

      function animate(now) {
        const t = Math.min(1, (now - started) / duration);
        const eased = easeOutCubic(t);

        sprites.forEach((sprite) => {
          const delta = clockwiseDelta(sprite.startAngle, sprite.targetAngle);
          const angle = sprite.startAngle - delta * eased;
          const rad = angle * Math.PI / 180;
          const x = CX + sprite.radius * Math.cos(rad);
          const y = CY - sprite.radius * Math.sin(rad);
          const scale = 0.92 + 0.08 * eased;
          sprite.group.setAttribute('transform', `translate(${x}, ${y}) scale(${scale})`);
        });

        if (t < 1) {
          requestAnimationFrame(animate);
        }
      }

      requestAnimationFrame(animate);

      meta.textContent = [
        `Origin: ${data.origin.id} (${data.origin.nameSimple})`,
        `Max score: ${data.maxScore}`,
        `Used relations: ${data.usedRelationCount}`,
        `Quadrants: ${data.categoryOrderFromOrigin.join(' -> ')}`
      ].join(' / ');
    }

    function charIconHtml(imagePath, category) {
      const url = normalizePath(imagePath);
      if (url) {
        return `<img class="detail-char-icon" src="${escapeHtml(url)}" alt="" onerror="this.style.display='none'">`;
      }
      const color = categoryColors[category] || '#718096';
      return `<span class="detail-char-icon detail-char-icon--fallback" style="background:${escapeHtml(color)}"></span>`;
    }

    function showDetail(point) {
      const parts = [];
      const origin = currentData?.origin;
      const originIcon = origin ? charIconHtml(origin.image, origin.category) : '';
      const originName = origin ? escapeHtml(origin.name) : '';
      const pointIcon  = charIconHtml(point.image, point.category);
      parts.push(
        `<p class="detail-name">${originIcon}${originName} ⇔ <a href="#" class="detail-char-link" data-origin-id="${escapeHtml(point.id)}">${escapeHtml(point.name)}</a>${pointIcon} ID:${escapeHtml(point.id)} (${escapeHtml(point.score)})</p>`
      );

      const simpleMap = new Map();
      (currentData?.characters || []).forEach((c) => {
        simpleMap.set(String(c.id), String(c.nameSimple || c.id));
      });

      if (!point.details || point.details.length === 0) {
        parts.push('<p>関係データがありません。</p>');
      } else {
        point.details.forEach((d, idx) => {
          const members = Array.isArray(d.members)
            ? d.members.map((id) => {
              const key = String(id);
              const simpleName = simpleMap.get(key) || key;
              return `<a href=\"#\" class=\"detail-char-link\" data-origin-id=\"${escapeHtml(key)}\">${escapeHtml(simpleName)}</a>`;
            }).join(',')
            : '';
          const desc = d.description || '-';
          const tag = d.tag || '-';
          const value = Number.isFinite(Number(d.value)) ? Number(d.value) : d.value ?? '-';
          parts.push(`<p class="detail-item">${idx + 1}.${escapeHtml(desc)}<br>【${members}】<br>${escapeHtml(tag)} (${escapeHtml(value)})</p>`);
        });
      }
      detailContent.innerHTML = parts.join('');

      detailContent.querySelectorAll('.detail-char-link').forEach((a) => {
        a.addEventListener('click', (ev) => {
          ev.preventDefault();
          const nextId = a.getAttribute('data-origin-id');
          if (!nextId) return;
          saveOriginId(nextId);
          refresh(nextId);
        });
      });
    }

    async function refresh(originId = '') {
      try {
        const data = await fetchMap(originId);
        currentData = data;
        buildOriginSelect(data.characters, data.origin.id);
        if (tagList.children.length === 0) {
          buildTagFilters(data.availableTags || []);
          return refresh(data.origin.id);
        }
        await draw(data);
        detailContent.innerHTML = '';
      } catch (e) {
        if (originId) {
          // Fallback when saved origin id is no longer valid.
          return refresh('');
        }
        meta.textContent = `Load error: ${e.message}`;
      }
    }

    originSelect.addEventListener('change', () => {
      saveOriginId(originSelect.value);
      refresh(originSelect.value);
    });

    checkAllTagsBtn.addEventListener('click', () => {
      if (!currentData) return;
      selectedTags = new Set(currentData.availableTags || []);
      buildTagFilters(currentData.availableTags || []);
      refresh(originSelect.value);
    });

    clearTagsBtn.addEventListener('click', () => {
      if (!currentData) return;
      selectedTags = new Set();
      tagList.querySelectorAll('input[type=checkbox]').forEach((cb) => { cb.checked = false; });
      refresh(originSelect.value);
    });

    window.addEventListener('storage', (e) => {
      if (e.key === LOCAL_RELATIONS_KEY) {
        refresh(originSelect.value);
      }
    });

    async function init() {
      tagOrderPriority = await fetchTagOrderPriority();
      const savedOrigin = loadSavedOriginId();
      refresh(savedOrigin);
    }

    init();
  </script>
</body>
</html>
