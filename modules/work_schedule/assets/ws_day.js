/* Daily Work Schedule — the day editor. Data comes from window.WS_DATA. */
(function () {
  'use strict';
  var D = window.WS_DATA || {};
  var state = { greeting: D.greeting || '', blocks: D.blocks || [] };
  var dirty = !!D.dirty;

  var empById = {}, empByLabel = {};
  (D.employees || []).forEach(function (e) { empById[e.id] = e; empByLabel[e.label.toLowerCase()] = e; });
  var placeById = {};
  (D.places || []).forEach(function (p) { placeById[p.id] = p; });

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
    var m = document.getElementById('wsMsg');
    if (m) m.style.opacity = '.45';
    var c = document.getElementById('wsCopy');
    if (c) c.disabled = true;
  }

  function chip(w, block, bi, li, wi) {
    var cls = 'ws-chip' + (w.employee_id ? '' : ' typed');
    var badge = '';
    if (w.employee_id) {
      var e = empById[w.employee_id];
      var home = e ? e.home : null;
      if (!home) {
        badge = '<span class="min unknown" title="Where they live is not set">home?</span>';
      } else if (block.place_id) {
        var m = minutes(home, block.place_id);
        var homeName = D.homeNames[home] || '';
        if (m === null) badge = '<span class="min unknown" title="From ' + esc(homeName) + ': drive time not set">? min</span>';
        else badge = '<span class="min' + (m >= D.far ? ' far' : '') + '" title="From ' + esc(homeName) + '">' + m + ' min</span>';
      }
    }
    var title = w.employee_id && empById[w.employee_id] ? empById[w.employee_id].label : 'Typed name (not in HR)';
    return '<span class="' + cls + '" title="' + esc(title) + '">' + esc(w.name) + ' ' + badge +
      '<button type="button" data-act="rm-worker" data-b="' + bi + '" data-l="' + li + '" data-w="' + wi + '" aria-label="Remove">&times;</button></span>';
  }

  function render() {
    greeting.value = state.greeting;
    empty.classList.toggle('d-none', state.blocks.length > 0);
    var opts = '<option value="">Other (type the name)</option>' + (D.places || []).map(function (p) {
      return '<option value="' + p.id + '">' + esc(p.name) + '</option>';
    }).join('');
    root.innerHTML = state.blocks.map(function (b, bi) {
      var lines = b.lines.map(function (l, li) {
        return '<div class="ws-line">' +
          '<div class="d-flex flex-wrap align-items-start gap-2 mb-2">' +
            '<div class="flex-grow-1">' + (l.workers.map(function (w, wi) { return chip(w, b, bi, li, wi); }).join('') ||
              '<span class="small text-muted">No people on this line yet.</span>') + '</div>' +
            '<button type="button" class="btn btn-outline-danger btn-sm ws-icon-btn" data-act="rm-line" data-b="' + bi + '" data-l="' + li + '" title="Remove line"><i class="bi bi-trash"></i></button>' +
          '</div>' +
          '<div class="row g-2">' +
            '<div class="col-12 col-md-5"><div class="input-group input-group-sm">' +
              '<input type="text" class="form-control" list="wsEmpList" placeholder="Add person (HR) or type a name" data-act="add-input" data-b="' + bi + '" data-l="' + li + '">' +
              '<button type="button" class="btn btn-outline-secondary" data-act="add-worker" data-b="' + bi + '" data-l="' + li + '">Add</button>' +
            '</div></div>' +
            '<div class="col-12 col-md-7"><input type="text" class="form-control form-control-sm" maxlength="500" placeholder="Task, e.g. AC cleaning – Shop 01" value="' + esc(l.task) + '" data-field="task" data-b="' + bi + '" data-l="' + li + '"></div>' +
          '</div></div>';
      }).join('');
      return '<div class="ws-block">' +
        '<div class="d-flex flex-wrap align-items-center gap-2">' +
          '<div class="ws-block-num">' + (bi + 1) + '</div>' +
          '<select class="form-select form-select-sm" style="max-width:240px" data-field="place_id" data-b="' + bi + '">' + opts + '</select>' +
          (b.place_id ? '' : '<input type="text" class="form-control form-control-sm" style="max-width:260px" maxlength="150" placeholder="Site name" value="' + esc(b.site_name) + '" data-field="site_name" data-b="' + bi + '">') +
          '<input type="text" class="form-control form-control-sm" style="max-width:170px" maxlength="60" placeholder="Time (optional)" value="' + esc(b.time_text) + '" data-field="time_text" data-b="' + bi + '">' +
          '<div class="ms-auto btn-group btn-group-sm">' +
            '<button type="button" class="btn btn-outline-secondary ws-icon-btn" data-act="up" data-b="' + bi + '" title="Move up"><i class="bi bi-arrow-up"></i></button>' +
            '<button type="button" class="btn btn-outline-secondary ws-icon-btn" data-act="down" data-b="' + bi + '" title="Move down"><i class="bi bi-arrow-down"></i></button>' +
            '<button type="button" class="btn btn-outline-danger ws-icon-btn" data-act="rm-block" data-b="' + bi + '" title="Remove site"><i class="bi bi-trash"></i></button>' +
          '</div>' +
        '</div>' +
        '<textarea class="form-control form-control-sm mt-2" rows="1" maxlength="2000" placeholder="Notes under the site name (optional)" data-field="notes" data-b="' + bi + '">' + esc(b.notes) + '</textarea>' +
        lines +
        '<button type="button" class="btn btn-link btn-sm px-0 mt-2" data-act="add-line" data-b="' + bi + '"><i class="bi bi-plus"></i> Add team / line</button>' +
      '</div>';
    }).join('');
    root.querySelectorAll('select[data-field="place_id"]').forEach(function (s) {
      var b = state.blocks[+s.dataset.b];
      s.value = b.place_id ? String(b.place_id) : '';
    });
  }

  function newBlock() {
    return { place_id: null, site_name: '', time_text: '', notes: '', lines: [{ task: '', workers: [] }] };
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
    if (act === 'rm-worker') B[bi].lines[li].workers.splice(+t.dataset.w, 1);
    else if (act === 'rm-line') B[bi].lines.splice(li, 1);
    else if (act === 'add-line') B[bi].lines.push({ task: '', workers: [] });
    else if (act === 'rm-block') { if (!confirm('Remove this site from the day?')) return; B.splice(bi, 1); }
    else if (act === 'up' && bi > 0) B.splice(bi - 1, 0, B.splice(bi, 1)[0]);
    else if (act === 'down' && bi < B.length - 1) B.splice(bi + 1, 0, B.splice(bi, 1)[0]);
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

  // Picking a name from the list adds it straight away.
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
    }
  });

  root.addEventListener('input', function (ev) {
    var t = ev.target, f = t.dataset && t.dataset.field;
    if (!f || f === 'place_id') return;
    var b = state.blocks[+t.dataset.b];
    if (f === 'task') b.lines[+t.dataset.l].task = t.value;
    else b[f] = t.value;
    markDirty();
  });

  greeting.addEventListener('input', function () { state.greeting = greeting.value; markDirty(); });

  function addBlock() { state.blocks.push(newBlock()); markDirty(); render(); root.lastElementChild.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  document.getElementById('wsAddBlock').addEventListener('click', addBlock);
  document.getElementById('wsAddBlock2').addEventListener('click', addBlock);

  function save() {
    document.getElementById('wsState').value = JSON.stringify(state);
    dirty = false;
    document.getElementById('wsSaveForm').submit();
  }
  document.getElementById('wsSave').addEventListener('click', save);
  document.getElementById('wsSave2').addEventListener('click', save);

  // "Swap them": exchange the people on two lines (tasks stay with the site).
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
