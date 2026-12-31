/* Daily Work Schedule — the day editor. Data comes from window.WS_DATA. */
(function () {
  'use strict';
  var D = window.WS_DATA || {};
  var state = { greeting: D.greeting || '', blocks: D.blocks || [] };
  var dirty = !!D.dirty;
  var collapsed = {}; // block index => true

  var empById = {}, empByLabel = {};
  (D.employees || []).forEach(function (e) { empById[e.id] = e; empByLabel[e.label.toLowerCase()] = e; });
  var placeById = {};
  (D.places || []).forEach(function (p) { placeById[p.id] = p; });
  var skillById = {};
  (D.skills || []).forEach(function (s) { skillById[s.id] = s; });

  var root = document.getElementById('wsBlocks');
  var empty = document.getElementById('wsEmpty');
  var greeting = document.getElementById('wsGreeting');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function minutes(from, to) {
    if (!from || !to) return null;
    if (from === to) return 0;
    var k = Math.min(from, to) + '-' + Math.max(from, to);
    return Object.prototype.hasOwnProperty.call(D.travel, k) ? D.travel[k] : null;
  }
  function markDirty() {
    dirty = true;
    var n = document.getElementById('wsDirtyNote');
    if (n) n.classList.remove('d-none');
    var m = document.getElementById('wsMsgBox');
    if (m) m.style.opacity = '.45';
    var c = document.getElementById('wsCopy');
    if (c) c.disabled = true;
  }
  function initial(name) { return esc((String(name).trim()[0] || '?').toUpperCase()); }

  function chip(w, block, line, bi, li, wi) {
    var e = w.employee_id ? empById[w.employee_id] : null;
    var cls = 'ws-chip' + (e ? '' : ' typed');
    var badges = '';
    var title = e ? e.label : 'Typed name (not in HR)';
    if (e) {
      if (line.skill_id && skillById[line.skill_id]) {
        if (!e.skills.length) badges += '<span class="min unknown" title="No skills ticked on the Setup page">skills?</span>';
        else if (e.skills.indexOf(line.skill_id) === -1) {
          cls += ' noskill';
          badges += '<span class="min bad" title="Not marked for this skill">no ' + esc(skillById[line.skill_id].name) + '</span>';
        }
      }
      if (!e.home) {
        badges += '<span class="min unknown" title="Where they live is not set">home?</span>';
      } else if (block.place_id) {
        var m = minutes(e.home, block.place_id);
        var homeName = D.homeNames[e.home] || '';
        if (m === null) badges += '<span class="min unknown" title="From ' + esc(homeName) + ': drive time not set">? min</span>';
        else badges += '<span class="min' + (m >= D.far ? ' far' : '') + '" title="From ' + esc(homeName) + '">' + m + ' min</span>';
      }
    }
    return '<span class="' + cls + '" title="' + esc(title) + '"><span class="av">' + initial(w.name) + '</span>' + esc(w.name) + ' ' + badges +
      '<button type="button" data-act="rm-worker" data-b="' + bi + '" data-l="' + li + '" data-w="' + wi + '" aria-label="Remove">&times;</button></span>';
  }

  function skillSelect(line, bi, li) {
    return '<select class="form-select form-select-sm" data-field="skill_id" data-b="' + bi + '" data-l="' + li + '" title="Skill this job needs">' +
      '<option value="">Any skill</option>' + (D.skills || []).map(function (s) {
        return '<option value="' + s.id + '"' + (line.skill_id === s.id ? ' selected' : '') + '>' + esc(s.name) + '</option>';
      }).join('') + '</select>';
  }

  function render() {
    greeting.value = state.greeting;
    empty.classList.toggle('d-none', state.blocks.length > 0);
    var opts = '<option value="">Other (type the name)</option>' + (D.places || []).map(function (p) {
      return '<option value="' + p.id + '">' + esc(p.name) + '</option>';
    }).join('');
    root.innerHTML = state.blocks.map(function (b, bi) {
      var people = 0;
      b.lines.forEach(function (l) { people += l.workers.length; });
      var lines = b.lines.map(function (l, li) {
        return '<div class="ws-line">' +
          '<div class="d-flex flex-wrap align-items-start gap-2 mb-2">' +
            '<div class="flex-grow-1">' + (l.workers.map(function (w, wi) { return chip(w, b, l, bi, li, wi); }).join('') ||
              '<span class="small text-muted">No people on this line yet.</span>') + '</div>' +
            '<button type="button" class="btn btn-outline-danger btn-sm ws-icon-btn" data-act="rm-line" data-b="' + bi + '" data-l="' + li + '" title="Remove line"><i class="bi bi-trash"></i></button>' +
          '</div>' +
          '<div class="row g-2">' +
            '<div class="col-12 col-md-4"><div class="input-group input-group-sm">' +
              '<input type="text" class="form-control" list="wsEmpList" placeholder="Add person or type a name" data-act="add-input" data-b="' + bi + '" data-l="' + li + '">' +
              '<button type="button" class="btn btn-outline-secondary" data-act="add-worker" data-b="' + bi + '" data-l="' + li + '">Add</button>' +
            '</div></div>' +
            '<div class="col-5 col-md-3">' + skillSelect(l, bi, li) + '</div>' +
            '<div class="col-7 col-md-5"><input type="text" class="form-control form-control-sm" maxlength="500" placeholder="Task, e.g. AC cleaning – Shop 01" value="' + esc(l.task) + '" data-field="task" data-b="' + bi + '" data-l="' + li + '"></div>' +
          '</div></div>';
      }).join('');
      var title = b.site_name || (b.place_id && placeById[b.place_id] ? placeById[b.place_id].name : 'New site');
      return '<div class="ws-block' + (collapsed[bi] ? ' collapsed' : '') + '">' +
        '<div class="ws-block-head">' +
          '<button type="button" class="ws-toggle" data-act="toggle" data-b="' + bi + '" title="Show / hide"><i class="bi bi-chevron-down"></i></button>' +
          '<div class="ws-block-num">' + (bi + 1) + '</div>' +
          '<div class="me-auto"><div class="ws-block-title">' + esc(title) + '</div>' +
            '<div class="ws-block-meta">' + people + ' ' + (people === 1 ? 'person' : 'people') + (b.time_text ? ' · ' + esc(b.time_text) : '') + '</div></div>' +
          '<div class="btn-group btn-group-sm">' +
            '<button type="button" class="btn btn-outline-secondary ws-icon-btn" data-act="up" data-b="' + bi + '" title="Move up"><i class="bi bi-arrow-up"></i></button>' +
            '<button type="button" class="btn btn-outline-secondary ws-icon-btn" data-act="down" data-b="' + bi + '" title="Move down"><i class="bi bi-arrow-down"></i></button>' +
            '<button type="button" class="btn btn-outline-danger ws-icon-btn" data-act="rm-block" data-b="' + bi + '" title="Remove site"><i class="bi bi-trash"></i></button>' +
          '</div>' +
        '</div>' +
        '<div class="ws-block-body">' +
          '<div class="row g-2 mt-1">' +
            '<div class="col-12 col-md-5"><select class="form-select form-select-sm" data-field="place_id" data-b="' + bi + '">' + opts + '</select></div>' +
            (b.place_id ? '' : '<div class="col-12 col-md-4"><input type="text" class="form-control form-control-sm" maxlength="150" placeholder="Site name" value="' + esc(b.site_name) + '" data-field="site_name" data-b="' + bi + '"></div>') +
            '<div class="col-12 col-md-3"><input type="text" class="form-control form-control-sm" maxlength="60" placeholder="Time (optional)" value="' + esc(b.time_text) + '" data-field="time_text" data-b="' + bi + '"></div>' +
          '</div>' +
          '<textarea class="form-control form-control-sm mt-2" rows="1" maxlength="2000" placeholder="Notes under the site name (optional)" data-field="notes" data-b="' + bi + '">' + esc(b.notes) + '</textarea>' +
          lines +
          '<button type="button" class="btn btn-link btn-sm px-0 mt-2" data-act="add-line" data-b="' + bi + '"><i class="bi bi-plus"></i> Add team / line</button>' +
        '</div>' +
      '</div>';
    }).join('');
    root.querySelectorAll('select[data-field="place_id"]').forEach(function (s) {
      var b = state.blocks[+s.dataset.b];
      s.value = b.place_id ? String(b.place_id) : '';
    });
  }

  function newBlock() {
    return { place_id: null, site_name: '', time_text: '', notes: '', lines: [{ task: '', skill_id: null, workers: [] }] };
  }

  function addWorker(bi, li, input) {
    var v = input.value.trim();
    if (!v) return;
    var line = state.blocks[bi].lines[li];
    var e = empByLabel[v.toLowerCase()];
    var w = e ? { employee_id: e.id, name: e.short || v } : { employee_id: null, name: v.slice(0, 150) };
    var dup = line.workers.some(function (x) { return w.employee_id ? x.employee_id === w.employee_id : (!x.employee_id && x.name.toLowerCase() === w.name.toLowerCase()); });
    if (!dup) line.workers.push(w);
    markDirty();
    render();
    var again = root.querySelector('input[data-act="add-input"][data-b="' + bi + '"][data-l="' + li + '"]');
    if (again) again.focus();
  }

  root.addEventListener('click', function (ev) {
    var t = ev.target.closest('[data-act]');
    if (!t || t.tagName === 'INPUT') return;
    var bi = +t.dataset.b, li = +t.dataset.l, act = t.dataset.act;
    var B = state.blocks;
    if (act === 'toggle') { collapsed[bi] = !collapsed[bi]; render(); return; }
    if (act === 'rm-worker') B[bi].lines[li].workers.splice(+t.dataset.w, 1);
    else if (act === 'rm-line') B[bi].lines.splice(li, 1);
    else if (act === 'add-line') B[bi].lines.push({ task: '', skill_id: null, workers: [] });
    else if (act === 'rm-block') { if (!confirm('Remove this site from the day?')) return; B.splice(bi, 1); collapsed = {}; }
    else if (act === 'up' && bi > 0) { B.splice(bi - 1, 0, B.splice(bi, 1)[0]); collapsed = {}; }
    else if (act === 'down' && bi < B.length - 1) { B.splice(bi + 1, 0, B.splice(bi, 1)[0]); collapsed = {}; }
    else if (act === 'add-worker') { addWorker(bi, li, root.querySelector('input[data-act="add-input"][data-b="' + bi + '"][data-l="' + li + '"]')); return; }
    else return;
    markDirty();
    render();
  });

  root.addEventListener('keydown', function (ev) {
    var t = ev.target;
    if (t.dataset && t.dataset.act === 'add-input' && ev.key === 'Enter') {
      ev.preventDefault();
      addWorker(+t.dataset.b, +t.dataset.l, t);
    }
  });

  root.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.dataset && t.dataset.act === 'add-input' && empByLabel[t.value.trim().toLowerCase()]) {
      addWorker(+t.dataset.b, +t.dataset.l, t);
      return;
    }
    if (t.dataset && t.dataset.field === 'place_id') {
      var b = state.blocks[+t.dataset.b];
      b.place_id = t.value ? +t.value : null;
      b.site_name = b.place_id ? placeById[b.place_id].name : '';
      markDirty();
      render();
      return;
    }
    if (t.dataset && t.dataset.field === 'skill_id') {
      state.blocks[+t.dataset.b].lines[+t.dataset.l].skill_id = t.value ? +t.value : null;
      markDirty();
      render();
    }
  });

  root.addEventListener('input', function (ev) {
    var t = ev.target, f = t.dataset && t.dataset.field;
    if (!f || f === 'place_id' || f === 'skill_id') return;
    var b = state.blocks[+t.dataset.b];
    if (f === 'task') b.lines[+t.dataset.l].task = t.value;
    else b[f] = t.value;
    markDirty();
  });

  greeting.addEventListener('input', function () { state.greeting = greeting.value; markDirty(); });

  function addBlock() { state.blocks.push(newBlock()); markDirty(); render(); root.lastElementChild.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  document.getElementById('wsAddBlock').addEventListener('click', addBlock);
  document.getElementById('wsAddBlock2').addEventListener('click', addBlock);

  var collapseAll = document.getElementById('wsCollapseAll');
  if (collapseAll) collapseAll.addEventListener('click', function () {
    var anyOpen = state.blocks.some(function (_, i) { return !collapsed[i]; });
    state.blocks.forEach(function (_, i) { collapsed[i] = anyOpen; });
    collapseAll.textContent = anyOpen ? 'Open all' : 'Close all';
    render();
  });

  function save() {
    document.getElementById('wsState').value = JSON.stringify(state);
    dirty = false;
    document.getElementById('wsSaveForm').submit();
  }
  document.getElementById('wsSave').addEventListener('click', save);
  document.getElementById('wsSave2').addEventListener('click', save);

  // "Swap them": exchange the people on two lines (tasks and skills stay with the site).
  document.querySelectorAll('.ws-apply-swap').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var a = btn.dataset.a.split(',').map(Number), b = btn.dataset.b.split(',').map(Number);
      var la = state.blocks[a[0]] && state.blocks[a[0]].lines[a[1]];
      var lb = state.blocks[b[0]] && state.blocks[b[0]].lines[b[1]];
      if (!la || !lb) return;
      var tmp = la.workers; la.workers = lb.workers; lb.workers = tmp;
      markDirty();
      render();
      var box = btn.closest('[data-insight]');
      if (box) box.innerHTML = '<span class="small text-success">Swapped. Press Save to keep it.</span>';
    });
  });

  var copyBtn = document.getElementById('wsCopy');
  if (copyBtn) copyBtn.addEventListener('click', function () {
    var text = document.getElementById('wsMsg').textContent;
    var done = function () { copyBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Copied'; setTimeout(function () { copyBtn.innerHTML = '<i class="bi bi-clipboard me-1"></i>Copy'; }, 1800); };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done);
    else {
      var ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); done(); } catch (e) {} document.body.removeChild(ta);
    }
  });

  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  render();
  if (dirty) markDirty();
})();
