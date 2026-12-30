'use strict';
(() => {
  const TZ = document.body.dataset.timezone;
  const REFRESH_MS = 60_000;
  const STALE_S = 15 * 60;          // warn if the sensor has been silent for longer
  const MEASURES = {
    // minSpan keeps sensor noise of 0.1 from filling the whole chart
    temp: { col: 1, latest: 1, digits: 1, unit: '°C', minSpan: 4, floor: -Infinity, ceil: Infinity },
    hum:  { col: 4, latest: 2, digits: 1, unit: '%',  minSpan: 10, floor: 0, ceil: 100 },
  };

  const $ = (sel, root = document) => root.querySelector(sel);
  const el = (tag, text) => Object.assign(document.createElement(tag), text === undefined ? {} : { textContent: text });
  const css = name => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

  // ── Dates, always in the site's time zone whatever the device is set to
  const format = options => {
    const f = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, ...options });
    return t => f.format(new Date(t * 1000));
  };
  const clock    = format({ hour: '2-digit', minute: '2-digit' });
  const day      = format({ day: 'numeric', month: 'short' });
  const dayClock = format({ day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  const full     = format({ weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  const year     = format({ year: 'numeric' });
  const isoParts = new Intl.DateTimeFormat('sv-SE', { timeZone: TZ, dateStyle: 'short', timeStyle: 'short' });
  const inputValue = t => isoParts.format(new Date(t * 1000)).replace(' ', 'T');

  const duration = s => {
    const m = Math.round(s / 60);
    if (m < 60) return `${m} min`;
    const h = Math.round(m / 60);
    if (h < 48) return `${h} h`;
    return `${Math.round(h / 24)} days`;
  };
  const value = (v, m) => v === null ? '–' : `${v.toFixed(m.digits)} ${m.unit}`;

  // ── State: the chosen period lives in the address, so it can be bookmarked
  let query = readHash();
  let data = null;
  let clockOffset = 0;              // server clock minus device clock
  let requestId = 0;
  let timer = 0;
  const charts = {};

  function readHash() {
    const p = new URLSearchParams(location.hash.slice(1));
    if (p.get('from') && p.get('to')) return { from: p.get('from'), to: p.get('to') };
    return { range: p.get('range') || '24h' };
  }

  function show(q) {
    query = q;
    history.replaceState(null, '', '#' + new URLSearchParams(q));
    load();
  }

  async function load() {
    const id = ++requestId;
    clearTimeout(timer);
    const area = $('#charts');
    const slow = setTimeout(() => area.classList.add('loading'), 200);
    let next = REFRESH_MS;
    try {
      const res = await fetch('api.php?' + new URLSearchParams(query), { cache: 'no-store' });
      const body = await res.json().catch(() => ({ error: `The server answered with an error (${res.status}).` }));
      if (id !== requestId) return;
      if (!res.ok) throw new Error(body.error);
      data = body;
      clockOffset = data.now - Date.now() / 1000;
      render();
      if (data.progress < 1 && !data.warning) next = 300;     // first visit: history is still being copied
    } catch (e) {
      if (id !== requestId) return;
      message(e instanceof TypeError ? 'No connection to the server. Trying again every minute.' : e.message);
    } finally {
      clearTimeout(slow);
      if (id === requestId) {
        area.classList.remove('loading');
        // A fixed past period does not change, but the current values above it do.
        timer = setTimeout(() => document.hidden || load(), next);
      }
    }
  }

  function message(text) {
    const m = $('#message');
    if (m.textContent !== (text || '')) m.textContent = text || '';
    m.hidden = !text;
  }

  // ── Page
  function render() {
    status();
    for (const b of document.querySelectorAll('[data-range]')) {
      b.setAttribute('aria-pressed', String(b.dataset.range === data.range));
    }
    $('.custom').classList.toggle('active', data.range === 'custom');
    if (!$('.custom').contains(document.activeElement)) {
      $('#from').value = inputValue(data.from);
      $('#to').value = inputValue(data.to);
    }

    const columns = data.points.length ? data.points[0].map((_, c) => data.points.map(p => p[c])) : null;
    for (const [name, m] of Object.entries(MEASURES)) {
      const card = $(`[data-measure="${name}"]`);
      const now = $('.now', card);
      const v = data.latest ? data.latest[m.latest] : null;
      now.replaceChildren(v === null ? '–' : v.toFixed(m.digits), el('small', m.unit));
      stats($('.stats', card), data.stats[name], m);
      const s = data.stats[name];
      $('.plot', card).setAttribute('aria-label', s
        ? `${$('h2', card).textContent}, ${full(data.from)} to ${full(data.to)}: lowest ${value(s.min, m)}, highest ${value(s.max, m)}, average ${value(s.avg, m)}`
        : 'No readings in this period');
      draw(name, m, $('.plot', card), s && columns);
    }

    const notes = [];
    if (data.slot) notes.push(`Line: ${duration(data.slot)} average. Pale band: lowest to highest reading.`);
    if (data.gaps.length) notes.push('Grey areas: no readings.');
    $('#note').textContent = notes.join(' ');
  }

  function stats(dl, s, m) {
    dl.replaceChildren();
    if (!s) return;
    for (const [label, v, at] of [['Lowest', s.min, s.min_at], ['Highest', s.max, s.max_at], ['Average', s.avg]]) {
      const box = el('div');
      const dd = el('dd', value(v, m));
      dd.append(el('span', at ? dayClock(at) : ''));
      box.append(el('dt', label), dd);
      dl.append(box);
    }
  }

  function status() {
    if (!data) return;
    if (!data.latest) {
      $('#last-reading').textContent = '';
      message(data.warning || (data.progress < 1 ? copying() : 'There are no readings yet.'));
      return;
    }
    const age = Math.max(0, Date.now() / 1000 + clockOffset - data.latest[0]);
    $('#last-reading').textContent = `Last reading ${full(data.latest[0])} (${age < 90 ? 'just now' : duration(age) + ' ago'})`;
    message(data.warning ? `${data.warning} Showing the readings stored so far.`
      : data.progress < 1 ? copying()
      : age > STALE_S ? `No new reading for ${duration(age)}. Check the Pico, its power and its Wi-Fi.`
      : '');
  }
  const copying = () => `Copying the history for the first time: ${Math.round(data.progress * 100)}%`;

  // ── Charts
  function yRange(m) {
    return (u, lo, hi) => {
      if (lo === null) return [0, 1];
      const pad = Math.max((hi - lo) * 0.08, (m.minSpan - (hi - lo)) / 2);
      return [Math.max(m.floor, lo - pad), Math.min(m.ceil, hi + pad)];
    };
  }

  // Ticks on round local times. uPlot's own ticks drift by an hour (and so by a
  // day or a month label) when the clocks change between two of them.
  const HOUR_STEPS = [1 / 12, 1 / 4, 1 / 2, 1, 2, 3, 6, 12];
  const DAY_STEPS = [1, 2, 3, 7, 14];
  const MONTH_STEPS = [1, 3, 6, 12];

  /** Unix time of a local wall-clock time. Months, days and minutes may overflow. */
  function localTime(y, mo, d, minutes = 0) {
    const wall = Date.UTC(y, mo, d, 0, minutes) / 1000;
    const offset = t => Date.parse(inputValue(t) + 'Z') / 1000 - Math.floor(t / 60) * 60;
    const guess = wall - offset(wall);
    return wall - offset(guess);
  }

  function xTicks(u, axis, min, max) {
    const maxTicks = Math.max(2, Math.floor(u.bbox.width / devicePixelRatio / 70));
    const perTick = (max - min) / maxTicks / 3600;
    const [y, mo, d] = inputValue(min).split('T')[0].split('-').map(Number);
    let at;
    let step;
    if ((step = HOUR_STEPS.find(h => h >= perTick))) at = i => localTime(y, mo - 1, d, i * step * 60);
    else if ((step = DAY_STEPS.find(n => n * 24 >= perTick))) at = i => localTime(y, mo - 1, d + i * step);
    else {
      step = MONTH_STEPS.find(n => n * 730 >= perTick) || 12;
      const first = Math.floor((mo - 1) / step) * step;
      at = i => localTime(y, first + i * step, 1);
    }
    const ticks = [];
    for (let i = 0, t; (t = at(i)) <= max && i < 2000; i++) {
      if (t >= min && t !== ticks[ticks.length - 1]) ticks.push(t);
    }
    return ticks;
  }

  // First line: time or day. Second line: day or year, only where it changes.
  function xLabels(u, ticks) {
    const [top, bottom] = ticks.some(t => clock(t) !== '00:00') ? [clock, day] : [day, year];
    let last = null;
    return ticks.map(t => {
      const b = bottom(t);
      const label = b === last ? top(t) : `${top(t)}\n${b}`;
      last = b;
      return label;
    });
  }

  function shadeGaps(u) {
    const { ctx, bbox } = u;
    ctx.save();
    ctx.fillStyle = css('--missing');
    for (const [a, b] of data.gaps) {
      const x0 = Math.max(bbox.left, u.valToPos(a, 'x', true));
      const x1 = Math.min(bbox.left + bbox.width, u.valToPos(b, 'x', true));
      if (x1 > x0) ctx.fillRect(x0, bbox.top, x1 - x0, bbox.height);
    }
    ctx.restore();
  }

  // A reading with missing data on both sides has no line, so it gets a dot.
  function loners(u, si) {
    const d = u.data[si];
    const out = [];
    for (let i = 0; i < d.length; i++) {
      if (d[i] !== null && (d[i - 1] ?? null) === null && (d[i + 1] ?? null) === null) out.push(i);
    }
    return out;
  }

  function draw(name, m, box, columns) {
    if (charts[name]) {
      const c = charts[name];
      // Same kind of view: update in place, so the cursor stays where it is.
      if (columns && c.key === chartKey()) {
        c.plot.setData([columns[0], columns[m.col + 1], columns[m.col + 2], columns[m.col]]);
        return;
      }
      c.plot.destroy();
      delete charts[name];
    }
    box.replaceChildren();
    if (!columns) {
      const e = el('p', 'No readings in this period');
      e.className = 'empty';
      box.append(e);
      return;
    }

    const color = css('--' + name);
    const font = '12px system-ui, -apple-system, "Segoe UI", sans-serif';
    const axis = {
      font, stroke: css('--ink-2'),
      grid: { stroke: css('--grid'), width: 1 },
      ticks: { show: false },
      border: { show: false },
    };
    const tip = el('div');
    tip.className = 'tip';
    tip.hidden = true;

    const plot = new uPlot({
      width: box.clientWidth,
      height: box.clientHeight,
      tzDate: t => uPlot.tzDate(new Date(t * 1000), TZ),
      legend: { show: false },
      padding: [8, 14, 0, 0],
      scales: { x: { range: () => [data.from, data.to] }, y: { range: yRange(m) } },
      series: [
        {},
        { stroke: 'transparent', points: { show: false } },
        { stroke: 'transparent', points: { show: false } },
        {
          stroke: color, width: 2,
          points: { show: true, filter: loners, size: 5, fill: color, stroke: color },
        },
      ],
      bands: data.slot ? [{ series: [2, 1], fill: color + '38' }] : [],
      axes: [
        { ...axis, size: 44, gap: 8, splits: xTicks, values: xLabels, grid: { show: false }, border: { show: true, stroke: css('--axis'), width: 1 } },
        { ...axis, size: 46, space: 42, gap: 8, values: (u, ticks) => ticks.map(v => v + (name === 'temp' ? '°' : '%')) },
      ],
      cursor: {
        y: false,
        points: { size: 9, width: 2, fill: color, stroke: css('--surface'), show: (u, si) => {
          const p = el('div');
          if (si !== 3) p.style.display = 'none';
          return p;
        } },
        drag: { x: true, y: false, setScale: false, dist: 8 },
        // Hovering moves the cursor in both charts, dragging only concerns the one under the pointer.
        sync: { key: 'climate', filters: { pub: type => type !== 'mousedown' && type !== 'mouseup' && type !== 'dblclick' } },
      },
      hooks: {
        drawClear: [shadeGaps],
        setCursor: [u => moveTip(u, tip, m)],
        setSelect: [u => {
          if (u.select.width < 8) return;
          const from = Math.floor(u.posToVal(u.select.left, 'x'));
          const to = Math.ceil(u.posToVal(u.select.left + u.select.width, 'x'));
          u.setSelect({ left: 0, width: 0, top: 0, height: 0 }, false);
          if (to - from >= 600) show({ from, to });
        }],
      },
    }, [columns[0], columns[m.col + 1], columns[m.col + 2], columns[m.col]], box);

    plot.over.append(tip);
    // Finger: the readout follows, vertical swipes still scroll the page.
    const follow = e => {
      if (e.pointerType === 'mouse') return;
      const r = plot.over.getBoundingClientRect();
      plot.setCursor({ left: e.clientX - r.left, top: e.clientY - r.top }, true, true);
    };
    plot.over.addEventListener('pointerdown', follow);
    plot.over.addEventListener('pointermove', follow);
    // Without this the browser imitates a mouse after a tap, which hides the readout again.
    plot.over.addEventListener('touchend', e => e.cancelable && e.preventDefault());
    charts[name] = { plot, key: chartKey(), box };
  }
  const chartKey = () => data.slot ? 'avg' : 'raw';

  function moveTip(u, tip, m) {
    const i = u.cursor.idx;
    const v = i === null || i === undefined ? null : u.data[3][i];
    if (u.cursor.left < 0 || v === null) {
      tip.hidden = true;
      return;
    }
    const row = el('div');
    row.append(el('i'), el('b', value(v, m)));
    const parts = [row];
    if (data.slot && u.data[1][i] !== u.data[2][i]) {
      parts.push(el('div', `${u.data[1][i].toFixed(m.digits)} to ${value(u.data[2][i], m)}`));
    }
    parts.push(el('div', full(u.data[0][i])));
    tip.replaceChildren(...parts);
    tip.hidden = false;
    const x = u.valToPos(u.data[0][i], 'x');
    const w = tip.offsetWidth;
    const room = u.over.clientWidth;
    tip.style.left = Math.max(0, x + 14 + w > room ? x - 14 - w : x + 14) + 'px';
  }

  function redrawAll() {
    for (const name of Object.keys(charts)) {
      charts[name].plot.destroy();
      delete charts[name];
    }
    if (data) render();
  }

  // ── Events
  $('.presets').addEventListener('click', e => {
    const range = e.target.dataset.range;
    if (range) show({ range });
  });
  $('#controls').addEventListener('submit', e => {
    e.preventDefault();
    document.activeElement.blur();
    show({ from: $('#from').value, to: $('#to').value });
  });
  document.addEventListener('pointerdown', e => {
    if (e.pointerType === 'mouse' || e.target.closest('.u-over')) return;
    for (const { plot } of Object.values(charts)) plot.setCursor({ left: -10, top: -10 });
  });
  addEventListener('hashchange', () => { query = readHash(); load(); });
  document.addEventListener('visibilitychange', () => document.hidden || load());
  matchMedia('(prefers-color-scheme: dark)').addEventListener('change', redrawAll);
  new ResizeObserver(() => {
    for (const { plot, box } of Object.values(charts)) {
      if (plot.width !== box.clientWidth || plot.height !== box.clientHeight) {
        plot.setSize({ width: box.clientWidth, height: box.clientHeight });
      }
    }
  }).observe($('#charts'));
  setInterval(status, 15_000);

  load();
})();
