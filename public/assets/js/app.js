/* 定向越野赛道设计系统 —— 原生 JS,无框架 */
'use strict';

const TYPE_COLORS = {
  0: '#cfe8a8', // open 开阔地
  1: '#8fbf6f', // forest 林地
  2: '#4e7a3c', // thicket 密林
  3: '#c9b97a', // marsh 沼泽
  4: '#d9c38f', // road 路网
  5: '#7fb6e6', // water 水域
};
const KIND_STYLE = {
  start:  { fill: '#58b0d6', label: '起' },
  finish: { fill: '#e07a6e', label: '终' },
  control:{ fill: '#ffffff', label: '' },
};

const state = {
  config: null,
  terrain: null,
  controls: [],
  result: null,
  selectedCat: null,
  selectedCtrlId: null,
  selectedLegOrder: null,
  showAlternatives: true,
  showContours: true,
  view: { scale: 1, ox: 0, oy: 0 },
  hover: null,
};

const canvas = document.getElementById('map');
const ctx = canvas.getContext('2d');

/* ---------------- API ---------------- */

async function api(path, opts = {}) {
  const res = await fetch(path, {
    headers: { 'Content-Type': 'application/json' },
    ...opts,
    body: opts.body ? JSON.stringify(opts.body) : undefined,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error || `请求失败 ${res.status}`);
  }
  return data;
}

function toast(msg, isError = false) {
  const el = document.createElement('div');
  el.className = 'toast' + (isError ? ' error' : '');
  el.textContent = msg;
  document.body.appendChild(el);
  setTimeout(() => el.remove(), 3200);
}

/* ---------------- 坐标变换 ---------------- */

function worldToScreen(wx, wy) {
  return [wx * state.view.scale + state.view.ox, wy * state.view.scale + state.view.oy];
}
function screenToWorld(sx, sy) {
  return [(sx - state.view.ox) / state.view.scale, (sy - state.view.oy) / state.view.scale];
}
function mapWorldSize() {
  const t = state.terrain;
  return [t.w * t.cell, t.h * t.cell];
}

function fitView() {
  const parent = canvas.parentElement.getBoundingClientRect();
  const [mw, mh] = mapWorldSize();
  const s = Math.min(parent.width / mw, parent.height / mh) * 0.96;
  state.view.scale = s;
  state.view.ox = (parent.width - mw * s) / 2;
  state.view.oy = (parent.height - mh * s) / 2;
}

/* ---------------- 渲染:地形 ---------------- */

function resizeCanvas() {
  const dpr = window.devicePixelRatio || 1;
  const rect = canvas.parentElement.getBoundingClientRect();
  canvas.width = Math.round(rect.width * dpr);
  canvas.height = Math.round(rect.height * dpr);
  canvas.style.width = rect.width + 'px';
  canvas.style.height = rect.height + 'px';
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
}

function shade(hex, amt) {
  const n = parseInt(hex.slice(1), 16);
  let r = (n >> 16) + amt;
  let g = ((n >> 8) & 255) + amt;
  let b = (n & 255) + amt;
  r = Math.max(0, Math.min(255, r));
  g = Math.max(0, Math.min(255, g));
  b = Math.max(0, Math.min(255, b));
  return `rgb(${r},${g},${b})`;
}

function drawTerrain() {
  const t = state.terrain;
  const s = state.view.scale;
  const cell = t.cell * s;
  if (cell < 0.4) return drawTerrainDownsampled();

  for (let y = 0; y < t.h; y++) {
    for (let x = 0; x < t.w; x++) {
      const id = y * t.w + x;
      const [sx, sy] = worldToScreen(x * t.cell, y * t.cell);
      const type = t.type[id];
      let color = TYPE_COLORS[type] || '#888';
      if (type !== 5 && type !== 4) {
        // 高程明暗
        const e = t.elev[id];
        color = shade(color, Math.round((e - 90) * 0.25));
      }
      ctx.fillStyle = color;
      ctx.fillRect(sx, sy, cell + 0.6, cell + 0.6);
    }
  }

  if (state.showContours) drawContours();
}

/** 缩放很小时按 2×2 块降采样,保证帧率 */
function drawTerrainDownsampled() {
  const t = state.terrain;
  const block = 2;
  const s = state.view.scale;
  for (let by = 0; by < t.h; by += block) {
    for (let bx = 0; bx < t.w; bx += block) {
      let acc = 0;
      for (let dy = 0; dy < block; dy++) {
        for (let dx = 0; dx < block; dx++) {
          acc += t.type[(by + dy) * t.w + (bx + dx)] ?? 1;
        }
      }
      const avgType = Math.round(acc / (block * block));
      const [sx, sy] = worldToScreen(bx * t.cell, by * t.cell);
      ctx.fillStyle = TYPE_COLORS[avgType] || '#888';
      ctx.fillRect(sx, sy, t.cell * block * s + 1, t.cell * block * s + 1);
    }
  }
}

/** 简易等高线:相邻格高程跨越 10m 倍数时描边 */
function drawContours() {
  const t = state.terrain;
  const s = state.view.scale;
  const step = 10;
  ctx.lineWidth = 1;
  ctx.strokeStyle = 'rgba(40, 50, 42, 0.35)';
  ctx.beginPath();
  for (let y = 0; y < t.h; y++) {
    for (let x = 0; x < t.w; x++) {
      const id = y * t.w + x;
      const e = t.elev[id];
      const band = Math.floor(e / step);
      if (x + 1 < t.w) {
        const e2 = t.elev[id + 1];
        if (Math.floor(e2 / step) !== band) {
          const [sx1, sy1] = worldToScreen((x + 1) * t.cell, y * t.cell);
          const [, sy2] = worldToScreen((x + 1) * t.cell, (y + 1) * t.cell);
          ctx.moveTo(sx1, sy1);
          ctx.lineTo(sx1, sy2);
        }
      }
      if (y + 1 < t.h) {
        const e2 = t.elev[id + t.w];
        if (Math.floor(e2 / step) !== band) {
          const [sx1, sy1] = worldToScreen(x * t.cell, (y + 1) * t.cell);
          const [sx2] = worldToScreen((x + 1) * t.cell, (y + 1) * t.cell);
          ctx.moveTo(sx1, sy1);
          ctx.lineTo(sx2, sy1);
        }
      }
    }
  }
  ctx.stroke();
}

/* ---------------- 渲染:路径与检查点 ---------------- */

function drawPath(points, color, width, dash = []) {
  if (!points || points.length < 2) return;
  ctx.strokeStyle = color;
  ctx.lineWidth = width;
  ctx.setLineDash(dash);
  ctx.lineJoin = 'round';
  ctx.lineCap = 'round';
  ctx.beginPath();
  const [x0, y0] = worldToScreen(points[0][0], points[0][1]);
  ctx.moveTo(x0, y0);
  for (let i = 1; i < points.length; i++) {
    const [x, y] = worldToScreen(points[i][0], points[i][1]);
    ctx.lineTo(x, y);
  }
  ctx.stroke();
  ctx.setLineDash([]);
}

function drawControls() {
  for (const c of state.controls) {
    const [sx, sy] = worldToScreen(c.x, c.y);
    const style = KIND_STYLE[c.kind];
    const selected = state.selectedCtrlId === c.id;
    const r = c.kind === 'control' ? 8 : 10;

    ctx.beginPath();
    ctx.arc(sx, sy, r, 0, Math.PI * 2);
    ctx.fillStyle = style.fill;
    ctx.fill();
    ctx.lineWidth = selected ? 3.5 : 2;
    ctx.strokeStyle = selected ? '#ffd34d' : '#223028';
    ctx.stroke();

    if (c.kind !== 'control') {
      ctx.fillStyle = '#1e2720';
      ctx.font = 'bold 11px sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(style.label, sx, sy + 0.5);
    } else {
      ctx.fillStyle = '#1e2720';
      ctx.font = 'bold 9px sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(c.id.replace('C', ''), sx, sy + 0.5);
    }

    ctx.fillStyle = '#e6efe8';
    ctx.font = '11px sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'bottom';
    ctx.fillText(c.name, sx + r + 3, sy - 3);
  }
}

function drawCourses() {
  if (!state.result || !state.selectedCat) return;
  const cat = state.result.categories[state.selectedCat];
  if (!cat) return;

  for (const leg of cat.legs) {
    const isActive = state.selectedLegOrder === leg.order;
    if (isActive && state.showAlternatives) {
      // 选中腿:先画备选路线
      for (const alt of leg.alternatives) {
        drawPath(alt.path, 'rgba(224, 194, 110, 0.9)', 2.2, [7, 5]);
      }
    }
    const color = isActive ? '#ffd34d' : 'rgba(255, 90, 90, 0.9)';
    const width = isActive ? 3.4 : 2.2;
    drawPath(leg.path, color, width);

    // 方位角标注
    if (isActive) {
      const mid = leg.path[Math.floor(leg.path.length / 2)];
      const [mx, my] = worldToScreen(mid[0], mid[1]);
      ctx.fillStyle = '#ffd34d';
      ctx.font = 'bold 12px sans-serif';
      ctx.fillText(`${leg.bearing.toFixed(0)}°`, mx + 6, my - 6);
    }
  }
}

function render() {
  if (!state.terrain) return;
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  drawTerrain();
  drawCourses();
  drawControls();
  updateScaleBar();
}

function updateScaleBar() {
  const s = state.view.scale;
  const targetPx = 120;
  const worldMeters = targetPx / s;
  const nice = [50, 100, 200, 250, 500, 1000].filter(v => v <= worldMeters).pop() || 50;
  document.getElementById('mapScale').textContent = `比例尺 ${nice} m`;
}

/* ---------------- 交互:平移缩放/点选 ---------------- */

let drag = null;

canvas.addEventListener('mousedown', (e) => {
  const rect = canvas.getBoundingClientRect();
  drag = {
    x: e.clientX - rect.left,
    y: e.clientY - rect.top,
    ox: state.view.ox,
    oy: state.view.oy,
            moved: false,
  };
});

canvas.addEventListener('mousemove', (e) => {
  const rect = canvas.getBoundingClientRect();
  const mx = e.clientX - rect.left;
  const my = e.clientY - rect.top;
  if (drag && (e.buttons & 1)) {
    const dx = mx - drag.x;
    const dy = my - drag.y;
    if (Math.abs(dx) + Math.abs(dy) > 3) drag.moved = true;
    state.view.ox = drag.ox + dx;
    state.view.oy = drag.oy + dy;
    render();
  } else {
    const hit = pickControl(mx, my);
    canvas.style.cursor = hit ? 'pointer' : 'crosshair';
  }
});

window.addEventListener('mouseup', () => { drag = null; });

canvas.addEventListener('wheel', (e) => {
  e.preventDefault();
  const rect = canvas.getBoundingClientRect();
  const mx = e.clientX - rect.left;
  const my = e.clientY - rect.top;
  const [wx, wy] = screenToWorld(mx, my);
  const factor = e.deltaY < 0 ? 1.15 : 1 / 1.15;
  state.view.scale = Math.max(0.15, Math.min(8, state.view.scale * factor));
  state.view.ox = mx - wx * state.view.scale;
  state.view.oy = my - wy * state.view.scale;
  render();
}, { passive: false });

canvas.addEventListener('click', (e) => {
  if (drag && drag.moved) return;
  const rect = canvas.getBoundingClientRect();
  const mx = e.clientX - rect.left;
  const my = e.clientY - rect.top;
  const hit = pickControl(mx, my);
  if (hit) {
    state.selectedCtrlId = hit.id;
    refreshCtrlList();
    render();
    return;
  }
  // 空白处:放置新检查点
  const [wx, wy] = screenToWorld(mx, my);
  placeControl(wx, wy);
});

function pickControl(mx, my) {
  for (let i = state.controls.length - 1; i >= 0; i--) {
    const c = state.controls[i];
    const [sx, sy] = worldToScreen(c.x, c.y);
    if (Math.hypot(mx - sx, my - sy) <= 12) return c;
  }
  return null;
}

async function placeControl(wx, wy) {
  const kind = document.querySelector('input[name="placeKind"]:checked').value;
  try {
    const data = await api('/api/controls', {
      method: 'POST',
      body: { x: wx, y: wy, kind },
    });
    state.controls = data.controls;
    state.selectedCtrlId = data.control.id;
    state.result = null;
    refreshCtrlList();
    renderCoursePanel();
    render();
  } catch (err) {
    toast(err.message, true);
  }
}

window.addEventListener('keydown', (e) => {
  if ((e.key === 'Delete' || e.key === 'Backspace') && state.selectedCtrlId) {
    const tag = e.target.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA') return;
    deleteSelected();
  }
});

/* ---------------- 侧栏 UI ---------------- */

function refreshCtrlList() {
  const ul = document.getElementById('ctrlList');
  ul.innerHTML = '';
  for (const c of state.controls) {
    const li = document.createElement('li');
    if (c.id === state.selectedCtrlId) li.classList.add('selected');
    const dot = document.createElement('span');
    dot.className = 'dot';
    dot.style.background = KIND_STYLE[c.kind].fill;
    li.appendChild(dot);
    const name = document.createElement('span');
    name.textContent = `${c.id} · ${c.name}`;
    li.appendChild(name);
    const meta = document.createElement('span');
    meta.className = 'meta';
    meta.textContent = `${Math.round(c.x)},${Math.round(c.y)}`;
    li.appendChild(meta);
    li.onclick = () => {
      state.selectedCtrlId = c.id;
      refreshCtrlList();
      render();
    };
    ul.appendChild(li);
  }
  const counts = state.controls.reduce((acc, c) => {
    acc[c.kind] = (acc[c.kind] || 0) + 1;
    return acc;
  }, {});
  document.getElementById('ctrlCount').textContent =
    `共 ${state.controls.length} 点(起点 ${counts.start || 0}/终点 ${counts.finish || 0}/检查点 ${counts.control || 0})`;

  const hasSel = !!state.selectedCtrlId;
  document.getElementById('btnRename').disabled = !hasSel;
  document.getElementById('btnDelete').disabled = !hasSel;
}

function renderCoursePanel() {
  const tabs = document.getElementById('catTabs');
  const summary = document.getElementById('courseSummary');
  const legList = document.getElementById('legList');
  const warnUl = document.getElementById('warningList');
  tabs.innerHTML = '';
  summary.innerHTML = '';
  legList.innerHTML = '';
  warnUl.innerHTML = '';

  const r = state.result;
  if (!r) {
    summary.innerHTML = '<span class="bad">尚未生成赛道方案</span>';
    warnUl.innerHTML = '<li class="none">无</li>';
    return;
  }

  const keys = Object.keys(r.categories);
  if (!state.selectedCat || !r.categories[state.selectedCat]) {
    state.selectedCat = keys[0] ?? null;
  }

  for (const key of keys) {
    const btn = document.createElement('button');
    btn.textContent = r.categories[key].name;
    if (key === state.selectedCat) btn.classList.add('active');
    btn.onclick = () => {
      state.selectedCat = key;
      state.selectedLegOrder = null;
      renderCoursePanel();
      render();
    };
    tabs.appendChild(btn);
  }

  const cat = r.categories[state.selectedCat];
  if (cat) {
    const t = cat.totals;
    const tolPct = (state.config?.targetTolerance ?? 0.12) * 100;
    const devOk = Math.abs(t.deviationPct) <= tolPct;
    summary.innerHTML = `
      <div class="grid">
        <span>检查点数: <b>${cat.controlCount}</b></span>
        <span>赛段数: <b>${cat.legs.length}</b></span>
        <span>等效距离: <b>${Math.round(t.equivDistance)} m</b></span>
        <span>实地距离: <b>${Math.round(t.geoDistance)} m</b></span>
        <span>累计爬高: <b>${Math.round(t.climb)} m</b></span>
        <span>预计用时: <b class="${devOk ? 'ok' : 'bad'}">${t.estimatedMinutes} 分</b></span>
        <span>目标用时: <b>${t.targetMinutes} 分</b></span>
        <span>偏差: <b class="${devOk ? 'ok' : 'bad'}">${t.deviationPct}%</b></span>
        <span>路线选择腿: <b>${t.choiceLegs}/${t.longLegs}</b></span>
        <span>选择占比: <b>${Math.round(t.choiceRatio * 100)}%</b></span>
        <span>起终点物理下限: <b>${t.physicalMinimum != null ? Math.round(t.physicalMinimum) + ' m' : '不可达'}</b></span>
        <span>可行性: <b class="${t.feasible ? 'ok' : 'bad'}">${t.feasible ? '目标可达' : '目标低于物理下限'}</b></span>
      </div>`;

    for (const leg of cat.legs) {
      const div = document.createElement('div');
      div.className = 'leg-item' + (leg.order === state.selectedLegOrder ? ' active' : '');
      div.innerHTML = `
        <div class="leg-head">
          <span>${leg.order}. ${leg.from.name} → ${leg.to.name}</span>
          <span>${leg.isLongLeg
            ? (leg.hasChoice
              ? '<span class="tag tag-choice">多路线可选</span>'
              : '<span class="tag tag-single">单一路线</span>')
            : ''}</span>
        </div>
        <div class="leg-meta">
          <span>方位 ${leg.bearing}°</span>
          <span>等效 ${Math.round(leg.equivDistance)}m</span>
          <span>实地 ${Math.round(leg.geoDistance)}m</span>
          <span>爬高 ${Math.round(leg.climb)}m</span>
          <span>备选 ${leg.alternatives.length} 条</span>
        </div>`;
      div.onclick = () => {
        state.selectedLegOrder = state.selectedLegOrder === leg.order ? null : leg.order;
        renderCoursePanel();
        render();
      };
      legList.appendChild(div);
    }
  }

  const warnings = [...(r.warnings || [])];
  const errors = [...(r.errors || [])];
  if (!warnings.length && !errors.length) {
    warnUl.innerHTML = '<li class="none">无,全部约束满足</li>';
  } else {
    for (const w of warnings) {
      const li = document.createElement('li');
      li.textContent = '⚠ ' + w;
      warnUl.appendChild(li);
    }
    for (const er of errors) {
      const li = document.createElement('li');
      li.className = 'error';
      li.textContent = '✕ ' + er;
      warnUl.appendChild(li);
    }
  }
}

/* ---------------- 顶部按钮 ---------------- */

document.getElementById('btnRegen').onclick = async () => {
  const seedVal = document.getElementById('seedInput').value;
  const body = seedVal ? { seed: parseInt(seedVal, 10) } : {};
  try {
    const data = await api('/api/terrain/regenerate', { method: 'POST', body });
    state.terrain = data.terrain;
    state.controls = [];
    state.result = null;
    state.selectedCtrlId = null;
    fitView();
    refreshCtrlList();
    renderCoursePanel();
    render();
    document.getElementById('mapHint').textContent = `地形种子 #${data.seed}`;
    toast('新地形已生成');
  } catch (err) {
    toast(err.message, true);
  }
};

document.getElementById('btnPlan').onclick = async () => {
  const btn = document.getElementById('btnPlan');
  btn.disabled = true;
  btn.textContent = '编排中…(Dijkstra + 退火)';
  try {
    const data = await api('/api/plan', { method: 'POST' });
    state.result = data.result;
    state.selectedCat = null;
    state.selectedLegOrder = null;
    renderCoursePanel();
    render();
    const errs = (data.result.errors || []).length;
    toast(errs ? `编排完成,但有 ${errs} 个组别失败` : '赛道编排完成', !!errs);
  } catch (err) {
    toast(err.message, true);
  } finally {
    btn.disabled = false;
    btn.textContent = '编排赛道';
  }
};

document.getElementById('btnDelete').onclick = deleteSelected;
async function deleteSelected() {
  if (!state.selectedCtrlId) return;
  const id = state.selectedCtrlId;
  try {
    const data = await api('/api/controls/' + encodeURIComponent(id), { method: 'DELETE' });
    state.controls = data.controls;
    state.selectedCtrlId = null;
    state.result = null;
    refreshCtrlList();
    renderCoursePanel();
    render();
  } catch (err) {
    toast(err.message, true);
  }
}

document.getElementById('btnRename').onclick = async () => {
  const id = state.selectedCtrlId;
  const name = document.getElementById('renameInput').value.trim();
  if (!id || !name) return;
  try {
    const data = await api('/api/controls/' + encodeURIComponent(id), {
      method: 'PUT',
      body: { name },
    });
    state.controls = data.controls;
    document.getElementById('renameInput').value = '';
    refreshCtrlList();
    render();
  } catch (err) {
    toast(err.message, true);
  }
};

document.getElementById('showAlternatives').onchange = (e) => {
  state.showAlternatives = e.target.checked;
  render();
};
document.getElementById('showContours').onchange = (e) => {
  state.showContours = e.target.checked;
  render();
};

window.addEventListener('resize', () => {
  resizeCanvas();
  render();
});

/* ---------------- 启动 ---------------- */

(async function init() {
  try {
    const data = await api('/api/state');
    state.config = data.config;
    state.terrain = data.terrain;
    state.controls = data.controls || [];
    state.result = data.result;
    resizeCanvas();
    if (state.terrain) {
      fitView();
      document.getElementById('mapHint').textContent = `地形种子 #${state.terrain.seed}`;
    } else {
      document.getElementById('mapHint').textContent = '点击"重新生成地形"开始';
    }
    refreshCtrlList();
    renderCoursePanel();
    render();
  } catch (err) {
    document.getElementById('mapHint').textContent = '加载失败:' + err.message;
  }
})();
