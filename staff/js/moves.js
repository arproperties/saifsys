/**
 * Staff app — ARS. Today, Bookings (read only) and the move-in / move-out of a booking, over api/mobile/moves
 * (rules: modules/ars/includes/ars_staff_moves.php and ars_move_inspection.php):
 *
 *   List      bookings ready for move-in (confirmed, arriving soon) and move-outs coming up.
 *   Move      the checklist (tick, with a remark per item), photos, videos and notes.
 *   Submit    closes the inspection. Everything saved here is the saifsys move-in / move-out page itself,
 *             so the office sees each tick, photo and video the moment it is saved.
 *
 * Money, keys records and the deposit are not touched here.
 */
(function () {
  'use strict';

  var S = window.Staff;
  var esc = S.esc;
  var icon = S.icon;
  var button = S.button;
  var API_BASE = String(S.CFG.movesBase || '../api/mobile/moves').replace(/\/+$/, '');

  var T = {
    title: 'ARS',
    movesTitle: 'Move in / out',
    movesHint: function (n) { return n ? n + ' waiting' : 'Checklist, photos and videos'; },
    newTitle: 'New booking',
    newHint: 'Add a booking',
    create: 'Create booking',
    createdTitle: 'Booking created',
    createdHint: 'It is in saifsys now, as Pending. The office confirms it, and then it shows in Move in / out.',
    addAnother: 'Add another booking',
    total: 'Total',
    statusNames: { pending: 'Pending', confirmed: 'Confirmed', checked_in: 'In the building', checked_out: 'Checked out', completed: 'Completed', cancelled: 'Cancelled', expired: 'Expired' },
    none: 'No move-ins or move-outs are waiting.',
    pickTitle: 'Move out another unit',
    pickHint: 'A guest who is not in the list, for example one leaving early.',
    pickChoose: 'Choose the unit',
    pickLoading: 'Loading…',
    pickGo: 'Open the move-out',
    pickNone: 'No guest is checked in.',
    coTitle: 'Check the guest out',
    coDone: function (d, early) { return 'Checked out on ' + d + (early ? ' (early check-out)' : '') + '. The office finishes the rest.'; },
    coDate: 'Date the guest left',
    coKeys: 'Keys and cards that came back',
    coAck: 'Not everything was returned. I confirm the partial return.',
    coGo: 'Check the guest out',
    ciTitle: 'Move the guest in',
    ciDone: 'The guest is checked in. The office finishes the rest.',
    ciDate: 'Date the guest moves in',
    ciKeys: 'Keys and cards handed over',
    ciCard: 'Card / key no. or access code',
    ciGo: 'Hand over the keys and check the guest in',
    ciHint: 'Records the key handover and checks the guest in in saifsys. Payment is only checked here: the office confirms it.',
    coHint: 'Records the key return and checks the guest out in saifsys. The deposit and any charges stay with the office.',
    retry: 'Try again',
    moveIn: 'Move in',
    moveOut: 'Move out',
    notStarted: 'Not started',
    inProgress: function (d, t) { return d + ' of ' + t + ' done'; },
    submitted: 'Submitted',
    late: 'Late',
    checklist: 'Checklist',
    remark: 'Remark (optional)',
    photos: 'Photos',
    videos: 'Videos',
    camera: 'Take photo',
    gallery: 'Choose photos',
    record: 'Record video',
    notes: 'Notes',
    notesHint: 'Anything the office should know: damage, mess, missing items.',
    saveNotes: 'Save notes',
    notesSaved: 'Notes saved.',
    submit: 'Submit',
    submitSheet: { title: 'Submit this move?', body: 'The office will see it as done. You cannot change it after this.', confirm: 'Submit', cancel: 'Not yet' },
    submittedBy: function (n, at) { return 'Submitted by ' + n + (at ? ' · ' + at : ''); },
    requiredLeft: function (n) { return n + ' required ' + (n === 1 ? 'item' : 'items') + ' left to tick.'; },
    uploading: function (what) { return 'Sending ' + what + '… keep the app open.'; },
    photoSent: function (n) { return n === 1 ? 'Photo sent.' : n + ' photos sent.'; },
    videoSent: 'Video sent.',
    notVideo: 'Choose a video file.',
    deleteSheet: { title: 'Delete this?', body: 'It is removed from the booking.', confirm: 'Delete', cancel: 'Keep it' },
    generic: 'Something went wrong. Please try again.',
  };

  var state = {
    list: null,
    loadError: null,
    units: null,
    form: null,
    idFiles: [],
    idError: null,
    confirmState: '',
    gid: null,
    formError: null,
    formBusy: false,
    done: null,
    detail: null,      // the move open now
    detailKey: '',
    detailError: null,
    busy: '',          // text shown while a file is going up
    notes: null,       // notes being typed
  };

  function signedIn() { return !!S.token('moves'); }

  function api(path, opts) {
    opts = opts || {};
    opts.token = S.token('moves');
    return S.request(API_BASE + path, opts);
  }

  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function day(ymd) {
    if (!ymd) return '';
    var p = String(ymd).slice(0, 10).split('-');
    return Number(p[2]) + ' ' + MONTHS[Number(p[1]) - 1];
  }
  function stamp(dt) {
    if (!dt) return '';
    var t = String(dt).slice(11, 16);
    return day(dt) + (t ? ', ' + t : '');
  }
  function sizeLabel(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
  function movePath(m) { return '/moves/' + m.booking_id + '/' + m.type; }
  function keyOf(m) { return m.booking_id + ':' + m.type; }

  // -------------------------------------------------------------------------
  // Talking to the server
  // -------------------------------------------------------------------------

  function load() {
    if (!signedIn()) return Promise.resolve();
    return api('/start').then(function (r) {
      state.list = r.moves;
      state.loadError = null;
    }, function (e) {
      state.loadError = e.message || T.generic;
    }).then(S.render);
  }

  function loadPick() {
    state.pick = state.pick || { open: false, guests: null, sel: '' };
    return api('/pick-out').then(function (r) { state.pick.guests = r.guests; }, function (e) { state.pick.guests = []; fail(e); }).then(S.render);
  }

  function pickBlock() {
    var p = state.pick;
    var head = '<h2 class="h3 section-title mt-4">' + esc(T.pickTitle) + '</h2>';
    if (!p || !p.open) {
      return head + '<div class="card"><div class="secondary">' + esc(T.pickHint) + '</div><div class="mt-3">' + button(T.pickTitle, 'moves:pick-toggle', { variant: 'secondary' }) + '</div></div>';
    }
    var opts = [['', p.guests === null ? T.pickLoading : (p.guests.length ? T.pickChoose : T.pickNone)]].concat((p.guests || []).map(function (g) {
      return [String(g.booking_id), 'Unit ' + g.unit + (g.building ? ' · ' + g.building : '') + ' · ' + g.guest];
    }));
    return head + '<div class="card"><select class="field" id="pick-sel">' + opts.map(function (o) {
      return '<option value="' + esc(o[0]) + '"' + (String(p.sel) === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
    }).join('') + '</select><div class="mt-3">' + button(T.pickGo, 'moves:pick-go', { disabled: !p.sel }) + '</div></div>';
  }

  function loadUnits() {
    if (!signedIn()) return Promise.resolve();
    return api('/units').then(function (r) { state.units = r.units; }, function (e) { state.formError = e.message || T.generic; }).then(S.render);
  }

  function loadDetail(m) {
    state.detailError = null;
    return api(movePath(m)).then(function (d) {
      state.detail = d;
      state.detailKey = keyOf(m);
      state.notes = null;
      state.gid = null;
    }, function (e) {
      state.detailError = e.message || T.generic;
    }).then(S.render);
  }

  function refreshDetail() {
    var d = state.detail;
    return d ? loadDetail(d) : Promise.resolve();
  }

  function fail(e) { S.toast((e && e.message) || T.generic); }

  // -------------------------------------------------------------------------
  // Screens
  // -------------------------------------------------------------------------

  function statusPill(m) {
    var text, style;
    if (m.status === 'completed') { text = T.submitted; style = 'background:#DCFCE7;color:#166534'; }
    else if (m.status === 'in_progress') { text = T.inProgress(m.done, m.total); style = 'background:#FEF3C7;color:#92400E'; }
    else { text = T.notStarted; style = 'background:#E5E7EB;color:#374151'; }
    return '<span class="pill" style="' + style + '">' + esc(text) + '</span>';
  }

  function moveCard(m) {
    var kind = m.type === 'out' ? T.moveOut : T.moveIn;
    var sub = kind + ' · ' + day(m.date) + (m.late ? ' · ' + T.late : '');
    return '<button type="button" class="card row" data-key="m' + keyOf(m) + '" data-action="moves:open" data-booking="' + m.booking_id + '" data-type="' + m.type + '">' +
      '<span class="pur-icon">' + icon('box', 'lg') + '</span>' +
      '<span class="grow"><span class="h3" style="display:block">Unit ' + esc(m.unit) + (m.building ? ' · ' + esc(m.building) : '') + '</span>' +
      '<span class="secondary ellipsis" style="display:block">' + esc(m.guest) + '</span>' +
      '<span class="small ' + (m.late ? '' : 'muted') + '" style="display:block' + (m.late ? ';color:#B91C1C' : '') + '">' + esc(sub) + '</span></span>' +
      statusPill(m) + '</button>';
  }

  function renderMoves() {
    var body = '';
    if (state.list === null && !state.loadError) body += '<div class="skel mt-3" style="height:90px"></div><div class="skel" style="height:90px"></div>';
    if (state.loadError) {
      body += '<div class="card mt-3"><div class="body-lg">' + esc(state.loadError) + '</div><div class="mt-3">' + button(T.retry, 'moves:reload', { variant: 'secondary' }) + '</div></div>';
    }
    if (state.list) {
      var ins = state.list.filter(function (m) { return m.type === 'in'; });
      var outs = state.list.filter(function (m) { return m.type === 'out'; });
      if (!state.list.length) body += '<div class="card mt-3"><div class="body-lg secondary">' + esc(T.none) + '</div></div>';
      if (ins.length) body += '<h2 class="h3 section-title mt-3">' + esc(T.moveIn) + ' (' + ins.length + ')</h2>' + ins.map(moveCard).join('');
      if (outs.length) body += '<h2 class="h3 section-title mt-4">' + esc(T.moveOut) + ' (' + outs.length + ')</h2>' + outs.map(moveCard).join('');
      body += pickBlock();
    }
    return '<main class="screen">' + S.backBar('core:back', T.title) + '<h1 class="h1 mt-2">' + esc(T.movesTitle) + '</h1><div class="screen-body">' + body + '</div></main>';
  }

  // --- ARS home, Today, Bookings -----------------------------------------------

  function menuCard(view, title, hint, ic) {
    return '<button type="button" class="card row" data-key="menu-' + view + '" data-action="moves:menu" data-view="' + view + '">' +
      '<span class="pur-icon">' + icon(ic, 'lg') + '</span>' +
      '<span class="grow"><span class="h3" style="display:block">' + esc(title) + '</span><span class="secondary" style="display:block">' + esc(hint) + '</span></span>' +
      icon('chevron') + '</button>';
  }

  function renderHome() {
    var open = (state.list || []).filter(function (m) { return m.status !== 'completed'; }).length;
    var body = S.installCard() +
      menuCard('new', T.newTitle, T.newHint, 'plus') +
      menuCard('moves', T.movesTitle, T.movesHint(state.list ? open : 0), 'box');
    return '<main class="screen">' + S.topHeader(T.title) + '<div class="screen-body">' + body + '</div></main>';
  }

  // --- New booking form ---------------------------------------------------------

  function emptyForm() {
    return { guest_name: '', phone: '', email: '', unit_id: '', check_in: '', check_in_time: '15:00', check_out: '', check_out_time: '12:00',
      rate_type: 'nightly', rate: '', guests: '1', deposit: '', source: 'direct', notes: '',
      nationality: '', id_type: 'emirates_id', id_number: '', id_expiry: '' };
  }

  function fld(label, name, type, extra) {
    var f = state.form;
    return '<label class="small secondary mt-3" style="display:block" for="nb-' + name + '">' + esc(label) + '</label>' +
      '<input class="field" id="nb-' + name + '" type="' + (type || 'text') + '" value="' + esc(f[name]) + '" ' + (extra || '') + '>';
  }

  function selectFld(label, name, options) {
    var f = state.form;
    return '<label class="small secondary mt-3" style="display:block" for="nb-' + name + '">' + esc(label) + '</label>' +
      '<select class="field" id="nb-' + name + '">' + options.map(function (o) {
        return '<option value="' + esc(o[0]) + '"' + (String(f[name]) === String(o[0]) ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
      }).join('') + '</select>';
  }

  var ID_TYPES = [['emirates_id', 'Emirates ID'], ['passport', 'Passport'], ['visa', 'Visa'], ['driving_license', 'Driving license'], ['other', 'Other']];

  function uploadIdFiles(guestId, category, files) {
    return Promise.all(files.map(function (f) { return S.preparePhoto(f); })).then(function (list) {
      var form = new FormData();
      form.append('doc_category', category);
      list.forEach(function (x) { form.append('docs[]', x.blob, x.name); });
      return api('/guests/' + guestId + '/documents', { method: 'POST', form: form, timeout: 120000 });
    });
  }

  function idPhotoBlock(count, prefix) {
    return '<div class="row mt-2" style="gap:8px">' + button('ID photo - camera', 'moves:' + prefix + '-camera', { variant: 'secondary', icon: 'camera' }) +
      button('Gallery', 'moves:' + prefix + '-gallery', { variant: 'secondary', icon: 'gallery' }) + '</div>';
  }

  function money(n) { return 'AED ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

  function renderNew() {
    state.form = state.form || emptyForm();
    var f = state.form, d = state.done;
    if (d) {
      var done = '<div class="card" style="background:#DCFCE7;color:#166534"><div class="h2">' + esc(T.createdTitle) + '</div>' +
        '<div class="body-lg mt-2">' + esc(d.booking_number) + '</div><div class="mt-1">' + esc(T.total + ': ' + money(d.total)) + '</div>' +
        '<div class="small mt-2">' + esc(T.createdHint) + '</div></div>' +
        (state.idError ? '<div class="card mt-3" style="background:#FEE2E2;color:#991B1B">The booking is saved, but the ID photos did not upload: ' + esc(state.idError) + '<div class="mt-2">' + button('Send the ID photos again', 'moves:nb-id-retry') + '</div></div>' : '') +
        (state.confirmState === 'done' ? '<div class="card mt-3" style="background:#DCFCE7;color:#166534">Booking confirmed. It is posted to accounting and shows in Move in / out.</div>' :
          (d.can_confirm ? '<div class="mt-3">' + button('Confirm booking', 'moves:nb-confirm', { disabled: state.confirmState === 'busy', loading: state.confirmState === 'busy' }) + '</div>' : '')) +
        (state.confirmState && state.confirmState !== 'done' && state.confirmState !== 'busy' ? '<div class="card mt-3" style="background:#FEE2E2;color:#991B1B">' + esc(state.confirmState) + '</div>' : '') +
        '<div class="mt-3">' + button(T.addAnother, 'moves:nb-again') + '</div>';
      return '<main class="screen">' + S.backBar('core:back', T.title) + '<h1 class="h1 mt-2">' + esc(T.newTitle) + '</h1><div class="screen-body">' + done + '</div></main>';
    }
    var units = state.units;
    var unitOpts = [['', units === null ? 'Loading…' : 'Choose the unit']].concat((units || []).map(function (u) {
      return [u.id, u.unit + (u.building ? ' · ' + u.building : '')];
    }));
    var body = fld('Guest name', 'guest_name', 'text', 'maxlength="100" autocomplete="off"') +
      fld('Guest phone', 'phone', 'tel', 'maxlength="25" autocomplete="off"') +
      fld('Guest email (if any)', 'email', 'email', 'maxlength="150" autocomplete="off"') +
      '<h2 class="h3 section-title mt-4">Guest ID (optional)</h2>' +
      fld('Nationality', 'nationality', 'text', 'maxlength="100" autocomplete="off"') +
      selectFld('ID type', 'id_type', ID_TYPES) +
      fld('ID number', 'id_number', 'text', 'maxlength="100" autocomplete="off"' + (f.id_type === 'emirates_id' ? ' placeholder="784-xxxx-xxxxxxx-x"' : '')) +
      fld('ID expiry date (if known)', 'id_expiry', 'date') +
      '<div class="small secondary mt-3">ID photos: ' + state.idFiles.length + '</div>' +
      idPhotoBlock(state.idFiles.length, 'nb-id') +
      (state.idFiles.length ? '<div class="mt-2">' + button('Remove the ID photos', 'moves:nb-id-clear', { variant: 'secondary' }) + '</div>' : '') +
      '<h2 class="h3 section-title mt-4">Stay</h2>' +
      selectFld('Unit no.', 'unit_id', unitOpts) +
      '<div class="row" style="gap:8px"><div class="grow">' + fld('Check-in date', 'check_in', 'date') + '</div><div style="width:120px">' + fld('Time', 'check_in_time', 'time') + '</div></div>' +
      '<div class="row" style="gap:8px"><div class="grow">' + fld('Check-out date', 'check_out', 'date') + '</div><div style="width:120px">' + fld('Time', 'check_out_time', 'time') + '</div></div>' +
      selectFld('Rate type', 'rate_type', [['nightly', 'Nightly'], ['weekly', 'Weekly'], ['monthly', 'Monthly']]) +
      fld('Rate (AED)' + (f.rate_type === 'nightly' ? ' - blank = the unit rate' : ''), 'rate', 'number', 'inputmode="decimal" min="0" step="0.01"') +
      fld('No. of guests', 'guests', 'number', 'inputmode="numeric" min="1"') +
      fld('Security deposit (AED)', 'deposit', 'number', 'inputmode="decimal" min="0" step="0.01"') +
      selectFld('Source', 'source', [['direct', 'ARS Direct'], ['airbnb', 'Airbnb'], ['booking', 'Booking.com'], ['other', 'Other']]) +
      '<label class="small secondary mt-3" style="display:block" for="nb-notes">Notes</label>' +
      '<textarea class="field" id="nb-notes" rows="3" maxlength="500">' + esc(f.notes) + '</textarea>';
    if (state.formError) body += '<div class="card mt-3" style="background:#FEE2E2;color:#991B1B">' + esc(state.formError) + '</div>';
    var footer = '<div class="footer">' + button(T.create, 'moves:nb-create', { disabled: state.formBusy, loading: state.formBusy }) + '</div>';
    return '<main class="screen">' + S.backBar('core:back', T.title) + '<h1 class="h1 mt-2">' + esc(T.newTitle) + '</h1><div class="screen-body">' + body + '</div>' + footer + '</main>';
  }

  function itemRow(it, locked) {
    var tick = '<button type="button" class="bill-tick' + (it.done ? ' on' : '') + '"' + (locked ? ' disabled' : '') +
      ' data-action="moves:tick" data-id="' + it.id + '" role="checkbox" aria-checked="' + (it.done ? 'true' : 'false') + '">' + (it.done ? icon('tick') : '') + '</button>';
    var remark = locked
      ? (it.remarks ? '<div class="small secondary">' + esc(it.remarks) + '</div>' : '')
      : '<input class="field mv-remark" id="mv-rem-' + it.id + '" type="text" maxlength="1000" placeholder="' + esc(T.remark) + '" value="' + esc(it.remarks) + '" style="font-size:15px;padding:8px 10px;margin-top:6px">';
    var meta = it.done && it.by ? '<div class="small muted">' + esc(it.by + (it.at ? ' · ' + stamp(it.at) : '')) + '</div>' : '';
    return '<div class="card" data-key="i' + it.id + '"><div class="row" style="align-items:flex-start;gap:12px">' + tick +
      '<div class="grow"><div class="h3" style="display:block">' + esc(it.name) + (it.required ? '' : ' <span class="small muted">(optional)</span>') + '</div>' +
      (it.description ? '<div class="small secondary">' + esc(it.description) + '</div>' : '') + meta + remark + '</div></div></div>';
  }

  function mediaThumb(kind, f, locked) {
    var url = S.media(kind + '-' + f.id, function () { return api('/' + kind + 's/' + f.id, { raw: true, timeout: 60000 }); });
    var inner = kind === 'photo'
      ? (url ? '<img src="' + esc(url) + '" alt="" style="width:100%;height:100%;object-fit:cover">' : '<div class="skel" style="width:100%;height:100%"></div>')
      : '<span style="display:grid;place-items:center;height:100%;color:#fff">' + icon('video', 'lg') + '</span>';
    return '<div style="position:relative;width:96px;height:96px;border-radius:12px;overflow:hidden;background:#1F2937;flex:none" data-key="' + kind + f.id + '">' +
      '<button type="button" style="all:unset;display:block;width:100%;height:100%;cursor:pointer" data-action="moves:view" data-kind="' + kind + '" data-id="' + f.id + '">' + inner + '</button>' +
      (locked ? '' : '<button type="button" aria-label="Delete" style="position:absolute;top:4px;right:4px;width:26px;height:26px;border-radius:13px;border:0;background:rgba(0,0,0,.6);color:#fff" data-action="moves:delete" data-kind="' + kind + '" data-id="' + f.id + '">' + icon('close') + '</button>') +
      (kind === 'video' ? '<span class="small" style="position:absolute;left:6px;bottom:4px;color:#fff">' + esc(sizeLabel(f.size)) + '</span>' : '') + '</div>';
  }

  function checkoutCard(d) {
    var c = d.checkout;
    if (!c) return '';
    var head = '<h2 class="h3 section-title mt-4">' + esc(T.coTitle) + '</h2>';
    if (c.done) return head + '<div class="card" style="background:#DCFCE7;color:#166534">' + esc(T.coDone(c.actual ? day(c.actual) : '', c.early)) + '</div>';
    if (!c.can) return '';
    var co = state.co = state.co || { date: '', keys: {}, ack: false };
    var date = co.date || c.today;
    var h = head + '<div class="card"><div class="small secondary">' + esc(T.coHint) + '</div>' +
      '<label class="small secondary mt-3" style="display:block" for="co-date">' + esc(T.coDate) + '</label>' +
      '<input class="field" id="co-date" type="date" value="' + esc(date) + '" min="' + esc(c.check_in) + '" max="' + esc(c.today) + '">';
    if (c.needs_keys && c.keys.length) {
      h += '<div class="small secondary mt-3">' + esc(T.coKeys) + '</div>';
      c.keys.forEach(function (k) {
        var v = Object.prototype.hasOwnProperty.call(co.keys, k.id) ? co.keys[k.id] : (k.returned !== null ? k.returned : k.quantity);
        h += '<div class="row mt-2" style="gap:8px;align-items:center"><span class="grow">' + esc(k.label) + ' <span class="muted">(of ' + k.quantity + ')</span></span>' +
          '<input class="field" style="width:80px" id="co-key-' + k.id + '" type="number" inputmode="numeric" min="0" max="99" value="' + esc(v) + '"></div>';
      });
      var partial = c.keys.some(function (k) {
        var v = Object.prototype.hasOwnProperty.call(co.keys, k.id) ? co.keys[k.id] : (k.returned !== null ? k.returned : k.quantity);
        return Number(v) < k.quantity;
      });
      if (partial) h += '<label class="row mt-3" style="gap:8px;align-items:center"><input type="checkbox" id="co-ack"' + (co.ack ? ' checked' : '') + '> <span class="small">' + esc(T.coAck) + '</span></label>';
    }
    return h + '<div class="mt-3">' + button(T.coGo, 'moves:checkout', { disabled: !!state.busy }) + '</div></div>';
  }

  function checkinCard(d) {
    var c = d.checkin;
    if (!c) return '';
    var head = '<h2 class="h3 section-title mt-4">' + esc(T.ciTitle) + '</h2>';
    if (c.done) return head + '<div class="card" style="background:#DCFCE7;color:#166534">' + esc(T.ciDone) + '</div>';
    if (!c.can) return c.blocker ? head + '<div class="card" style="background:#FEF3C7;color:#92400E">' + esc(c.blocker) + '</div>' : '';
    var ci = state.ci = state.ci || { date: '', keys: {} };
    var h = head + '<div class="card"><div class="small secondary">' + esc(T.ciHint) + '</div>';
    if (c.needs_keys) {
      h += '<label class="small secondary mt-3" style="display:block" for="ci-date">' + esc(T.ciDate) + '</label>' +
        '<input class="field" id="ci-date" type="date" value="' + esc(ci.date || c.date) + '" max="' + esc(c.today) + '">';
      h += '<div class="small secondary mt-3">' + esc(T.ciKeys) + '</div>';
      c.keys.forEach(function (k) {
        var cur = ci.keys[k.id] || {};
        var qty = cur.qty !== undefined ? cur.qty : k.quantity;
        var card = cur.card !== undefined ? cur.card : k.card;
        h += '<div class="mt-2"><div class="small">' + esc(k.label) + '</div><div class="row" style="gap:8px">' +
          '<input class="field" style="width:80px" id="ci-qty-' + k.id + '" type="number" inputmode="numeric" min="0" max="99" value="' + esc(qty) + '">' +
          '<input class="field grow" id="ci-card-' + k.id + '" type="text" maxlength="255" placeholder="' + esc(T.ciCard) + '" value="' + esc(card) + '"></div></div>';
      });
    }
    return h + '<div class="mt-3">' + button(T.ciGo, 'moves:checkin', { disabled: !!state.busy }) + '</div></div>';
  }

  function renderMove(route) {
    var m = { booking_id: route.booking, type: route.type };
    var d = state.detail && state.detailKey === keyOf(m) ? state.detail : null;
    if (!d && !state.detailError && !renderMove.pending) {
      renderMove.pending = true;
      loadDetail(m).then(function () { renderMove.pending = false; });
    }
    var title = (route.type === 'out' ? T.moveOut : T.moveIn);
    if (!d) {
      var msg = state.detailError
        ? '<div class="card mt-3"><div class="body-lg">' + esc(state.detailError) + '</div><div class="mt-3">' + button(T.retry, 'moves:reload-move', { variant: 'secondary' }) + '</div></div>'
        : '<div class="skel mt-3" style="height:120px"></div>';
      return '<main class="screen">' + S.backBar('core:back', T.title) + '<h1 class="h1 mt-2">' + esc(title) + '</h1><div class="screen-body">' + msg + '</div></main>';
    }
    var locked = d.status === 'completed';
    var p = d.progress;
    var body = '<div class="card"><div class="h3">Unit ' + esc(d.unit) + (d.building ? ' · ' + esc(d.building) : '') + '</div>' +
      '<div class="secondary">' + esc(d.guest) + '</div><div class="small muted">' + esc(d.booking_number) + ' · ' + esc(day(d.date)) + ' · ' + esc(T.inProgress(p.done, p.total)) + '</div></div>';
    if (locked) body += '<div class="card mt-3" style="background:#DCFCE7;color:#166534">' + esc(T.submittedBy(d.completed_by || '', stamp(d.completed_at))) + '</div>';

    if (locked && d.type === 'out') body += checkoutCard(d);
    if (locked && d.type === 'in') body += checkinCard(d);

    body += guestIdCard(d, locked);

    body += '<h2 class="h3 section-title mt-4">' + esc(T.checklist) + '</h2>';
    body += d.items.map(function (it) { return itemRow(it, locked); }).join('');

    body += '<h2 class="h3 section-title mt-4">' + esc(T.photos) + ' (' + d.photos.length + ')</h2>';
    if (d.photos.length) body += '<div style="display:flex;flex-wrap:wrap;gap:8px">' + d.photos.map(function (f) { return mediaThumb('photo', f, locked); }).join('') + '</div>';
    if (!locked) {
      body += '<div class="row mt-2" style="gap:8px">' + button(T.camera, 'moves:photo-camera', { variant: 'secondary', icon: 'camera' }) +
        button(T.gallery, 'moves:photo-gallery', { variant: 'secondary', icon: 'gallery' }) + '</div>';
    }

    body += '<h2 class="h3 section-title mt-4">' + esc(T.videos) + ' (' + d.videos.length + ')</h2>';
    if (d.videos.length) body += '<div style="display:flex;flex-wrap:wrap;gap:8px">' + d.videos.map(function (f) { return mediaThumb('video', f, locked); }).join('') + '</div>';
    if (!locked) body += '<div class="mt-2">' + button(T.record, 'moves:video', { variant: 'secondary', icon: 'video' }) + '</div>';

    var notesText = state.notes !== null ? state.notes : d.notes;
    body += '<h2 class="h3 section-title mt-4">' + esc(T.notes) + '</h2>';
    if (locked) body += '<div class="card">' + (d.notes ? esc(d.notes) : '<span class="muted">—</span>') + '</div>';
    else {
      body += '<textarea class="field" id="mv-notes" maxlength="5000" placeholder="' + esc(T.notesHint) + '">' + esc(notesText) + '</textarea>' +
        '<div class="mt-2">' + button(T.saveNotes, 'moves:save-notes', { variant: 'secondary' }) + '</div>';
    }
    if (state.busy) body += '<div class="card mt-3" style="background:#FEF3C7;color:#92400E">' + esc(state.busy) + '</div>';

    var footer = locked ? '' : '<div class="footer">' + (p.required_left ? '<div class="small secondary" style="text-align:center;margin-bottom:8px">' + esc(T.requiredLeft(p.required_left)) + '</div>' : '') +
      button(T.submit, 'moves:submit', { disabled: !!state.busy }) + '</div>';
    return '<main class="screen">' + S.backBar('core:back', T.title) + '<h1 class="h1 mt-2">' + esc(title) + '</h1><div class="screen-body">' + body + '</div>' + footer + '</main>';
  }

  function render(route) {
    if (route.view === 'move') return renderMove(route);
    if (route.view === 'new') {
      if (state.units === null && !render.pendingUnits) { render.pendingUnits = true; loadUnits().then(function () { render.pendingUnits = false; }); }
      return renderNew();
    }
    if (route.view === 'moves') {
      if (state.list === null && !state.loadError && signedIn() && !render.pending) {
        render.pending = true;
        load().then(function () { render.pending = false; });
      }
      return renderMoves();
    }
    if (state.list === null && !state.loadError && !render.pending) { render.pending = true; load().then(function () { render.pending = false; }); }
    return renderHome();
  }

  // -------------------------------------------------------------------------
  // Doing things
  // -------------------------------------------------------------------------

  function itemById(id) {
    return state.detail ? state.detail.items.filter(function (i) { return i.id === id; })[0] : null;
  }

  function saveItem(it, done) {
    var d = state.detail;
    var remarks = (document.getElementById('mv-rem-' + it.id) || { value: it.remarks }).value;
    return api(movePath(d) + '/items/' + it.id, { method: 'POST', json: { done: done, remarks: remarks } }).then(function (r) {
      it.done = done;
      it.remarks = remarks;
      d.progress = r.progress;
      if (done) { it.by = (S.session() || { user: {} }).user.name || ''; it.at = ''; } else { it.by = ''; it.at = ''; }
      S.render();
    }, function (e) { fail(e); });
  }

  function gidValues(d) {
    var g = d.guest_doc, o = state.gid || {};
    var out = {};
    ['nationality', 'id_type', 'id_number', 'id_expiry'].forEach(function (k) { out[k] = Object.prototype.hasOwnProperty.call(o, k) ? o[k] : g[k]; });
    return out;
  }

  function guestIdCard(d, locked) {
    var g = d.guest_doc, v = gidValues(d);
    var ok = g.id_number && g.docs.length;
    var head = '<h2 class="h3 section-title mt-4">Guest ID ' + (ok ? '<span class="small" style="color:#166534">on file</span>' : '<span class="small muted">optional - not complete</span>') + '</h2>';
    var docs = g.docs.length ? '<div class="mt-2">' + g.docs.map(function (x) {
      return '<div class="row" style="gap:8px;align-items:center"><span class="grow small">' + esc(x.label + ' · ' + x.name) + '</span>' +
        (locked ? '' : '<button type="button" aria-label="Delete" style="all:unset;cursor:pointer;padding:4px" data-action="moves:gid-delete" data-id="' + x.id + '">' + icon('close') + '</button>') + '</div>';
    }).join('') + '</div>' : '<div class="small secondary mt-2">No ID photo yet.</div>';
    if (locked) {
      return head + '<div class="card"><div>' + esc((g.types[g.id_type] || '') + ' ' + g.id_number) + '</div><div class="small secondary">' +
        esc((g.nationality || '') + (g.id_expiry ? ' · expires ' + g.id_expiry : '')) + '</div>' + docs + '</div>';
    }
    var typeSel = '<select class="field" id="gid-id_type">' + ID_TYPES.map(function (o) {
      return '<option value="' + o[0] + '"' + (v.id_type === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
    }).join('') + '</select>';
    var inp = function (label, key, type) {
      return '<label class="small secondary mt-3" style="display:block" for="gid-' + key + '">' + esc(label) + '</label>' +
        '<input class="field" id="gid-' + key + '" type="' + type + '" maxlength="100" value="' + esc(v[key]) + '">';
    };
    return head + '<div class="card"><label class="small secondary" style="display:block" for="gid-id_type">ID type</label>' + typeSel +
      inp('ID number', 'id_number', 'text') + inp('Nationality', 'nationality', 'text') + inp('ID expiry date (if known)', 'id_expiry', 'date') +
      '<div class="mt-3">' + button('Save ID details', 'moves:gid-save', { variant: 'secondary' }) + '</div>' + docs +
      idPhotoBlock(g.docs.length, 'gid') + '</div>';
  }

  function sendGuestId(files) {
    var d = state.detail;
    if (!files.length) return;
    state.busy = T.uploading(files.length === 1 ? 'ID photo' : files.length + ' ID photos');
    S.render();
    var cat = gidValues(d).id_type || 'other';
    uploadIdFiles(d.guest_id, cat, files).then(function (r) { d.guest_doc = r.guest_doc; S.toast('ID photo saved.'); }).catch(fail)
      .then(function () { state.busy = ''; S.render(); });
  }

  function sendPhotos(files) {
    var d = state.detail;
    if (!files.length) return;
    state.busy = T.uploading(files.length === 1 ? 'photo' : files.length + ' photos');
    S.render();
    Promise.all(files.map(function (f) { return S.preparePhoto(f); })).then(function (list) {
      var form = new FormData();
      list.forEach(function (x) { form.append('photos[]', x.blob, x.name); });
      return api(movePath(d) + '/photos', { method: 'POST', form: form, timeout: 120000 }).then(function (r) { S.toast(T.photoSent(r.saved)); });
    }).catch(fail).then(function () { state.busy = ''; return refreshDetail(); });
  }

  function sendVideo(file) {
    var d = state.detail;
    var ext = S.extOf(file.name);
    if (file.type.indexOf('video/') !== 0 && ['mp4', 'mov', 'm4v', '3gp', 'webm'].indexOf(ext) === -1) { S.toast(T.notVideo); return; }
    var token = '';
    var chunk = 1048576;
    state.busy = T.uploading('video') + ' 0%';
    S.render();
    function tryChunk(offset, attempt) {
      var form = new FormData();
      form.append('token', token);
      form.append('offset', String(offset));
      form.append('chunk', file.slice(offset, offset + chunk), 'chunk.bin');
      return api(movePath(d) + '/videos/chunk', { method: 'POST', form: form, timeout: 60000, background: true }).catch(function (e) {
        if (attempt >= 4) throw e;
        return new Promise(function (ok) { setTimeout(ok, 1500 * (attempt + 1)); }).then(function () { return tryChunk(offset, attempt + 1); });
      });
    }
    function loop(offset) {
      if (offset >= file.size) return Promise.resolve();
      state.busy = T.uploading('video') + ' ' + Math.floor(offset * 100 / file.size) + '%';
      S.render();
      return tryChunk(offset, 0).then(function (r) { return loop(Math.max(offset + chunk, Number(r.received) || 0)); });
    }
    api(movePath(d) + '/videos/init', { method: 'POST', json: { name: file.name || ('video.' + (ext || 'mp4')), size: file.size } }).then(function (r) {
      token = r.token;
      chunk = Number(r.chunk_size) || chunk;
      return loop(0);
    }).then(function () {
      return api(movePath(d) + '/videos/finish', { method: 'POST', json: { token: token }, timeout: 120000 });
    }).then(function () { S.toast(T.videoSent); }).catch(function (e) {
      if (token) api(movePath(d) + '/videos/cancel', { method: 'POST', json: { token: token }, background: true }).catch(function () {});
      fail(e);
    }).then(function () { state.busy = ''; return refreshDetail(); });
  }

  function viewMedia(kind, id) {
    var url = S.media(kind + '-' + id, function () { return api('/' + kind + 's/' + id, { raw: true, timeout: 60000 }); });
    if (!url) { S.toast('Loading…'); return; }
    S.openViewer(kind === 'photo' ? '<img src="' + esc(url) + '" alt="">' : '<video src="' + esc(url) + '" controls playsinline style="max-width:100%;max-height:100%"></video>');
  }

  function action(name, el) {
    switch (name) {
      case 'reload': state.loadError = null; state.list = null; load(); S.render(); break;
      case 'menu': {
        var view = el.getAttribute('data-view');
        if (view === 'moves') { state.list = null; load(); }
        if (view === 'new') { state.form = state.form || emptyForm(); state.formError = null; state.done = null; }
        S.go({ app: 'moves', view: view });
        break;
      }
      case 'nb-create': {
        state.formBusy = true; state.formError = null; state.idError = null; S.render();
        api('/bookings', { method: 'POST', json: state.form, timeout: 60000 }).then(function (r) {
          var cat = state.form.id_type;
          state.done = r; state.form = emptyForm();
          state.list = null; load();
          if (!state.idFiles.length) return null;
          return uploadIdFiles(r.guest_id, cat, state.idFiles).then(function () { state.idFiles = []; }, function (e) {
            state.idError = (e && e.message) || T.generic; state.idCat = cat;
          });
        }, function (e) { state.formError = e.message || T.generic; })
          .then(function () { state.formBusy = false; S.render(); window.scrollTo(0, 0); });
        break;
      }
      case 'nb-confirm': {
        var dc = state.done;
        if (!dc || !dc.booking_id || state.confirmState === 'busy') break;
        S.sheet({
          title: 'Confirm this booking?', body: 'Booking ' + dc.booking_number + ' will be confirmed and posted to accounting, the same as the Confirm button on the website.', confirm: 'Confirm booking', cancel: T.deleteSheet.cancel,
          onConfirm: function () {
            state.confirmState = 'busy'; S.render();
            api('/bookings/' + dc.booking_id + '/confirm', { method: 'POST', json: {}, timeout: 60000 }).then(function () {
              state.confirmState = 'done'; state.list = null; load();
            }, function (e) { state.confirmState = (e && e.message) || T.generic; }).then(S.render);
          },
        });
        break;
      }
      case 'nb-id-retry': {
        var dn = state.done;
        if (!dn || !state.idFiles.length) break;
        state.idError = null; S.toast('Sending…'); 
        uploadIdFiles(dn.guest_id, state.idCat || 'other', state.idFiles).then(function () { state.idFiles = []; S.toast('ID photos saved.'); },
          function (e) { state.idError = (e && e.message) || T.generic; }).then(S.render);
        break;
      }
      case 'nb-id-camera': S.pickFiles('image/*', true, false).then(function (fs) { state.idFiles = state.idFiles.concat(fs); S.render(); }); break;
      case 'nb-id-gallery': S.pickFiles('image/*', false, true).then(function (fs) { state.idFiles = state.idFiles.concat(fs); S.render(); }); break;
      case 'nb-id-clear': state.idFiles = []; S.render(); break;
      case 'gid-camera': S.pickFiles('image/*', true, false).then(sendGuestId); break;
      case 'gid-gallery': S.pickFiles('image/*', false, true).then(sendGuestId); break;
      case 'gid-save': {
        var gd = state.detail;
        api('/guests/' + gd.guest_id, { method: 'POST', json: gidValues(gd) }).then(function (r) {
          gd.guest_doc = r.guest_doc; state.gid = null; S.toast('Guest ID saved.'); S.render();
        }, fail);
        break;
      }
      case 'gid-delete': {
        var gdd = state.detail, did = Number(el.getAttribute('data-id'));
        S.sheet({
          title: 'Delete this ID photo?', body: 'It is removed from the guest profile in saifsys.', confirm: T.deleteSheet.confirm, cancel: T.deleteSheet.cancel, danger: true,
          onConfirm: function () {
            api('/guests/' + gdd.guest_id + '/documents/' + did, { method: 'DELETE' }).then(function (r) { gdd.guest_doc = r.guest_doc; S.render(); }, fail);
          },
        });
        break;
      }
      case 'nb-again': state.done = null; state.formError = null; state.idError = null; state.idFiles = []; state.confirmState = ''; state.form = emptyForm(); S.render(); break;
      case 'open': {
        var m = { booking_id: Number(el.getAttribute('data-booking')), type: el.getAttribute('data-type') };
        state.detail = null; state.detailError = null; state.busy = ''; state.notes = null; state.gid = null;
        S.go({ app: 'moves', view: 'move', booking: m.booking_id, type: m.type });
        break;
      }
      case 'checkin': {
        var cc = state.detail && state.detail.checkin;
        if (!cc) break;
        var keysIn = {};
        (cc.keys || []).forEach(function (k) {
          var q = document.getElementById('ci-qty-' + k.id), cd2 = document.getElementById('ci-card-' + k.id);
          keysIn[k.id] = { qty: q ? q.value : k.quantity, card: cd2 ? cd2.value : k.card };
        });
        var dEl = document.getElementById('ci-date');
        state.busy = '…';
        S.render();
        api(movePath(state.detail) + '/checkin', { method: 'POST', json: { move_in_date: dEl ? dEl.value : '', keys: keysIn } }).then(function () {
          state.busy = ''; state.ci = null; S.toast('Checked in.'); state.list = null; refreshDetail(); load();
        }, function (e) { state.busy = ''; fail(e); S.render(); });
        break;
      }
      case 'checkout': {
        var cd = state.detail && state.detail.checkout;
        if (!cd) break;
        var co = state.co || { date: '', keys: {}, ack: false };
        var keys = {};
        (cd.keys || []).forEach(function (k) {
          var inp = document.getElementById('co-key-' + k.id);
          keys[k.id] = inp ? inp.value : (k.returned !== null ? k.returned : k.quantity);
        });
        var dateEl = document.getElementById('co-date');
        var ackEl = document.getElementById('co-ack');
        state.busy = '…';
        S.render();
        api(movePath(state.detail) + '/checkout', { method: 'POST', json: { move_out_date: dateEl ? dateEl.value : co.date, keys: keys, ack_partial: !!(ackEl && ackEl.checked) } }).then(function () {
          state.busy = ''; state.co = null; S.toast('Checked out.'); state.list = null; refreshDetail(); load();
        }, function (e) { state.busy = ''; state.co = { date: dateEl ? dateEl.value : '', keys: keys, ack: !!(ackEl && ackEl.checked) }; fail(e); S.render(); });
        break;
      }
      case 'pick-toggle':
        state.pick = state.pick || { open: false, guests: null, sel: '' };
        state.pick.open = true;
        if (state.pick.guests === null) loadPick(); else S.render();
        break;
      case 'pick-go': {
        var sel = state.pick && Number(state.pick.sel);
        if (!sel) break;
        state.detail = null; state.detailError = null; state.busy = ''; state.notes = null; state.gid = null;
        S.go({ app: 'moves', view: 'move', booking: sel, type: 'out' });
        break;
      }
      case 'tick': {
        var it = itemById(Number(el.getAttribute('data-id')));
        if (it) saveItem(it, !it.done);
        break;
      }
      case 'photo-camera': S.pickFiles('image/*', true, false).then(sendPhotos); break;
      case 'photo-gallery': S.pickFiles('image/*', false, true).then(sendPhotos); break;
      case 'video': S.pickFiles('video/*', true, false).then(function (f) { if (f[0]) sendVideo(f[0]); }); break;
      case 'view': viewMedia(el.getAttribute('data-kind'), Number(el.getAttribute('data-id'))); break;
      case 'delete': {
        var kind = el.getAttribute('data-kind'), id = Number(el.getAttribute('data-id'));
        S.sheet({
          title: T.deleteSheet.title, body: T.deleteSheet.body, confirm: T.deleteSheet.confirm, cancel: T.deleteSheet.cancel, danger: true,
          onConfirm: function () {
            api(movePath(state.detail) + '/' + kind + 's/' + id, { method: 'DELETE' }).then(refreshDetail, fail);
          },
        });
        break;
      }
      case 'save-notes': {
        var box = document.getElementById('mv-notes');
        var text = box ? box.value : '';
        api(movePath(state.detail) + '/notes', { method: 'POST', json: { notes: text } }).then(function () {
          state.detail.notes = text; state.notes = null; S.toast(T.notesSaved); S.render();
        }, fail);
        break;
      }
      case 'submit':
        S.sheet({
          title: T.submitSheet.title, body: T.submitSheet.body, confirm: T.submitSheet.confirm, cancel: T.submitSheet.cancel,
          onConfirm: function () {
            api(movePath(state.detail) + '/submit', { method: 'POST', json: {} }).then(function () {
              S.toast(T.submitted + '.');
              state.list = null;
              if (state.detail && (state.detail.type === 'out' || state.detail.type === 'in')) { refreshDetail(); load(); return; }
              S.go({ app: 'moves', view: 'moves' }, true);
              load();
            }, fail);
          },
        });
        break;
      default: return;
    }
  }

  function input(e) {
    var t = e.target;
    if (t.id === 'mv-notes') state.notes = t.value;
    if (t.id === 'pick-sel' && state.pick) { state.pick.sel = t.value; S.render(); return; }
    if (/^ci-/.test(t.id || '')) {
      var is = state.ci = state.ci || { date: '', keys: {} };
      if (t.id === 'ci-date') is.date = t.value;
      else { var ik = /^ci-(qty|card)-(\d+)$/.exec(t.id); if (ik) { is.keys[ik[2]] = is.keys[ik[2]] || {}; is.keys[ik[2]][ik[1]] = t.value; } }
      return;
    }
    if (/^co-/.test(t.id || '')) {
      var cs = state.co = state.co || { date: '', keys: {}, ack: false };
      if (t.id === 'co-date') cs.date = t.value;
      else if (t.id === 'co-ack') cs.ack = t.checked;
      else { var ck = /^co-key-(\d+)$/.exec(t.id); if (ck) { cs.keys[ck[1]] = t.value; if (e.type === 'change') S.render(); } }
      return;
    }
    var gi = /^gid-(\w+)$/.exec(t.id || '');
    if (gi) { state.gid = state.gid || {}; state.gid[gi[1]] = t.value; if (gi[1] === 'id_type') S.render(); return; }
    var nb = /^nb-(\w+)$/.exec(t.id || '');
    if (nb && state.form && Object.prototype.hasOwnProperty.call(state.form, nb[1])) {
      state.form[nb[1]] = t.value;
      if (state.formError) { state.formError = null; S.render(); }
      if (nb[1] === 'rate_type' || nb[1] === 'id_type') S.render();
    }
  }

  // A remark typed on an item is saved when the person leaves the box (only for an item already ticked, or on the next tick).
  function change(e) {
    if (/^(nb|gid|pick|co|ci)-/.test(e.target.id || '')) { input(e); return; }
    var m = /^mv-rem-(\d+)$/.exec(e.target.id || '');
    if (!m) return;
    var it = itemById(Number(m[1]));
    if (it && state.detail && state.detail.status !== 'completed') saveItem(it, it.done);
  }

  S.register('moves', {
    render: render,
    action: action,
    input: input,
    change: change,
    start: function () {
      if (!signedIn()) return;
      state.list = null;
      load();
    },
    beforeSignOut: function () {
      state.list = null; state.detail = null; state.notes = null; state.busy = ''; state.form = null; state.done = null; state.units = null; state.pick = null; state.co = null; state.ci = null;
    },
    tileStatus: function () {
      var open = (state.list || []).filter(function (m) { return m.status !== 'completed'; }).length;
      return open ? open + ' move' + (open === 1 ? '' : 's') + ' waiting' : null;
    },
  });
})();
