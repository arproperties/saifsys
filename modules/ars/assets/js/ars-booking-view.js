/**
 * ARS Booking Details — workspace tabs, payments, deposits, activity.
 * Loaded mid-page so it does not depend on shell pageScripts stashing.
 */
(function (window, document) {
  'use strict';

  if (window.__arsBookingViewReady) return;
  window.__arsBookingViewReady = true;

  var HASH_BY_TAB = {
    overview: 'ws-overview',
    money: 'ws-money',
    deposit: 'ws-deposit',
    extend: 'ws-extend',
    timeline: 'ws-activity',
    documents: 'ws-docs'
  };
  var TAB_BY_HASH = {
    '#ws-overview': 'overview',
    '#ws-money': 'money',
    '#ws-deposit': 'deposit',
    '#security-deposit': 'deposit',
    '#ws-extend': 'extend',
    '#extend-stay': 'extend',
    '#ws-activity': 'timeline',
    '#activity-center': 'timeline',
    '#ws-docs': 'documents',
    '#documents': 'documents'
  };

  var activityState = { filter: 'all', page: 1, loading: false, hasMore: false };

  function bookingId() {
    if (window.ARS_BOOKING_ID) return window.ARS_BOOKING_ID;
    var root = document.getElementById('ars-booking-view-root');
    if (root && root.getAttribute('data-booking-id')) {
      return parseInt(root.getAttribute('data-booking-id'), 10) || 0;
    }
    return 0;
  }

  function receiptAccountCatalog() {
    var root = document.getElementById('ars-booking-view-root');
    if (!root) return { cash: [], bank_transfer: [] };
    try {
      var raw = root.getAttribute('data-receipt-accounts') || '{}';
      var parsed = JSON.parse(raw);
      return {
        cash: parsed.cash || [],
        bank_transfer: parsed.bank_transfer || []
      };
    } catch (e) {
      return { cash: [], bank_transfer: [] };
    }
  }

  function receiptOptionsForMethod(method) {
    var cat = receiptAccountCatalog();
    var usesBank = method === 'bank_transfer' || method === 'card' || method === 'online' || method === 'cheque';
    return usesBank ? cat.bank_transfer : cat.cash;
  }

  function fillReceiptAccountSelect(selectEl, method, preferredCode) {
    if (!selectEl) return;
    var opts = receiptOptionsForMethod(method);
    var prev = preferredCode || selectEl.value || '';
    selectEl.innerHTML = '';
    var blank = document.createElement('option');
    blank.value = '';
    blank.textContent = opts.length ? 'Select account…' : 'No accounts configured';
    selectEl.appendChild(blank);
    opts.forEach(function (row) {
      var o = document.createElement('option');
      o.value = row.account_code;
      o.textContent = row.account_code + ' — ' + row.account_name;
      selectEl.appendChild(o);
    });
    if (prev) {
      selectEl.value = prev;
    }
    // Never leave the picker empty: an unselected account is the one thing that
    // silently refuses a save. Prefer the account this booking last used, then
    // simply the first available one.
    if (!selectEl.value) {
      var root = document.getElementById('ars-booking-view-root');
      var lastUsed = root ? root.getAttribute('data-last-receipt-account') || '' : '';
      if (lastUsed) {
        selectEl.value = lastUsed;
      }
    }
    if (!selectEl.value && opts.length) {
      selectEl.value = opts[0].account_code;
    }
  }

  function bindReceiptAccountPickers(scope) {
    var root = scope || document;
    var methods = root.querySelectorAll('[data-ars-receipt-method]');
    methods.forEach(function (methodEl) {
      if (methodEl._arsReceiptBound) return;
      methodEl._arsReceiptBound = true;
      var form = methodEl.closest('.modal-body') || methodEl.closest('form') || methodEl.parentElement;
      var accountEl = form ? form.querySelector('[data-ars-receipt-account]') : null;
      if (!accountEl) return;
      var sync = function () {
        fillReceiptAccountSelect(accountEl, methodEl.value || 'cash');
      };
      methodEl.addEventListener('change', sync);
      sync();
    });
  }

  function csrfToken() {
    if (window.ARS_CSRF) return window.ARS_CSRF;
    var meta = document.querySelector('meta[name="ars-csrf"]');
    return meta && meta.content ? meta.content : '';
  }

  // Going to an address that differs from the current one only by its #hash
  // does not reload the page, so a second save on the same tab would leave the
  // modal stuck. Force the reload in that case.
  function goTo(url) {
    var a = document.createElement('a');
    a.href = url;
    var samePage = a.href.split('#')[0] === location.href.split('#')[0];
    location.href = a.href;
    if (samePage) location.reload();
  }

  function showAlert(msg, type, modalAlertId) {
    type = type || 'danger';
    var icon =
      type === 'success'
        ? 'check-circle'
        : type === 'info'
          ? 'hourglass-split'
          : 'exclamation-triangle';
    var html =
      '<div class="alert alert-' +
      type +
      ' alert-dismissible fade show mb-3"><i class="bi bi-' +
      icon +
      ' me-2"></i>' +
      msg +
      '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    var modalEl = modalAlertId ? document.getElementById(modalAlertId) : null;
    if (modalEl) {
      modalEl.classList.remove('d-none');
      modalEl.innerHTML = html;
      return;
    }
    var openModal = document.querySelector('.modal.show .modal-body');
    if (openModal && type === 'danger') {
      var wrap = openModal.querySelector('[data-ars-modal-alert]');
      if (!wrap) {
        wrap = document.createElement('div');
        wrap.setAttribute('data-ars-modal-alert', '1');
        openModal.insertBefore(wrap, openModal.firstChild);
      }
      wrap.innerHTML = html;
      return;
    }
    var el = document.getElementById('actionAlert');
    if (!el) {
      window.alert(msg);
      return;
    }
    el.innerHTML = html;
    try {
      el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } catch (e) {}
  }

  function ajaxPost(action, extra) {
    var fd = new FormData();
    fd.append('action', action);
    fd.append('booking_id', String(bookingId()));
    fd.append('_csrf', csrfToken());
    if (extra) {
      Object.keys(extra).forEach(function (k) {
        fd.append(k, extra[k] == null ? '' : extra[k]);
      });
    }
    return fetch('ajax_booking_actions.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken()
      }
    }).then(function (r) {
      return r.text().then(function (text) {
        var data = null;
        try {
          data = text ? JSON.parse(text) : null;
        } catch (e) {
          data = null;
        }
        if (!data && text) {
          var start = text.indexOf('{');
          var end = text.lastIndexOf('}');
          if (start >= 0 && end > start) {
            try {
              data = JSON.parse(text.slice(start, end + 1));
            } catch (e2) {
              data = null;
            }
          }
        }
        if (!data || typeof data !== 'object') {
          throw new Error(
            r.status === 419
              ? 'Security token expired — please refresh the page and try again.'
              : r.status === 302 || r.status === 401
                ? 'Session expired — please refresh and login again.'
                : 'Server error (' + r.status + '). Please refresh and try again.'
          );
        }
        if (r.status === 419) {
          data.success = false;
          data.error = data.error || 'Security token expired — please refresh the page and try again.';
        }
        if (!r.ok && data.success !== false) {
          data.success = false;
          data.error = data.error || 'Request failed (' + r.status + ')';
        }
        return data;
      });
    });
  }

  function selectWorkspaceTab(id, updateHash) {
    if (updateHash === undefined) updateHash = true;
    var selected = document.querySelector('[data-ars-ws-tab="' + id + '"]');
    if (!selected) return;

    document.querySelectorAll('[data-ars-ws-tab]').forEach(function (btn) {
      var active = btn === selected;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    document.querySelectorAll('.ars-ws-panel').forEach(function (panel) {
      var active = panel.getAttribute('data-ars-ws-panel') === id;
      panel.classList.toggle('is-active', active);
      panel.style.display = active ? 'block' : 'none';
    });
    if (updateHash && HASH_BY_TAB[id]) {
      try {
        history.replaceState(null, '', '#' + HASH_BY_TAB[id]);
      } catch (e) {}
    }
  }

  function openWorkspaceTab(id, targetId) {
    selectWorkspaceTab(id, true);
    if (targetId) {
      window.setTimeout(function () {
        var el = document.getElementById(targetId);
        if (el && el.scrollIntoView) {
          el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      }, 0);
    }
  }

  function plannedCheckOut() {
    var root = document.getElementById('ars-booking-view-root');
    return root && root.getAttribute('data-planned-check-out')
      ? root.getAttribute('data-planned-check-out')
      : '';
  }

  function todayYmd() {
    var today = new Date();
    return today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
  }

  // What the chosen check-out date means, spelled out under the date box.
  function refreshCheckoutHint() {
    var dateEl = document.getElementById('checkoutDate');
    var hintEl = document.getElementById('checkoutDateHint');
    if (!dateEl || !hintEl) return;
    var planned = plannedCheckOut();
    var actual = dateEl.value;
    if (!actual) {
      hintEl.textContent = '';
      return;
    }
    var lines = [];
    if (planned !== '' && actual < planned) {
      lines.push('Early check-out: planned ' + planned + ', actual ' + actual + '. No stay money is refunded for unused nights.');
    } else if (planned !== '' && actual > planned) {
      lines.push('Later than the planned check-out (' + planned + '). Extra nights are not billed here; add them on the Extend tab first if they are owed.');
    }
    if (actual < todayYmd()) {
      lines.push('The cleaning work order is still made for today.');
    }
    lines.push('The security deposit is handled separately on the Deposit tab.');
    hintEl.textContent = lines.join(' ');
  }

  // Check Out asks for the date the guest actually left: staff are not always
  // there on the day, so it can be set back, but never into the future.
  function checkoutBooking() {
    var modalEl = document.getElementById('checkoutModal');
    var dateEl = document.getElementById('checkoutDate');
    if (!modalEl || !dateEl || !window.bootstrap || !window.bootstrap.Modal) {
      if (window.confirm('Check out this guest now?')) submitCheckout('');
      return;
    }
    var root = document.getElementById('ars-booking-view-root');
    var today = todayYmd();
    dateEl.max = today;
    dateEl.min = root ? root.getAttribute('data-check-in') || '' : '';
    dateEl.value = today;
    var alertEl = document.getElementById('checkoutModalAlert');
    if (alertEl) {
      alertEl.className = 'd-none';
      alertEl.innerHTML = '';
    }
    refreshCheckoutHint();
    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }

  function submitCheckout(actual) {
    var btns = document.querySelectorAll('[data-ars-action="checkout"], #checkoutConfirmBtn');
    btns.forEach(function (b) {
      b.disabled = true;
    });
    ajaxPost('checkout', { actual_check_out: actual })
      .then(function (d) {
        if (d.success) {
          var flash = d.is_early_checkout ? 'early_checkout' : 'checked_out';
          location.href = 'booking_view.php?id=' + bookingId() + '&flash=' + flash;
          return;
        }
        btns.forEach(function (b) {
          b.disabled = false;
        });
        showAlert(d.error || 'Check-out failed', 'danger', 'checkoutModalAlert');
      })
      .catch(function (err) {
        btns.forEach(function (b) {
          b.disabled = false;
        });
        showAlert(err && err.message ? err.message : 'Network error', 'danger', 'checkoutModalAlert');
      });
  }

  function initCheckoutModal() {
    var dateEl = document.getElementById('checkoutDate');
    if (dateEl) {
      dateEl.addEventListener('change', refreshCheckoutHint);
      dateEl.addEventListener('input', refreshCheckoutHint);
    }
    var btn = document.getElementById('checkoutConfirmBtn');
    if (btn) {
      btn.addEventListener('click', function () {
        if (!dateEl || !dateEl.value) {
          showAlert('Choose the check-out date.', 'danger', 'checkoutModalAlert');
          return;
        }
        submitCheckout(dateEl.value);
      });
    }
  }

  function bookingAction(action) {
    if (action === 'checkout') {
      checkoutBooking();
      return;
    }
    ajaxPost(action)
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Action failed', 'danger');
      })
      .catch(function (err) {
        showAlert(err && err.message ? err.message : 'Network error', 'danger');
      });
  }

  function confirmBooking() {
    if (
      !window.confirm(
        'Confirm this booking?\n\nThis will:\n- Lock the stay dates\n- Post the stay revenue journal (AR / Revenue / VAT)\n\nContinue?'
      )
    ) {
      return;
    }
    var btns = document.querySelectorAll('[data-ars-action="confirm"]');
    btns.forEach(function (b) {
      b.disabled = true;
    });
    ajaxPost('confirm')
      .then(function (d) {
        if (d.success) {
          location.href = 'booking_view.php?id=' + bookingId() + '&flash=booking_confirmed';
          return;
        }
        btns.forEach(function (b) {
          b.disabled = false;
        });
        showAlert(d.error || 'Confirm failed', 'danger');
      })
      .catch(function (err) {
        btns.forEach(function (b) {
          b.disabled = false;
        });
        showAlert(err && err.message ? err.message : 'Network error', 'danger');
      });
  }

  function addCharge() {
    ajaxPost('add_charge', {
      charge_type: document.getElementById('chargeType').value,
      description: document.getElementById('chargeDesc').value,
      quantity: document.getElementById('chargeQty').value,
      unit_price: document.getElementById('chargePrice').value
    })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function (err) {
        showAlert(err && err.message ? err.message : 'Network error', 'danger');
      });
  }

  function markLinkPaid(paymentId) {
    if (!window.confirm('Mark this payment link as paid?')) return;
    ajaxPost('mark_link_paid', { payment_id: paymentId })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  function voidBooking(bookingNumber) {
    var reason = window.prompt(
      'Void ' + bookingNumber + ' as a wrong entry?\n\n' +
      '- All its payments are removed (journals reversed)\n' +
      '- Its invoices are voided (revenue journals reversed)\n' +
      '- The booking is marked cancelled; the guest is not notified\n\n' +
      'Reason (required):'
    );
    if (reason === null) return;
    reason = reason.trim();
    if (!reason) {
      showAlert('A reason is required to void a booking.', 'danger');
      return;
    }
    ajaxPost('void_booking', { reason: reason })
      .then(function (d) {
        if (d.success) {
          location.reload();
          return;
        }
        showAlert(d.error || 'Void failed', 'danger');
      })
      .catch(function (err) {
        showAlert(err && err.message ? err.message : 'Network error', 'danger');
      });
  }

  function deletePayment(paymentId, amountLabel) {
    var reason = window.prompt('Delete payment #' + paymentId + ' (AED ' + amountLabel + ')?\n\nIts journal is reversed and the amount goes back onto the invoices.\n\nReason (required):');
    if (reason === null) return;
    reason = reason.trim();
    if (!reason) {
      showAlert('A reason is required to delete a payment.', 'danger');
      return;
    }
    ajaxPost('delete_payment', { payment_id: paymentId, reason: reason })
      .then(function (d) {
        if (d.success) {
          location.reload();
          return;
        }
        showAlert(d.error || 'Delete failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  // A billed extension shows on the Payments table as a line, not a saved
  // payment. Its attach and edit buttons open the payment form filled in for
  // that line; its delete reverses the extension invoice.
  function initExtensionLineActions() {
    document.addEventListener('click', function (e) {
      if (!e.target.closest) return;
      var pay = e.target.closest('[data-ars-ext-line-pay]');
      if (pay) {
        e.preventDefault();
        var modalEl = document.getElementById('addPaymentModal');
        if (!modalEl || !window.bootstrap) return;
        setPayMode('full');
        var set = function (id, v) { var el = document.getElementById(id); if (el) el.value = v == null ? '' : v; };
        set('payTotalAmount', pay.getAttribute('data-total'));
        set('payAmount', pay.getAttribute('data-amount'));
        var notesEl = document.getElementById('payNotes');
        if (notesEl && !notesEl.value) notesEl.value = pay.getAttribute('data-label') || '';
        if (pay.getAttribute('data-ars-ext-line-pay') === 'evidence') {
          modalEl.addEventListener('shown.bs.modal', function () {
            var fileEl = document.getElementById('payEvidenceFile');
            if (fileEl) {
              fileEl.scrollIntoView({ block: 'center' });
              fileEl.focus();
            }
          }, { once: true });
        }
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        return;
      }
      var del = e.target.closest('[data-ars-ext-line-delete]');
      if (!del) return;
      e.preventDefault();
      var reason = window.prompt('Delete this extension charge (AED ' + del.getAttribute('data-total') + ')?\n\nIts invoice is reversed and the period goes back to "Not billed" on the Extend tab.\n\nReason (required):');
      if (reason === null) return;
      reason = reason.trim();
      if (!reason) {
        showAlert('A reason is required to delete an extension charge.', 'danger');
        return;
      }
      del.disabled = true;
      ajaxPost('delete_extension_bill', { document_id: del.getAttribute('data-ars-ext-line-delete'), reason: reason })
        .then(function (d) {
          if (d.success) {
            location.reload();
            return;
          }
          del.disabled = false;
          showAlert(d.error || 'Delete failed', 'danger');
        })
        .catch(function () {
          del.disabled = false;
          showAlert('Network error', 'danger');
        });
    });
  }

  function initEditPaymentModal() {
    var modalEl = document.getElementById('editPaymentModal');
    if (!modalEl) return;
    var busy = false;
    var val = function (id) { return (document.getElementById(id) || {}).value || ''; };
    var set = function (id, v) { var el = document.getElementById(id); if (el) el.value = v == null ? '' : v; };

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-ars-pay-edit]') : null;
      if (!btn) return;
      set('editPayId', btn.getAttribute('data-ars-pay-edit'));
      document.getElementById('editPayIdLabel').textContent = '#' + btn.getAttribute('data-ars-pay-edit');
      set('editPayAmount', btn.getAttribute('data-amount'));
      set('editPayTotalAmount', btn.getAttribute('data-total'));
      set('editPayMethod', btn.getAttribute('data-method'));
      fillReceiptAccountSelect(document.getElementById('editPayReceiptAccount'), btn.getAttribute('data-method'), btn.getAttribute('data-account'));
      set('editPayDate', btn.getAttribute('data-date'));
      set('editPayRef', btn.getAttribute('data-reference'));
      set('editPayNotes', btn.getAttribute('data-notes'));
      var alertEl = document.getElementById('editPayModalAlert');
      if (alertEl) { alertEl.classList.add('d-none'); alertEl.innerHTML = ''; }
      if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });

    var saveBtn = document.getElementById('editPaySaveBtn');
    if (!saveBtn) return;
    saveBtn.addEventListener('click', function () {
      if (busy) return;
      // Zero received is allowed here too, same as the Record dialog.
      if (!val('editPayReceiptAccount')) {
        showAlert('Select the RE cash or bank GL account.', 'danger', 'editPayModalAlert');
        return;
      }
      if (!val('editPayDate')) {
        showAlert('Choose a date.', 'danger', 'editPayModalAlert');
        return;
      }
      busy = true;
      saveBtn.disabled = true;
      ajaxPost('edit_payment', {
        payment_id: val('editPayId'),
        amount: val('editPayAmount') !== '' ? val('editPayAmount') : '0',
        total_amount: val('editPayTotalAmount'),
        payment_method: val('editPayMethod'),
        receipt_account_code: val('editPayReceiptAccount'),
        payment_date: val('editPayDate'),
        reference_number: val('editPayRef'),
        notes: val('editPayNotes')
      })
        .then(function (d) {
          if (d.success) {
            location.reload();
            return;
          }
          busy = false;
          saveBtn.disabled = false;
          showAlert(d.error || 'Save failed', 'danger', 'editPayModalAlert');
        })
        .catch(function (err) {
          busy = false;
          saveBtn.disabled = false;
          showAlert(err && err.message ? err.message : 'Network error', 'danger', 'editPayModalAlert');
        });
    });
  }

  function toggleLinkStatus() {
    var link = document.getElementById('payLink');
    var status = document.getElementById('payLinkStatus');
    if (!status) return;
    status.disabled = !(link && link.value && link.value.trim());
  }

  // Same limits the server enforces in ars_booking_attachment_upload(); checked
  // here too so a bad file is caught before a payment is posted.
  var EVIDENCE_EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt'];

  function evidenceFileError(file) {
    if (!file) return '';
    var ext = String(file.name || '').split('.').pop().toLowerCase();
    if (EVIDENCE_EXTS.indexOf(ext) === -1) {
      return 'Evidence file type not allowed. Use PDF, an image, Office or text.';
    }
    if (!file.size || file.size > 10 * 1024 * 1024) {
      return 'Evidence file must be under 10 MB.';
    }
    return '';
  }

  function escHtml(v) {
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function uploadPaymentEvidence(paymentId, file) {
    var fd = new FormData();
    fd.append('action', 'upload_attachment');
    fd.append('booking_id', String(bookingId()));
    fd.append('_csrf', csrfToken());
    fd.append('payment_id', String(paymentId));
    fd.append('doc_category', 'payment_receipt');
    fd.append('file', file);
    return fetch('ajax_booking_actions.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken()
      }
    }).then(function (r) {
      return r.json();
    });
  }

  var paymentBusy = false;

  // The Record button carries no arming or timing restrictions. It is disabled
  // only while a save is actually in flight, so one click cannot post the same
  // payment twice.
  function setPaymentBusy(busy) {
    paymentBusy = !!busy;
    var btn = document.getElementById('payRecordBtn')
      || document.querySelector('#addPaymentModal [data-ars-action="record-payment"]');
    if (btn) {
      btn.disabled = paymentBusy;
    }
  }

  function recordPayment() {
    if (paymentBusy) return;
    var amountEl = document.getElementById('payAmount');
    // Zero is allowed: it records a line that carries a Total amount with
    // nothing received against it yet.
    var amount = amountEl ? parseFloat(amountEl.value) : 0;
    if (isNaN(amount)) amount = 0;
    var method = (document.getElementById('payMethod') || {}).value || 'cash';
    var receiptAccount = (document.getElementById('payReceiptAccount') || {}).value || '';
    if (!receiptAccount) {
      showAlert('Select the RE cash or bank GL account.', 'danger', 'payModalAlert');
      return;
    }
    var payDate = (document.getElementById('payDate') || {}).value || '';
    var evidenceInput = document.getElementById('payEvidenceFile');
    var evidenceFile = evidenceInput && evidenceInput.files ? evidenceInput.files[0] : null;
    var evidenceErr = evidenceFileError(evidenceFile);
    if (evidenceErr) {
      showAlert(escHtml(evidenceErr), 'danger', 'payModalAlert');
      return;
    }
    // Taking more than the booking still owes is allowed — the adapter reclasses
    // the excess into guest credit — but say so plainly before it happens.
    var root = document.getElementById('ars-booking-view-root');
    var openBalance = root ? parseFloat(root.getAttribute('data-open-balance') || '0') : NaN;
    var overpayNote = '';
    if (!isNaN(openBalance) && amount > openBalance + 0.01) {
      var excess = amount - Math.max(openBalance, 0);
      overpayNote =
        '\n\nThis is AED ' +
        excess.toFixed(2) +
        ' more than the open balance of AED ' +
        Math.max(openBalance, 0).toFixed(2) +
        '.\nThe extra AED ' +
        excess.toFixed(2) +
        ' will be booked as guest credit, not as invoice payment.';
    }
    if (payMode() === 'monthly' && !(parseFloat((document.getElementById('payMonthlyAmount') || {}).value) > 0)) {
      showAlert('Enter the monthly amount.', 'danger', 'payModalAlert');
      return;
    }
    if (
      !window.confirm(
        (payMode() === 'monthly'
          ? 'Monthly plan: AED ' + parseFloat(document.getElementById('payMonthlyAmount').value).toFixed(2) + ' per month.\n'
          : '')
          + 'Record stay payment of AED ' + amount.toFixed(2) + ' (' + method + ')'
          + ' to ' + receiptAccount
          + (payDate ? ' on ' + payDate : '')
          + '?\n\nThis posts a cash/bank journal on the Real Estate company and financially locks the booking.'
          + overpayNote
      )
    ) {
      return;
    }
    setPaymentBusy(true);
    var totalEl = document.getElementById('payTotalAmount');
    var monthly = payMode() === 'monthly';
    ajaxPost('record_payment', {
      amount: amountEl && amountEl.value !== '' ? amountEl.value : '0',
      // Monthly hides the Total field; the row takes the same default the Full
      // tab opens on, so a plan never adds the stay total in twice.
      total_amount: monthly
        ? ((document.getElementById('ars-booking-view-root') || { getAttribute: function () { return ''; } }).getAttribute('data-pay-total-default') || '')
        : (totalEl ? totalEl.value : ''),
      plan_mode: monthly ? 'monthly' : 'full',
      monthly_amount: monthly ? ((document.getElementById('payMonthlyAmount') || {}).value || '') : '',
      payment_method: method,
      receipt_account_code: receiptAccount,
      payment_date: payDate,
      reference_number: (document.getElementById('payRef') || {}).value || '',
      payment_link_url: (document.getElementById('payLink') || {}).value || '',
      payment_link_status: (document.getElementById('payLinkStatus') || {}).value || 'paid',
      notes: (document.getElementById('payNotes') || {}).value || ''
    })
      .then(function (d) {
        if (d.success) {
          var done = function (flash) {
            goTo('booking_view.php?id=' + bookingId() + '&flash=' + flash + '#ws-money');
          };
          if (!evidenceFile || !d.payment_id) {
            done('payment_recorded');
            return;
          }
          // The payment is already posted at this point. A failed upload must
          // say so, never pass as a clean save.
          showAlert('Payment recorded. Uploading evidence…', 'info', 'payModalAlert');
          uploadPaymentEvidence(d.payment_id, evidenceFile)
            .then(function (u) {
              if (u && u.success) {
                done('payment_recorded');
                return;
              }
              window.alert('Payment recorded, but the evidence file did not upload:\n' + ((u && u.error) || 'Upload failed'));
              done('payment_evidence_failed');
            })
            .catch(function () {
              window.alert('Payment recorded, but the evidence file did not upload (network error).');
              done('payment_evidence_failed');
            });
          return;
        }
        setPaymentBusy(false);
        showAlert(d.error || 'Payment failed', 'danger', 'payModalAlert');
      })
      .catch(function (err) {
        setPaymentBusy(false);
        showAlert(err && err.message ? err.message : 'Network error', 'danger', 'payModalAlert');
      });
  }

  // --- Full / Monthly payment tabs -------------------------------------------
  // Mirrors ars_payment_plan_schedule() in includes/ars_payment_plan.php so the
  // preview shows exactly the months the page will show after saving.

  function payMode() {
    var active = document.querySelector('#addPaymentModal [data-pay-mode].active');
    return active ? active.getAttribute('data-pay-mode') : 'full';
  }

  function planDueDates(checkIn, checkOut) {
    checkIn = String(checkIn || '').slice(0, 10);
    checkOut = String(checkOut || '').slice(0, 10);
    if (!checkIn) return [];
    if (!checkOut || checkOut <= checkIn) return [checkIn];
    var p = checkIn.split('-').map(Number);
    var out = [];
    for (var n = 0; n < 120; n++) {
      var mIdx = p[1] - 1 + n;
      var yy = p[0] + Math.floor(mIdx / 12);
      var mm = (mIdx % 12) + 1;
      var dim = new Date(yy, mm, 0).getDate();
      var due = yy + '-' + String(mm).padStart(2, '0') + '-' + String(Math.min(p[2], dim)).padStart(2, '0');
      if (due >= checkOut) break;
      out.push(due);
    }
    return out;
  }

  function planSchedule(monthly, checkIn, checkOut, stayTotal, balance, today) {
    var dates = planDueDates(checkIn, checkOut);
    if (!dates.length) dates = [today];
    var received = Math.max(0, stayTotal - Math.max(0, balance));
    var allocated = 0;
    var rows = [];
    dates.forEach(function (due, i) {
      var left = Math.round((stayTotal - allocated) * 100) / 100;
      var amount = i === dates.length - 1 ? left : Math.min(monthly, left);
      amount = Math.max(0, Math.round(amount * 100) / 100);
      allocated += amount;
      if (amount <= 0.009 && i !== 0) return;
      var paid = Math.min(amount, received);
      received = Math.round((received - paid) * 100) / 100;
      var unpaid = Math.round((amount - paid) * 100) / 100;
      var state = unpaid <= 0.009 ? 'paid' : due < today ? 'overdue' : due === today ? 'due' : 'upcoming';
      rows.push({ due: due, amount: amount, unpaid: Math.max(0, unpaid), state: state });
    });
    return rows;
  }

  function fmtPlanDate(ymd) {
    var d = new Date(ymd + 'T00:00:00');
    return isNaN(d) ? ymd : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
  }

  function renderPlanPreview() {
    var box = document.getElementById('payPlanPreview');
    var root = document.getElementById('ars-booking-view-root');
    if (!box || !root) return null;
    var monthly = parseFloat((document.getElementById('payMonthlyAmount') || {}).value);
    if (!(monthly > 0)) {
      box.innerHTML = '';
      return null;
    }
    // A saved plan is listed exactly as the page worked it out — including the
    // office's own corrections — and each month can be edited. While a new
    // monthly amount is being typed it is only a preview, so no pencils.
    var saved = planSavedRows(box, monthly);
    var rows = saved || planSchedule(
      monthly,
      root.getAttribute('data-check-in'),
      root.getAttribute('data-check-out'),
      parseFloat(root.getAttribute('data-stay-total') || '0'),
      parseFloat(root.getAttribute('data-open-balance') || '0'),
      root.getAttribute('data-today') || new Date().toISOString().slice(0, 10)
    );
    box.innerHTML = rows
      .map(function (r, i) {
        return '<div class="d-flex justify-content-between align-items-center py-1' + (i ? ' border-top' : '') + '" data-plan-row="' + i + '">'
          + '<span>' + escHtml(fmtPlanDate(r.due)) + (r.edited ? ' <span class="text-muted" title="Edited by hand">&middot; edited</span>' : '') + '</span>'
          + '<span class="d-flex align-items-center gap-2"><span class="ars-tabular">AED ' + r.amount.toFixed(2) + '</span>'
          + '<span class="badge ' + planTones[r.state] + '">' + planLabels[r.state] + '</span>'
          + (saved ? '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1" data-ars-plan-edit="' + i + '" title="Edit this month" aria-label="Edit this month"><i class="bi bi-pencil"></i></button>' : '')
          + '</span></div>';
      })
      .join('');
    planRowsShown = saved;
    return rows;
  }

  var planLabels = { paid: 'Paid', due: 'Due today', overdue: 'Overdue', upcoming: 'Not due yet', after_checkout: 'After check-out' };
  var planTones = { paid: 'bg-success', due: 'bg-warning text-dark', overdue: 'bg-danger', upcoming: 'bg-light text-muted border', after_checkout: 'bg-secondary' };
  // The saved plan's rows as currently listed, or null while previewing.
  var planRowsShown = null;

  function planSavedRows(box, monthly) {
    var savedMonthly = parseFloat(box.getAttribute('data-plan-monthly') || '');
    if (!(savedMonthly > 0) || Math.abs(savedMonthly - monthly) > 0.004) return null;
    try {
      var rows = JSON.parse(box.getAttribute('data-plan-rows') || '[]');
      return rows.length ? rows : null;
    } catch (e) {
      return null;
    }
  }

  // Turn one listed month into a small form: date, amount, status. "Automatic"
  // hands the status back to the plan; Reset hands the whole month back.
  function editPlanRow(index) {
    var box = document.getElementById('payPlanPreview');
    var r = planRowsShown && planRowsShown[index];
    var rowEl = box && box.querySelector('[data-plan-row="' + index + '"]');
    if (!r || !rowEl) return;
    var options = '<option value="">Automatic' + (r.pinStatus ? '' : ' (' + planLabels[r.state].toLowerCase() + ')') + '</option>';
    ['paid', 'due', 'overdue', 'upcoming'].forEach(function (k) {
      options += '<option value="' + k + '"' + (r.pinStatus === k ? ' selected' : '') + '>' + planLabels[k] + '</option>';
    });
    rowEl.className = 'py-2' + (index ? ' border-top' : '');
    rowEl.innerHTML =
      '<div class="row g-2 align-items-end">'
      + '<div class="col-12 col-sm-4"><label class="form-label mb-0 small">Due date</label>'
      + '<input type="date" class="form-control form-control-sm" data-plan-f="due" value="' + escHtml(r.due) + '"></div>'
      + '<div class="col-6 col-sm-4"><label class="form-label mb-0 small">Amount (AED)</label>'
      + '<input type="number" step="0.01" min="0" class="form-control form-control-sm ars-tabular" data-plan-f="amount" value="' + r.amount.toFixed(2) + '"></div>'
      + '<div class="col-6 col-sm-4"><label class="form-label mb-0 small">Status</label>'
      + '<select class="form-select form-select-sm" data-plan-f="status">' + options + '</select></div>'
      + '<div class="col-12 d-flex flex-wrap gap-2">'
      + '<button type="button" class="btn btn-ars btn-sm" data-ars-plan-save="' + index + '"><i class="bi bi-check-lg me-1"></i>Save month</button>'
      + (r.edited ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-ars-plan-reset="' + index + '">Reset to plan</button>' : '')
      + '<button type="button" class="btn btn-link btn-sm" data-ars-plan-cancel="1">Cancel</button>'
      + '</div></div>';
  }

  function savePlanRow(index, reset, btn) {
    var box = document.getElementById('payPlanPreview');
    var r = planRowsShown && planRowsShown[index];
    var rowEl = box && box.querySelector('[data-plan-row="' + index + '"]');
    if (!r || !rowEl) return;
    var fields = { seq: r.seq, due_date: '', amount: '', status: '' };
    if (!reset) {
      var f = function (k) { return (rowEl.querySelector('[data-plan-f="' + k + '"]') || {}).value || ''; };
      var due = f('due');
      var amount = parseFloat(f('amount'));
      if (!due) {
        showAlert('Choose the due date.', 'danger', 'payModalAlert');
        return;
      }
      if (isNaN(amount) || amount < 0) {
        showAlert('Enter the amount for this month.', 'danger', 'payModalAlert');
        return;
      }
      // Only what was actually changed is pinned, so an untouched date or
      // amount keeps following the plan (and anything pinned before stays).
      if (due !== r.due || r.pinDue) fields.due_date = due;
      if (Math.abs(amount - r.amount) > 0.004 || r.pinAmount !== null) fields.amount = amount.toFixed(2);
      fields.status = f('status');
    }
    if (btn) btn.disabled = true;
    ajaxPost('update_payment_plan_instalment', fields)
      .then(function (d) {
        if (d.success) {
          goTo('booking_view.php?id=' + bookingId() + '&flash=plan_saved#ws-money');
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(escHtml(d.error || 'Could not save the month'), 'danger', 'payModalAlert');
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'payModalAlert');
      });
  }

  function initPlanRowEditing() {
    var box = document.getElementById('payPlanPreview');
    if (!box) return;
    box.addEventListener('click', function (e) {
      if (!e.target.closest) return;
      var edit = e.target.closest('[data-ars-plan-edit]');
      if (edit) {
        renderPlanPreview();
        editPlanRow(parseInt(edit.getAttribute('data-ars-plan-edit'), 10));
        return;
      }
      var save = e.target.closest('[data-ars-plan-save]');
      if (save) {
        savePlanRow(parseInt(save.getAttribute('data-ars-plan-save'), 10), false, save);
        return;
      }
      var reset = e.target.closest('[data-ars-plan-reset]');
      if (reset) {
        savePlanRow(parseInt(reset.getAttribute('data-ars-plan-reset'), 10), true, reset);
        return;
      }
      if (e.target.closest('[data-ars-plan-cancel]')) renderPlanPreview();
    });
  }

  // What the Monthly tab offers as Received: due now, else the next month.
  function planReceivedSuggestion(rows) {
    if (!rows) return null;
    var due = 0;
    rows.forEach(function (r) {
      if (r.state === 'due' || r.state === 'overdue') due += r.unpaid;
    });
    if (due > 0.009) return due;
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].state === 'upcoming') return rows[i].unpaid;
    }
    return 0;
  }

  function setPayMode(mode) {
    var modal = document.getElementById('addPaymentModal');
    if (!modal) return;
    modal.querySelectorAll('[data-pay-mode]').forEach(function (b) {
      b.classList.toggle('active', b.getAttribute('data-pay-mode') === mode);
    });
    modal.querySelectorAll('[data-pay-pane]').forEach(function (el) {
      el.hidden = el.getAttribute('data-pay-pane') !== mode;
    });
    var amountEl = document.getElementById('payAmount');
    if (mode === 'monthly') {
      var suggestion = planReceivedSuggestion(renderPlanPreview());
      if (amountEl && suggestion !== null) amountEl.value = suggestion.toFixed(2);
    } else if (amountEl && amountEl.getAttribute('data-full-default') !== null) {
      amountEl.value = amountEl.getAttribute('data-full-default');
    }
  }

  function initPaymentPlanTabs() {
    var modal = document.getElementById('addPaymentModal');
    if (!modal) return;
    modal.querySelectorAll('[data-pay-mode]').forEach(function (b) {
      b.addEventListener('click', function () {
        setPayMode(b.getAttribute('data-pay-mode'));
      });
    });
    var monthlyEl = document.getElementById('payMonthlyAmount');
    if (monthlyEl) {
      monthlyEl.addEventListener('input', function () {
        var suggestion = planReceivedSuggestion(renderPlanPreview());
        var amountEl = document.getElementById('payAmount');
        if (amountEl && suggestion !== null) amountEl.value = suggestion.toFixed(2);
      });
      monthlyEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
      });
    }
    renderPlanPreview();
    initPlanRowEditing();

    var saveBtn = document.getElementById('paySavePlanBtn');
    if (saveBtn) {
      saveBtn.addEventListener('click', function () {
        var monthly = parseFloat((monthlyEl || {}).value);
        if (!(monthly > 0)) {
          showAlert('Enter the monthly amount.', 'danger', 'payModalAlert');
          return;
        }
        saveBtn.disabled = true;
        ajaxPost('save_payment_plan', { monthly_amount: monthly.toFixed(2) })
          .then(function (d) {
            if (d.success) {
              goTo('booking_view.php?id=' + bookingId() + '&flash=plan_saved#ws-money');
              return;
            }
            saveBtn.disabled = false;
            showAlert(escHtml(d.error || 'Could not save the plan'), 'danger', 'payModalAlert');
          })
          .catch(function () {
            saveBtn.disabled = false;
            showAlert('Network error', 'danger', 'payModalAlert');
          });
      });
    }

    var clearBtn = document.getElementById('payClearPlanBtn');
    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        if (!window.confirm('Switch this booking back to Full payment?\n\nThe whole open balance will show as due again.')) return;
        clearBtn.disabled = true;
        ajaxPost('clear_payment_plan', {})
          .then(function (d) {
            if (d.success) {
              goTo('booking_view.php?id=' + bookingId() + '&flash=plan_cleared#ws-money');
              return;
            }
            clearBtn.disabled = false;
            showAlert(escHtml(d.error || 'Could not switch to Full'), 'danger', 'payModalAlert');
          })
          .catch(function () {
            clearBtn.disabled = false;
            showAlert('Network error', 'danger', 'payModalAlert');
          });
      });
    }
  }

  function initPaymentModalGuards() {
    var modal = document.getElementById('addPaymentModal');
    if (!modal) return;

    modal.addEventListener('show.bs.modal', function () {
      setPaymentBusy(false);
      var alertEl = document.getElementById('payModalAlert');
      if (alertEl) {
        alertEl.className = 'd-none';
        alertEl.textContent = '';
      }
    });

    modal.addEventListener('hidden.bs.modal', function () {
      setPaymentBusy(false);
    });

    // Enter in amount/date fields must not silently post a payment.
    ['payAmount', 'payDate', 'payRef', 'payLink', 'payNotes'].forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      el.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          e.stopPropagation();
        }
      });
    });
  }

  function initPaymentEvidenceModal() {
    var modalEl = document.getElementById('paymentEvidenceModal');
    if (!modalEl) return;
    var list = document.getElementById('payEvList');
    var fileInput = document.getElementById('payEvFile');
    var uploadBtn = document.getElementById('payEvUploadBtn');
    var busy = false;

    function render(files) {
      if (!files.length) {
        list.innerHTML = '<div class="text-muted py-2">No evidence attached to this payment yet.</div>';
        return;
      }
      list.innerHTML = files.map(function (f) {
        return '<div class="list-group-item d-flex justify-content-between align-items-center gap-2 px-0">'
          + '<a href="' + escHtml(f.url) + '" target="_blank" rel="noopener" class="text-truncate">'
          + '<i class="bi bi-file-earmark me-1"></i>' + escHtml(f.name) + '</a>'
          + '<span class="d-flex gap-1 flex-shrink-0">'
          + (/\.(pdf|jpe?g|png|webp|gif)$/i.test(f.name || '')
            ? '<a class="btn btn-sm btn-ars-outline" href="' + escHtml(f.url) + '&inline=1" target="_blank" rel="noopener" title="View"><i class="bi bi-eye"></i> View</a>' : '')
          + '<button type="button" class="btn btn-sm btn-outline-danger" data-ars-pay-ev-delete="' + escHtml(f.id) + '"'
          + ' data-name="' + escHtml(f.name) + '"><i class="bi bi-trash"></i></button>'
          + '</span>'
          + '</div>';
      }).join('');
    }

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-ars-pay-evidence]') : null;
      if (!btn) return;
      var paymentId = btn.getAttribute('data-ars-pay-evidence');
      document.getElementById('payEvPaymentId').value = paymentId;
      document.getElementById('payEvIdLabel').textContent = '#' + paymentId;
      var files = [];
      try {
        files = JSON.parse(btn.getAttribute('data-files') || '[]') || [];
      } catch (err) {
        files = [];
      }
      render(files);
      if (fileInput) fileInput.value = '';
      var alertEl = document.getElementById('payEvModalAlert');
      if (alertEl) { alertEl.className = 'd-none'; alertEl.innerHTML = ''; }
      if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });

    list.addEventListener('click', function (e) {
      var del = e.target.closest ? e.target.closest('[data-ars-pay-ev-delete]') : null;
      if (!del || busy) return;
      if (!window.confirm('Delete "' + (del.getAttribute('data-name') || 'this file') + '"? The payment itself is not changed.')) return;
      busy = true;
      del.disabled = true;
      ajaxPost('delete_attachment', { attachment_id: del.getAttribute('data-ars-pay-ev-delete') })
        .then(function (d) {
          if (d.success) {
            location.hash = 'ws-money';
            location.reload();
            return;
          }
          busy = false;
          del.disabled = false;
          showAlert(escHtml(d.error || 'Delete failed'), 'danger', 'payEvModalAlert');
        })
        .catch(function () {
          busy = false;
          del.disabled = false;
          showAlert('Network error', 'danger', 'payEvModalAlert');
        });
    });

    if (!uploadBtn) return;
    uploadBtn.addEventListener('click', function () {
      if (busy) return;
      var file = fileInput && fileInput.files ? fileInput.files[0] : null;
      if (!file) {
        showAlert('Choose a file first.', 'danger', 'payEvModalAlert');
        return;
      }
      var err = evidenceFileError(file);
      if (err) {
        showAlert(escHtml(err), 'danger', 'payEvModalAlert');
        return;
      }
      busy = true;
      uploadBtn.disabled = true;
      uploadPaymentEvidence(document.getElementById('payEvPaymentId').value, file)
        .then(function (d) {
          if (d && d.success) {
            location.hash = 'ws-money';
            location.reload();
            return;
          }
          busy = false;
          uploadBtn.disabled = false;
          showAlert(escHtml((d && d.error) || 'Upload failed'), 'danger', 'payEvModalAlert');
        })
        .catch(function () {
          busy = false;
          uploadBtn.disabled = false;
          showAlert('Network error', 'danger', 'payEvModalAlert');
        });
    });
  }

  // Cheque no. / bank only for a cheque
  function initDepositReceiveModal() {
    var m = document.getElementById('depRecMethod');
    var box = document.getElementById('depRecChequeFields');
    if (!m || !box) return;
    var sync = function () { box.classList.toggle('d-none', m.value !== 'cheque'); };
    m.addEventListener('change', sync);
    sync();
    // Deposit taken in USD / EUR: the AED amount typed, shown in that currency
    var amt = document.getElementById('depRecAmount');
    var fxHint = document.getElementById('depRecFxHint');
    if (amt && fxHint) {
      var fx = function () {
        var a = parseFloat(amt.value), r = parseFloat(amt.getAttribute('data-fx-rate') || '0');
        fxHint.textContent = a > 0 && r > 0 ? '= ' + amt.getAttribute('data-fx-currency') + ' ' + (a / r).toFixed(2) : '';
      };
      amt.addEventListener('input', fx);
      fx();
    }
  }

  function receiveDeposit() {
    var btn = document.querySelector('[data-ars-action="receive-deposit"]');
    var val = function (id) { return (document.getElementById(id) || {}).value || ''; };
    var receiptAccount = val('depRecReceiptAccount');
    var amountEl = document.getElementById('depRecAmount');
    var amount = parseFloat(val('depRecAmount'));
    var due = amountEl ? parseFloat(amountEl.getAttribute('data-due') || '0') : 0;
    var method = val('depRecMethod') || 'cash';
    if (!(amount > 0)) {
      showAlert('Enter the amount received.', 'danger', 'depRecModalAlert');
      return;
    }
    if (due > 0 && amount > due + 0.009) {
      showAlert('The amount cannot be more than AED ' + due.toFixed(2) + ' (still due).', 'danger', 'depRecModalAlert');
      return;
    }
    if (method === 'cheque' && !val('depRecChequeNo').trim()) {
      showAlert('Enter the cheque number.', 'danger', 'depRecModalAlert');
      return;
    }
    if (!receiptAccount) {
      showAlert('Select the RE cash or bank GL account.', 'danger', 'depRecModalAlert');
      return;
    }
    if (btn) btn.disabled = true;
    ajaxPost('receive_deposit', {
      amount: val('depRecAmount'),
      method: method,
      date: val('depRecDate'),
      receipt_account_code: receiptAccount,
      cheque_no: method === 'cheque' ? val('depRecChequeNo') : '',
      cheque_bank: method === 'cheque' ? val('depRecChequeBank') : '',
      notes: val('depRecNotes'),
      token: val('depRecToken')
    })
      .then(function (d) {
        if (d.success) {
          goTo('booking_view.php?id=' + bookingId() + '&flash=' + (d.complete === false ? 'deposit_part_received' : 'deposit_received') + '#ws-deposit');
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(d.error || 'Deposit receive failed', 'danger', 'depRecModalAlert');
      })
      .catch(function (err) {
        if (btn) btn.disabled = false;
        showAlert(err && err.message ? err.message : 'Network error', 'danger', 'depRecModalAlert');
      });
  }

  function heldRemaining() {
    var el = document.getElementById('depRefAmount');
    var v = el ? parseFloat(el.getAttribute('data-held-remaining') || el.getAttribute('max') || '0') : 0;
    return isFinite(v) ? v : 0;
  }

  function money(n) {
    return 'AED ' + (Math.round(n * 100) / 100).toFixed(2);
  }

  function collectDeductions() {
    var rows = document.querySelectorAll('#depDeductionRows .dep-deduction-row');
    var out = [];
    rows.forEach(function (row) {
      var typeEl = row.querySelector('.dep-deduct-type');
      var amtEl = row.querySelector('.dep-deduct-amount');
      var noteEl = row.querySelector('.dep-deduct-note');
      var amount = parseFloat(amtEl ? amtEl.value : '0') || 0;
      if (amount <= 0) return;
      out.push({
        type: typeEl ? typeEl.value : 'other',
        amount: amount,
        note: noteEl ? noteEl.value.trim() : ''
      });
    });
    return out;
  }

  function deductionTotal() {
    return collectDeductions().reduce(function (s, d) {
      return s + (parseFloat(d.amount) || 0);
    }, 0);
  }

  var depRefundManual = false;

  function syncDepositSettleTotals(fromDeductionChange) {
    var held = heldRemaining();
    var deduct = deductionTotal();
    var amountEl = document.getElementById('depRefAmount');
    var refund = amountEl ? parseFloat(amountEl.value) || 0 : 0;
    if (fromDeductionChange && !depRefundManual) {
      refund = Math.max(0, Math.round((held - deduct) * 100) / 100);
      if (amountEl) amountEl.value = refund.toFixed(2);
    }
    var still = Math.max(0, Math.round((held - deduct - refund) * 100) / 100);
    var dLbl = document.getElementById('depDeductTotalLbl');
    var rLbl = document.getElementById('depRefundTotalLbl');
    var sLbl = document.getElementById('depStillHeldLbl');
    if (dLbl) dLbl.textContent = money(deduct);
    if (rLbl) rLbl.textContent = money(refund);
    if (sLbl) sLbl.textContent = money(still);
  }

  function addDeductionRow(preset) {
    var wrap = document.getElementById('depDeductionRows');
    if (!wrap) return;
    var row = document.createElement('div');
    row.className = 'dep-deduction-row row g-2 align-items-end';
    row.innerHTML =
      '<div class="col-md-3">' +
      '<label class="form-label small mb-0">Type</label>' +
      '<select class="form-select form-select-sm dep-deduct-type">' +
      '<option value="damage">Damage</option>' +
      '<option value="lost_item">Lost item</option>' +
      '<option value="other">Other</option>' +
      '</select></div>' +
      '<div class="col-md-3">' +
      '<label class="form-label small mb-0">Amount</label>' +
      '<input type="number" step="0.01" min="0.01" class="form-control form-control-sm dep-deduct-amount" placeholder="0.00">' +
      '</div>' +
      '<div class="col-md-5">' +
      '<label class="form-label small mb-0">Note</label>' +
      '<input type="text" class="form-control form-control-sm dep-deduct-note" placeholder="Required" maxlength="200">' +
      '</div>' +
      '<div class="col-md-1">' +
      '<button type="button" class="btn btn-sm btn-outline-danger dep-deduct-remove" title="Remove">&times;</button>' +
      '</div>';
    wrap.appendChild(row);
    if (preset) {
      if (preset.type) row.querySelector('.dep-deduct-type').value = preset.type;
      if (preset.amount) row.querySelector('.dep-deduct-amount').value = preset.amount;
      if (preset.note) row.querySelector('.dep-deduct-note').value = preset.note;
    }
    row.querySelector('.dep-deduct-remove').addEventListener('click', function () {
      row.remove();
      syncDepositSettleTotals(true);
    });
    row.querySelector('.dep-deduct-amount').addEventListener('input', function () {
      syncDepositSettleTotals(true);
    });
    row.querySelector('.dep-deduct-type').addEventListener('change', function () {
      syncDepositSettleTotals(true);
    });
    syncDepositSettleTotals(true);
  }

  function initDepositSettleModal() {
    var addBtn = document.getElementById('depAddDeductionBtn');
    if (addBtn && !addBtn._arsBound) {
      addBtn._arsBound = true;
      addBtn.addEventListener('click', function () {
        addDeductionRow();
      });
    }
    var amountEl = document.getElementById('depRefAmount');
    if (amountEl && !amountEl._arsBound) {
      amountEl._arsBound = true;
      amountEl.addEventListener('input', function () {
        depRefundManual = true;
        syncDepositSettleTotals(false);
      });
    }
    var modal = document.getElementById('depositRefundModal');
    if (modal && !modal._arsBound) {
      modal._arsBound = true;
      modal.addEventListener('show.bs.modal', function () {
        depRefundManual = false;
        var rows = document.getElementById('depDeductionRows');
        if (rows) rows.innerHTML = '';
        var held = heldRemaining();
        if (amountEl) amountEl.value = held.toFixed(2);
        syncDepositSettleTotals(true);
      });
    }
  }

  function settleDeposit() {
    var btn = document.querySelector('[data-ars-action="settle-deposit"]');
    var deductions = collectDeductions();
    for (var i = 0; i < deductions.length; i++) {
      if (!deductions[i].note) {
        showAlert('Each deduction requires a note.', 'danger', 'depSettleModalAlert');
        return;
      }
    }
    var refund = parseFloat((document.getElementById('depRefAmount') || {}).value || '0') || 0;
    var held = heldRemaining();
    var deduct = deductions.reduce(function (s, d) {
      return s + d.amount;
    }, 0);
    if (refund < 0 || deduct < 0) {
      showAlert('Amounts cannot be negative.', 'danger', 'depSettleModalAlert');
      return;
    }
    if (refund <= 0 && deduct <= 0) {
      showAlert('Enter a refund amount and/or at least one deduction.', 'danger', 'depSettleModalAlert');
      return;
    }
    if (refund + deduct > held + 0.009) {
      showAlert('Refund + deductions exceed held remaining (AED ' + held.toFixed(2) + ').', 'danger', 'depSettleModalAlert');
      return;
    }
    var receiptAccount = (document.getElementById('depRefReceiptAccount') || {}).value || '';
    if (refund > 0.009 && !receiptAccount) {
      showAlert('Select the RE cash or bank GL account for the refund.', 'danger', 'depSettleModalAlert');
      return;
    }
    if (btn) btn.disabled = true;
    ajaxPost('settle_deposit', {
      amount: refund.toFixed(2),
      method: (document.getElementById('depRefMethod') || {}).value || 'cash',
      date: (document.getElementById('depRefDate') || {}).value || '',
      receipt_account_code: receiptAccount,
      deductions: JSON.stringify(deductions)
    })
      .then(function (d) {
        if (d.success) {
          goTo('booking_view.php?id=' + bookingId() + '&flash=deposit_settled#ws-deposit');
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(d.error || 'Settlement failed', 'danger', 'depSettleModalAlert');
      })
      .catch(function (err) {
        if (btn) btn.disabled = false;
        showAlert(err && err.message ? err.message : 'Network error', 'danger', 'depSettleModalAlert');
      });
  }

  /** @deprecated use settleDeposit — kept for any leftover onclick */
  function refundDeposit() {
    settleDeposit();
  }

  // Deposit in USD / EUR: the rate box shows, and the AED value is worked out as it is typed
  function syncDepositCurrency(fromCurrencyChange) {
    var cur = document.getElementById('depositCurrencyInput');
    var amount = document.getElementById('depositAmountInput');
    var rate = document.getElementById('depositRateInput');
    var wrap = document.getElementById('depositRateWrap');
    var hint = document.getElementById('depositAedHint');
    if (!cur || !amount || !rate || !wrap) return;
    var foreign = cur.value !== 'AED';
    if (fromCurrencyChange && foreign) {
      rate.value = (cur.options[cur.selectedIndex].getAttribute('data-rate') || '');
    }
    wrap.classList.toggle('d-none', !foreign);
    var note = document.getElementById('depositFxNote');
    if (note) note.classList.toggle('d-none', !foreign);
    var label = document.getElementById('depositRateLabel');
    if (label) label.textContent = 'Rate: AED for 1 ' + cur.value;
    if (!hint) return;
    var a = parseFloat(amount.value), r = parseFloat(rate.value);
    hint.textContent = foreign && a > 0 && r > 0
      ? '= AED ' + (Math.round(a * r * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      : '';
  }

  function initDepositCurrency() {
    ['depositCurrencyInput', 'depositAmountInput', 'depositRateInput'].forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      el.addEventListener(id === 'depositCurrencyInput' ? 'change' : 'input', function () {
        syncDepositCurrency(id === 'depositCurrencyInput');
      });
    });
    syncDepositCurrency(false);
  }

  function saveSecurityDeposit() {
    var amountEl = document.getElementById('depositAmountInput');
    var curEl = document.getElementById('depositCurrencyInput');
    var rateEl = document.getElementById('depositRateInput');
    var currency = curEl ? curEl.value : 'AED';
    if (currency !== 'AED' && parseFloat(amountEl ? amountEl.value : '0') > 0 && !(parseFloat(rateEl ? rateEl.value : '0') > 0)) {
      showAlert('Enter the exchange rate: how many AED for 1 ' + currency + '.', 'danger');
      return;
    }
    ajaxPost('set_security_deposit', {
      deposit_amount: amountEl ? amountEl.value : '',
      deposit_currency: currency,
      deposit_fx_rate: currency !== 'AED' && rateEl ? rateEl.value : ''
    })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  // A stay split over back-to-back bookings: move the earlier booking's deposit here (or back)
  function depositCarry(action, data, question) {
    if (!window.confirm(question)) return;
    ajaxPost(action, data)
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  function carryOverDeposit(fromBookingId, question) {
    depositCarry('carry_over_deposit', { from_booking_id: fromBookingId }, question);
  }

  function undoDepositCarryOver(question) {
    depositCarry('undo_deposit_carry_over', {}, question);
  }

  // Early check-out: decide on the unpaid bill for nights after the guest left
  function earlyUnusedDecide(action, question) {
    depositCarry(action, {}, question);
  }

  // One deposit recorded on two bookings of a stay: mark which one is the duplicate
  function markDepositDuplicate(duplicateBookingId, keepBookingId, received, question) {
    var reason = '';
    if (received) {
      reason = window.prompt(question, '');
      if (reason === null) return;
      if (!reason.trim()) { showAlert('Enter the reason to cancel a received deposit.', 'danger'); return; }
    } else if (!window.confirm(question)) {
      return;
    }
    ajaxPost('mark_deposit_duplicate', { duplicate_booking_id: duplicateBookingId, keep_booking_id: keepBookingId, reason: reason })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  function reviewLifecycleRequest(requestId, action) {
    if (action === 'reapply_lifecycle_request') {
      if (!window.confirm('Apply this approved request to the booking (dates, pricing, balance)?')) return;
      ajaxPost(action, { request_id: requestId })
        .then(function (d) {
          if (d.success) location.reload();
          else showAlert(d.error || 'Failed', 'danger');
        })
        .catch(function () {
          showAlert('Network error', 'danger');
        });
      return;
    }
    var note = window.prompt('Optional admin note to send to guest:') || '';
    ajaxPost(action, { request_id: requestId, admin_note: note })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  function escHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function activityAjax(action, extra) {
    var fd = new FormData();
    fd.append('action', action);
    fd.append('booking_id', String(bookingId()));
    fd.append('_csrf', csrfToken());
    if (extra) {
      Object.keys(extra).forEach(function (k) {
        fd.append(k, extra[k]);
      });
    }
    return fetch('ajax_activity_actions.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json();
    });
  }

  function renderActivityItems(items, append) {
    var feed = document.getElementById('activityFeed');
    if (!feed) return;
    if (!append) feed.innerHTML = '';
    if (!items.length && !append) {
      feed.innerHTML =
        '<div class="ars-activity-empty text-center text-muted py-4"><i class="bi bi-inbox fs-3 d-block mb-2"></i>No activity for this filter yet.<br><small>Operational and financial events will appear here chronologically.</small></div>';
      return;
    }
    items.forEach(function (item) {
      var backfill = item.is_backfill
        ? '<span class="badge bg-light text-dark border ms-1">Historical</span>'
        : '';
      var status = item.status
        ? '<span class="badge bg-secondary ms-1">' + escHtml(item.status) + '</span>'
        : '';
      var looksLikeCode = function (v) {
        if (!v || typeof v !== 'string') return false;
        var t = v.trim();
        return t.charAt(0) === '{' || t.charAt(0) === '[';
      };
      var prevVal = looksLikeCode(item.previous_value) ? null : item.previous_value;
      var nextVal = looksLikeCode(item.new_value) ? null : item.new_value;
      // Stay-date corrections already have a full operator description — avoid a second change line.
      if (item.event_type === 'stay_dates_corrected' && item.description) {
        prevVal = null;
        nextVal = null;
      }
      var change =
        prevVal || nextVal
          ? '<div class="ars-activity-change small mt-1"><span class="text-muted">' +
            escHtml(prevVal || '—') +
            '</span> <i class="bi bi-arrow-right mx-1"></i> <strong>' +
            escHtml(nextVal || '—') +
            '</strong></div>'
          : '';
      var desc = item.description
        ? '<div class="small text-muted mt-1">' + escHtml(item.description) + '</div>'
        : '';
      var ref = item.related_document_number
        ? '<div class="small mt-1"><span class="text-muted">Ref:</span> <code>' +
          escHtml(item.related_document_number) +
          '</code></div>'
        : '';
      var link =
        item.deep_link && item.deep_link.url
          ? '<a class="btn btn-sm btn-ars-outline mt-2" href="' +
            escHtml(item.deep_link.url) +
            '">' +
            escHtml(item.deep_link.label || 'Open') +
            '</a>'
          : '';
      var el = document.createElement('div');
      el.className = 'ars-activity-item';
      el.innerHTML =
        '<div class="ars-activity-icon"><i class="bi ' +
        escHtml(item.icon || 'bi-activity') +
        '"></i></div>' +
        '<div class="ars-activity-body">' +
        '<div class="d-flex justify-content-between gap-2 flex-wrap">' +
        '<div class="fw-semibold">' +
        escHtml(item.title) +
        backfill +
        status +
        '</div>' +
        '<div class="small text-muted text-nowrap">' +
        escHtml(item.created_at) +
        '</div>' +
        '</div>' +
        '<div class="small text-muted">' +
        escHtml(item.created_by_name) +
        ' · ' +
        escHtml(item.event_category) +
        '</div>' +
        desc +
        change +
        ref +
        link +
        '</div>';
      feed.appendChild(el);
    });
  }

  function loadActivities(reset) {
    if (activityState.loading) return;
    if (reset) activityState.page = 1;
    activityState.loading = true;
    var feed = document.getElementById('activityFeed');
    if (!feed) {
      activityState.loading = false;
      return;
    }
    if (reset) {
      feed.innerHTML =
        '<div class="text-center text-muted py-4"><div class="spinner-border spinner-border-sm me-2"></div>Loading activity…</div>';
    }
    activityAjax('list', {
      filter: activityState.filter,
      page: String(activityState.page),
      per_page: '20'
    })
      .then(function (d) {
        activityState.loading = false;
        if (!d.success) {
          feed.innerHTML =
            '<div class="alert alert-danger mb-0">' + escHtml(d.error || 'Failed to load activity') + '</div>';
          return;
        }
        var badge = document.getElementById('activityTotalBadge');
        if (badge) {
          badge.textContent = d.total + ' event' + (d.total === 1 ? '' : 's');
        }
        renderActivityItems(d.items || [], !reset && activityState.page > 1);
        activityState.hasMore = !!d.has_more;
        var more = document.getElementById('activityLoadMore');
        if (more) more.classList.toggle('d-none', !activityState.hasMore);
      })
      .catch(function () {
        activityState.loading = false;
        feed.innerHTML = '<div class="alert alert-danger mb-0">Network error loading activity.</div>';
      });
  }

  function saveInternalNote() {
    var noteEl = document.getElementById('internalNoteText');
    var note = noteEl ? noteEl.value.trim() : '';
    if (!note) {
      showAlert('Note is required', 'danger');
      return;
    }
    activityAjax('add_internal_note', { note: note })
      .then(function (d) {
        if (d.success) location.reload();
        else showAlert(d.error || 'Failed', 'danger');
      })
      .catch(function () {
        showAlert('Network error', 'danger');
      });
  }

  var docsModalMode = 'print';
  var amendActiveTab = 'service';

  function docLabel(docType) {
    if (docType === 'tax_invoice') return 'Tax invoice';
    if (docType === 'payment_receipt') return 'Payment receipt';
    if (docType === 'booking_confirmation') return 'Booking confirmation';
    return docType || 'Document';
  }

  function loadDocumentsCatalog() {
    var list = document.getElementById('docsActionList');
    if (!list) return;
    list.innerHTML = '<div class="text-muted small py-3 text-center">Loading…</div>';
    ajaxPost('list_booking_documents', {})
      .then(function (d) {
        if (!d.success) {
          list.innerHTML = '<div class="alert alert-danger mb-0">' + (d.error || 'Failed to load') + '</div>';
          return;
        }
        var docs = d.documents || [];
        if (!docs.length) {
          list.innerHTML = '<div class="text-muted small py-3 text-center">No documents available yet.</div>';
          return;
        }
        list.innerHTML = '';
        docs.forEach(function (item) {
          var row = document.createElement('div');
          row.className = 'list-group-item d-flex justify-content-between align-items-center gap-2 flex-wrap';
          var left = document.createElement('div');
          left.innerHTML =
            '<div class="fw-semibold">' +
            String(item.title || docLabel(item.doc_type)).replace(/</g, '&lt;') +
            (item.subtitle
              ? ' <span class="text-muted fw-normal">— ' + String(item.subtitle).replace(/</g, '&lt;') + '</span>'
              : '') +
            '</div>' +
            (item.available
              ? '<small class="text-success">Ready</small>'
              : '<small class="text-muted">' + (item.unavailable_reason || 'Not available') + '</small>');
          var actions = document.createElement('div');
          actions.className = 'd-flex gap-1';
          if (item.available && item.staff_download_url) {
            var dl = document.createElement('a');
            dl.className = 'btn btn-sm btn-outline-secondary';
            dl.href = item.staff_download_url;
            dl.target = '_blank';
            dl.rel = 'noopener';
            dl.innerHTML = '<i class="bi bi-download"></i>';
            dl.title = 'Download PDF';
            actions.appendChild(dl);
          }
          if (docsModalMode === 'send' && item.available) {
            var sendBtn = document.createElement('button');
            sendBtn.type = 'button';
            sendBtn.className = 'btn btn-sm btn-ars';
            sendBtn.setAttribute('data-ars-send-doc', '1');
            sendBtn.innerHTML = '<i class="bi bi-envelope me-1"></i>Send';
            sendBtn.addEventListener('click', function () {
              sendBookingDocument(item.doc_type, item.payment_id || '', sendBtn);
            });
            actions.appendChild(sendBtn);
          }
          row.appendChild(left);
          row.appendChild(actions);
          list.appendChild(row);
        });
      })
      .catch(function () {
        list.innerHTML = '<div class="alert alert-danger mb-0">Network error</div>';
      });
  }

  var docsSendBusy = false;

  function setDocsSendBusy(busy, activeBtn) {
    docsSendBusy = !!busy;
    var modal = document.getElementById('documentsActionModal');
    var buttons = modal
      ? modal.querySelectorAll('[data-ars-send-doc]')
      : document.querySelectorAll('[data-ars-send-doc]');
    buttons.forEach(function (btn) {
      btn.disabled = docsSendBusy;
      if (!docsSendBusy) {
        btn.innerHTML = '<i class="bi bi-envelope me-1"></i>Send';
      }
    });
    if (docsSendBusy && activeBtn) {
      activeBtn.innerHTML =
        '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Sending…';
    }
    var closeBtns = modal
      ? modal.querySelectorAll('[data-bs-dismiss="modal"]')
      : [];
    closeBtns.forEach(function (btn) {
      btn.disabled = docsSendBusy;
    });
  }

  function sendBookingDocument(docType, paymentId, triggerBtn) {
    if (docsSendBusy) {
      return;
    }
    // Send buttons now exist both in the modal and inline in the Documents tab.
    // Only route feedback into the modal's alert box when the modal is open,
    // otherwise it would land in a hidden container.
    var modalEl = document.getElementById('documentsActionModal');
    var inModal = !!(modalEl && modalEl.classList.contains('show'));
    var alertTarget = inModal ? 'docsActionAlert' : undefined;

    var root = document.getElementById('ars-booking-view-root');
    var email = root ? root.getAttribute('data-guest-email') || '' : '';
    if (!email) {
      showAlert('Guest has no email on file.', 'danger', alertTarget);
      return;
    }
    if (!window.confirm('Email ' + docLabel(docType) + ' to ' + email + '?')) return;

    var inlineHtml = null;
    if (!inModal && triggerBtn) {
      inlineHtml = triggerBtn.innerHTML;
      triggerBtn.disabled = true;
      triggerBtn.innerHTML =
        '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
    }
    var restoreInline = function () {
      if (inlineHtml !== null && triggerBtn) {
        triggerBtn.disabled = false;
        triggerBtn.innerHTML = inlineHtml;
      }
    };

    setDocsSendBusy(true, inModal ? triggerBtn || null : null);
    showAlert(
      'Sending ' +
        docLabel(docType) +
        ' to ' +
        email +
        '… This can take up to a minute. Please wait.',
      'info',
      alertTarget
    );

    ajaxPost('send_booking_document', {
      doc_type: docType,
      payment_id: paymentId || ''
    })
      .then(function (d) {
        setDocsSendBusy(false);
        restoreInline();
        if (d.success) {
          showAlert('Sent to ' + (d.sent_to || email), 'success', alertTarget);
        } else {
          showAlert(d.error || 'Send failed', 'danger', alertTarget);
        }
      })
      .catch(function (err) {
        setDocsSendBusy(false);
        restoreInline();
        showAlert(
          (err && err.message) ? err.message : 'Network error sending document.',
          'danger',
          alertTarget
        );
      });
  }

  function loadAttachments() {
    var list = document.getElementById('attachList');
    if (!list) return;
    list.innerHTML = '<div class="text-muted py-2">Loading…</div>';
    ajaxPost('list_attachments', {})
      .then(function (d) {
        if (!d.success) {
          list.innerHTML = '<div class="alert alert-danger mb-0">' + (d.error || 'Failed') + '</div>';
          return;
        }
        var rows = d.attachments || [];
        if (!rows.length) {
          list.innerHTML = '<div class="text-muted py-2">No attachments yet.</div>';
          return;
        }
        list.innerHTML = '';
        rows.forEach(function (a) {
          var item = document.createElement('a');
          item.className = 'list-group-item list-group-item-action d-flex justify-content-between';
          item.href = a.download_url || '#';
          item.target = '_blank';
          item.rel = 'noopener';
          item.innerHTML =
            '<span>' +
            String(a.original_name || 'file').replace(/</g, '&lt;') +
            ' <span class="badge bg-light text-dark border ms-1">' +
            docCategoryLabel(a.doc_category) +
            '</span></span><span class="text-muted">' +
            (a.created_at || '') +
            '</span>';
          list.appendChild(item);
        });
      })
      .catch(function () {
        list.innerHTML = '<div class="alert alert-danger mb-0">Network error</div>';
      });
  }

  function uploadAttachment() {
    var input = document.getElementById('attachFileInput');
    if (!input || !input.files || !input.files[0]) {
      showAlert('Choose a file first.', 'danger', 'attachModalAlert');
      return;
    }
    var catEl = document.getElementById('attachCategory');
    var fd = new FormData();
    fd.append('action', 'upload_attachment');
    fd.append('booking_id', String(bookingId()));
    fd.append('_csrf', csrfToken());
    fd.append('doc_category', catEl ? catEl.value : 'other');
    fd.append('file', input.files[0]);
    var btn = document.getElementById('attachUploadBtn');
    if (btn) btn.disabled = true;
    fetch('ajax_booking_actions.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrfToken()
      }
    })
      .then(function (r) {
        return r.json();
      })
      .then(function (d) {
        if (btn) btn.disabled = false;
        if (d.success) {
          input.value = '';
          showAlert('Uploaded. Refreshing Documents…', 'success', 'attachModalAlert');
          // Reload so the unified Documents tab picks the new file up in its
          // category. The #ws-docs hash keeps the user on the same tab.
          rememberDocTab(catEl ? catEl.value : 'other');
          window.setTimeout(function () {
            location.hash = 'ws-docs';
            location.reload();
          }, 600);
        } else {
          showAlert(d.error || 'Upload failed', 'danger', 'attachModalAlert');
        }
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'attachModalAlert');
      });
  }

  function setAmendTab(tab) {
    amendActiveTab = tab || 'service';
    document.querySelectorAll('[data-ars-amend-pane]').forEach(function (btn) {
      btn.classList.toggle('active', btn.getAttribute('data-ars-amend-pane') === amendActiveTab);
    });
    document.querySelectorAll('[data-ars-amend-panel]').forEach(function (panel) {
      var match = panel.getAttribute('data-ars-amend-panel') === amendActiveTab;
      panel.classList.toggle('d-none', !match);
    });
    var alertEl = document.getElementById('amendModalAlert');
    if (alertEl) {
      alertEl.classList.add('d-none');
      alertEl.innerHTML = '';
    }
  }

  function submitAmendment() {
    var btn = document.getElementById('amendSubmitBtn');
    if (btn) btn.disabled = true;
    var payload = {};
    var action = '';
    if (amendActiveTab === 'service' || amendActiveTab === 'damage') {
      action = 'create_service_invoice';
      if (amendActiveTab === 'service') {
        payload = {
          line_type: 'service',
          description: (document.getElementById('amendSvcDesc') || {}).value || '',
          amount_net: (document.getElementById('amendSvcNet') || {}).value || '',
          quantity: (document.getElementById('amendSvcQty') || {}).value || '1'
        };
      } else {
        var applyDep = document.getElementById('amendDmgApplyDep');
        payload = {
          line_type: 'damage',
          description: (document.getElementById('amendDmgDesc') || {}).value || '',
          amount_net: (document.getElementById('amendDmgNet') || {}).value || '',
          apply_deposit: applyDep && applyDep.checked ? '1' : '',
          deposit_apply_amount: (document.getElementById('amendDmgDepAmt') || {}).value || ''
        };
      }
    } else if (amendActiveTab === 'extension') {
      action = 'create_extension_invoice';
      payload = { new_check_out: (document.getElementById('amendExtOut') || {}).value || '' };
    } else if (amendActiveTab === 'adjustment') {
      action = 'create_adjustment_invoice';
      payload = {
        description: (document.getElementById('amendAdjDesc') || {}).value || 'Price adjustment',
        amount_net: (document.getElementById('amendAdjNet') || {}).value || ''
      };
    } else {
      action = 'create_credit_note';
      var toCredit = document.getElementById('amendCnGuestCredit');
      payload = {
        description: (document.getElementById('amendCnDesc') || {}).value || 'Credit note',
        amount_net: (document.getElementById('amendCnNet') || {}).value || '',
        to_guest_credit: toCredit && toCredit.checked ? '1' : ''
      };
    }
    if (
      !window.confirm(
        'Post this amendment document now?\n\nThis creates a new Financial Adapter document and may post a journal on the Real Estate company. It will not rewrite the original invoice.'
      )
    ) {
      if (btn) btn.disabled = false;
      return;
    }
    ajaxPost(action, payload)
      .then(function (d) {
        if (btn) btn.disabled = false;
        if (d.success) {
          var extra = d.document_number ? ' (' + d.document_number + ')' : '';
          showAlert('Posted' + extra + '. Reloading…', 'success', 'amendModalAlert');
          setTimeout(function () {
            location.reload();
          }, 700);
        } else {
          showAlert(d.error || 'Failed', 'danger', 'amendModalAlert');
        }
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'amendModalAlert');
      });
  }

  // --- Extend tab -----------------------------------------------------------
  // A standalone record of the periods a stay was extended by. It writes to its
  // own log, independent of payments and of the AR documents.
  function extendNightsBetween() {
    var fromEl = document.getElementById('extendFrom');
    var toEl = document.getElementById('extendTo');
    if (!fromEl || !toEl || !fromEl.value || !toEl.value) return 0;
    var a = Date.parse(fromEl.value + 'T00:00:00');
    var b = Date.parse(toEl.value + 'T00:00:00');
    if (isNaN(a) || isNaN(b)) return 0;
    var nights = Math.round((b - a) / 86400000);
    return nights > 0 ? nights : 0;
  }

  function extendRateValue() {
    var rateEl = document.getElementById('extendRate');
    if (!rateEl || rateEl.value === '') return 0;
    var rate = parseFloat(rateEl.value);
    return isNaN(rate) || rate < 0 ? 0 : rate;
  }

  function extendMoney(n) {
    return 'AED ' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  // True once the office types the Total itself (an agreed figure for the
  // whole period); the price per night is then worked back from it.
  var extendTotalTyped = false;

  // Price x nights, shown as you type — or, with a typed Total, the price per
  // night it works out to. The hint carries the VAT the invoice will add, so
  // the figure the guest is quoted is on screen too.
  function refreshExtendPreview(e) {
    var nightsEl = document.getElementById('extendNightsAdded');
    if (!nightsEl) return;
    var nights = extendNightsBetween();
    nightsEl.textContent = nights > 0 ? String(nights) : '—';

    var totalEl = document.getElementById('extendAmountTotal');
    if (!totalEl) return;
    var rateEl = document.getElementById('extendRate');
    var fromTotal = !!(e && e.target === totalEl);
    if (fromTotal) extendTotalTyped = totalEl.value !== '';
    else if (e && e.target === rateEl) extendTotalTyped = false;

    var rate = extendRateValue();
    var total;
    if (extendTotalTyped) {
      total = parseFloat(totalEl.value);
      if (isNaN(total) || total < 0) total = 0;
      total = Math.round(total * 100) / 100;
      rate = nights > 0 ? Math.round((total / nights) * 100) / 100 : 0;
      if (rateEl) rateEl.value = rate > 0 ? rate.toFixed(2) : '';
    } else {
      total = nights > 0 ? Math.round(rate * nights * 100) / 100 : 0;
      // Leave the box alone while it is being cleared by hand.
      if (!fromTotal) totalEl.value = total > 0 ? total.toFixed(2) : '';
    }

    var hintEl = document.getElementById('extendAmountHint');
    var form = document.getElementById('extendForm');
    if (!hintEl || !form) return;
    var base =
      'Type a price per night, or type the agreed Total for the whole period. Adding it records the price — ' +
      'nothing is billed until you press <strong>Bill</strong> on the row below.';
    if (total <= 0 || nights <= 0) {
      hintEl.innerHTML = base;
      return;
    }
    var vatRate = parseFloat(form.getAttribute('data-ars-ext-vat-rate') || '0') || 0;
    var vatMode = form.getAttribute('data-ars-ext-vat-mode') || 'exclusive';
    var sum = extendTotalTyped
      ? '<strong>' + extendMoney(total) + '</strong> for ' + nights + ' night(s) (about ' + extendMoney(rate) + ' a night)'
      : extendMoney(rate) + ' x ' + nights + ' night(s) = <strong>' + extendMoney(total) + '</strong>';
    if (vatRate > 0 && vatMode === 'exclusive') {
      var vat = Math.round(total * vatRate) / 100;
      sum += ' + ' + vatRate + '% VAT ' + extendMoney(vat) + ' = ' + extendMoney(total + vat) + ' on the invoice';
    } else if (vatRate > 0 && vatMode === 'inclusive') {
      sum += ' (VAT included)';
    }
    hintEl.innerHTML = sum + '. ' + base;
  }

  function submitExtension() {
    var fromEl = document.getElementById('extendFrom');
    var toEl = document.getElementById('extendTo');
    var noteEl = document.getElementById('extendNote');
    var btn = document.getElementById('extendSubmitBtn');
    if (!fromEl || !toEl) return;
    if (extendNightsBetween() <= 0) {
      showAlert('Extended to must be after Extended from.', 'danger', 'extendPanelAlert');
      return;
    }
    var rateEl = document.getElementById('extendRate');
    var totalEl = document.getElementById('extendAmountTotal');
    var fields = {
      extended_from: fromEl.value,
      extended_to: toEl.value,
      rate_per_night: rateEl ? rateEl.value : '',
      amount: extendTotalTyped && totalEl ? totalEl.value : '',
      note: noteEl ? noteEl.value : ''
    };
    var action = 'save_extension_entry';
    if (extendEditing && extendEditing.original) {
      // The original stay is the booking itself. Its invoice is never
      // rewritten, so a new price is posted as the difference.
      var origAmount = totalEl && totalEl.value !== '' ? parseFloat(totalEl.value) || 0 : 0;
      var origDiff = Math.round((origAmount - extendEditing.amount) * 100) / 100;
      if (!extendEditing.priceLocked && Math.abs(origDiff) > 0.004 && !window.confirm(
        'The original stay is invoiced at ' + extendMoney(extendEditing.amount) + '.\n\n' +
        (origDiff > 0
          ? 'Saving raises a rate-adjustment invoice for ' + extendMoney(origDiff) + '.'
          : 'Saving raises a credit note for ' + extendMoney(-origDiff) +
            (extendEditing.paid ? ', carried forward as credit because the stay is already paid.' : ', taken off what the guest owes.'))
      )) {
        return;
      }
      action = 'update_original_stay';
      // Always the figure on screen: price x nights rarely multiplies back
      // to an agreed total, and a cent of drift here would post a document.
      fields.amount = totalEl ? totalEl.value : '';
    } else if (extendEditing) {
      // Only the dates and the amount are on the invoice, so a billed period
      // is asked about only when one of those moved.
      var newAmount = totalEl && totalEl.value !== '' ? parseFloat(totalEl.value) || 0 : 0;
      var invoiceChanged =
        fields.extended_from !== extendEditing.from ||
        fields.extended_to !== extendEditing.to ||
        Math.abs(newAmount - extendEditing.amount) > 0.004;
      // Billed and (partly) paid: its invoice stays. Only the price can change, and the difference is posted.
      if (extendEditing.billed && extendEditing.received && invoiceChanged) {
        if (fields.extended_from !== extendEditing.from || fields.extended_to !== extendEditing.to) {
          // An exception, never the usual way: the invoice stays, the dates move, the price difference is posted.
          var why = window.prompt(
            'This period is billed and paid. Its dates can change only as an amendment.\n\n' +
            'Dates: ' + extendEditing.from + ' to ' + extendEditing.to + '  →  ' + fields.extended_from + ' to ' + fields.extended_to + '\n' +
            'Price: ' + extendMoney(extendEditing.amount) + ' → ' + extendMoney(newAmount) + '\n\n' +
            'The invoice is kept and the price difference is posted as an extra invoice or a credit note.\n\n' +
            'Write the reason (a few words at least):'
          );
          if (why === null) return;
          if (why.trim().length < 5) {
            showAlert('Write the reason for the amendment (a few words at least).', 'danger', 'extendPanelAlert');
            return;
          }
          fields.amend_dates = '1';
          fields.reason = why.trim();
        }
        var paidDiff = Math.round((newAmount - extendEditing.amount) * 100) / 100;
        if (!window.confirm(
          'This period is already billed and paid.\n\n' +
          'Price: ' + extendMoney(extendEditing.amount) + ' → ' + extendMoney(newAmount) + '\n\n' +
          (paidDiff > 0
            ? 'Saving keeps its invoice and raises an extra invoice for ' + extendMoney(paidDiff) + '. The guest will owe this more.'
            : 'Saving keeps its invoice and raises a credit note for ' + extendMoney(-paidDiff) + '. As it is already paid, this becomes credit for the guest.') +
          '\n\nContinue?'
        )) {
          return;
        }
      } else if (extendEditing.billed && invoiceChanged && !window.confirm(
        'This period is already billed.\n\n' +
        'Saving reverses its invoice and raises a new one for ' + extendMoney(newAmount) + '. ' +
        'Nothing changes if a payment is recorded against it.'
      )) {
        return;
      }
      action = 'update_extension_entry';
      fields.entry_id = extendEditing.id;
    }
    if (btn) btn.disabled = true;
    ajaxPost(action, fields)
      .then(function (d) {
        if (d.success) {
          if (d.warning) {
            // Saved, but the booking's dates could not follow — say so instead
            // of reloading into a page that silently disagrees.
            if (btn) btn.disabled = false;
            showAlert(d.warning, 'danger', 'extendPanelAlert');
            return;
          }
          location.reload();
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(d.error || 'Could not save', 'danger', 'extendPanelAlert');
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'extendPanelAlert');
      });
  }

  // Billing is the one step on this tab that moves money: it raises the
  // extension invoice for that period alone, at the rate stored on it.
  function billExtensionEntry(entryId, amount, btn) {
    var shown = amount ? 'AED ' + amount : 'this period';
    if (!window.confirm(
      'Raise an extension invoice for ' + shown + '?\n\n' +
      'It is added to the open balance and the guest can pay it. ' +
      'It can still be edited or deleted here until a payment is recorded against it.'
    )) {
      return;
    }
    if (btn) btn.disabled = true;
    ajaxPost('bill_extension_entry', { entry_id: entryId })
      .then(function (d) {
        if (d.success) {
          location.reload();
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(d.error || 'Could not bill this period', 'danger', 'extendPanelAlert');
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'extendPanelAlert');
      });
  }

  // The row being edited, or null while the form is adding a new period.
  var extendEditing = null;
  var extendAddDefaults = null;

  function extendFormFill(v) {
    var set = function (id, val) { var el = document.getElementById(id); if (el) el.value = val == null ? '' : val; };
    set('extendFrom', v.from);
    set('extendTo', v.to);
    set('extendRate', v.rate);
    set('extendAmountTotal', v.total);
    set('extendNote', v.note);
  }

  function extendFormLock(noteLocked, priceLocked) {
    var lock = function (id, on) { var el = document.getElementById(id); if (el) el.disabled = !!on; };
    lock('extendNote', noteLocked);
    lock('extendRate', priceLocked);
    lock('extendAmountTotal', priceLocked);
  }

  // Edit loads the row into the form above rather than opening a second one,
  // so a period is priced the same way whether it is being added or corrected.
  function startExtensionEdit(btn) {
    var fromEl = document.getElementById('extendFrom');
    if (!fromEl) return;
    var val = function (id) { return (document.getElementById(id) || {}).value || ''; };
    if (!extendAddDefaults) {
      extendAddDefaults = {
        from: val('extendFrom'), to: val('extendTo'), rate: val('extendRate'), total: '', note: val('extendNote')
      };
    }
    var amount = parseFloat(btn.getAttribute('data-amount') || '') || 0;
    var original = btn.getAttribute('data-ars-ext-edit') === 'original';
    extendEditing = {
      id: btn.getAttribute('data-ars-ext-edit'),
      original: original,
      priceLocked: btn.getAttribute('data-price-locked') === '1',
      paid: btn.getAttribute('data-paid') === '1',
      from: btn.getAttribute('data-from') || '',
      to: btn.getAttribute('data-to') || '',
      amount: amount,
      billed: btn.getAttribute('data-billed') === '1',
      received: btn.getAttribute('data-received') === '1'
    };
    extendFormFill({
      from: extendEditing.from,
      to: extendEditing.to,
      rate: btn.getAttribute('data-rate') || '',
      total: amount > 0 ? amount.toFixed(2) : '',
      note: btn.getAttribute('data-note') || ''
    });
    // An agreed total that the nightly rate does not multiply back to has to
    // stay the typed figure, or saving an untouched row would change it.
    var rate = parseFloat(btn.getAttribute('data-rate') || '') || 0;
    extendTotalTyped = amount > 0 && Math.abs(rate * extendNightsBetween() - amount) > 0.004;
    refreshExtendPreview();

    var banner = document.getElementById('extendEditBanner');
    var label = document.getElementById('extendEditLabel');
    // "Original stay" is that row's label rather than a note; and a stay with
    // no invoice yet has no price to correct here.
    extendFormLock(original, original && extendEditing.priceLocked);
    if (label) {
      label.textContent = original
        ? 'Editing the original stay. A new price is posted as an adjustment or credit note; its invoice stays in place.'
        : 'Editing the period ' + extendEditing.from + ' to ' + extendEditing.to +
          (extendEditing.billed ? ' (billed)' : '') + '. Change it below and press Save.';
    }
    if (banner) { banner.classList.remove('d-none'); banner.classList.add('d-flex'); }
    var submit = document.getElementById('extendSubmitBtn');
    if (submit) submit.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save';
    var card = document.getElementById('extend-stay');
    if (card && card.scrollIntoView) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    fromEl.focus();
  }

  function cancelExtensionEdit() {
    if (!extendEditing) return;
    extendEditing = null;
    extendTotalTyped = false;
    extendFormLock(false, false);
    if (extendAddDefaults) extendFormFill(extendAddDefaults);
    var banner = document.getElementById('extendEditBanner');
    if (banner) { banner.classList.add('d-none'); banner.classList.remove('d-flex'); }
    var submit = document.getElementById('extendSubmitBtn');
    if (submit) submit.innerHTML = '<i class="bi bi-plus-lg me-1"></i>Add';
    refreshExtendPreview();
  }

  function deleteExtensionEntry(entryId, btn) {
    var billed = btn && btn.getAttribute('data-billed') === '1';
    if (!window.confirm(billed
      ? 'Remove this billed period?\n\nIts extension invoice is reversed and the amount comes off the balance. ' +
        'Nothing is removed if a payment is recorded against it.'
      : 'Remove this extension entry?\n\nIt only removes the record; no money is affected.')) {
      return;
    }
    if (btn) btn.disabled = true;
    ajaxPost('delete_extension_entry', { entry_id: entryId })
      .then(function (d) {
        if (d.success) {
          if (d.warning) {
            if (btn) btn.disabled = false;
            showAlert(d.warning, 'danger', 'extendPanelAlert');
            return;
          }
          location.reload();
          return;
        }
        if (btn) btn.disabled = false;
        showAlert(d.error || 'Could not remove', 'danger', 'extendPanelAlert');
      })
      .catch(function () {
        if (btn) btn.disabled = false;
        showAlert('Network error', 'danger', 'extendPanelAlert');
      });
  }

  function initExtendPanel() {
    var fromEl = document.getElementById('extendFrom');
    var toEl = document.getElementById('extendTo');
    if (fromEl) {
      fromEl.addEventListener('change', refreshExtendPreview);
      fromEl.addEventListener('input', refreshExtendPreview);
    }
    if (toEl) {
      toEl.addEventListener('change', refreshExtendPreview);
      toEl.addEventListener('input', refreshExtendPreview);
    }
    var rateEl = document.getElementById('extendRate');
    if (rateEl) {
      rateEl.addEventListener('change', refreshExtendPreview);
      rateEl.addEventListener('input', refreshExtendPreview);
    }
    var totalEl = document.getElementById('extendAmountTotal');
    if (totalEl) {
      totalEl.addEventListener('change', refreshExtendPreview);
      totalEl.addEventListener('input', refreshExtendPreview);
    }
    var btn = document.getElementById('extendSubmitBtn');
    if (btn) btn.addEventListener('click', submitExtension);
    var cancelEdit = document.getElementById('extendEditCancel');
    if (cancelEdit) cancelEdit.addEventListener('click', cancelExtensionEdit);

    document.addEventListener('click', function (e) {
      if (!e.target.closest) return;
      var bill = e.target.closest('[data-ars-ext-bill]');
      if (bill) {
        e.preventDefault();
        billExtensionEntry(
          bill.getAttribute('data-ars-ext-bill'),
          bill.getAttribute('data-ars-ext-amount'),
          bill
        );
        return;
      }
      var edit = e.target.closest('[data-ars-ext-edit]');
      if (edit) {
        e.preventDefault();
        startExtensionEdit(edit);
        return;
      }
      var del = e.target.closest('[data-ars-ext-delete]');
      if (!del) return;
      e.preventDefault();
      deleteExtensionEntry(del.getAttribute('data-ars-ext-delete'), del);
    });

    refreshExtendPreview();
  }

  function initDocumentsModal() {
    var modal = document.getElementById('documentsActionModal');
    if (!modal) return;
    modal.addEventListener('show.bs.modal', function (ev) {
      setDocsSendBusy(false);
      var trigger = ev.relatedTarget;
      docsModalMode =
        (trigger && trigger.getAttribute('data-ars-docs-mode')) || 'print';
      var title = document.getElementById('documentsActionTitle');
      var hint = document.getElementById('docsActionHint');
      if (title) {
        title.innerHTML =
          docsModalMode === 'send'
            ? '<i class="bi bi-envelope-check me-2"></i>Send documents'
            : '<i class="bi bi-printer me-2"></i>Print / PDF';
      }
      if (hint) {
        hint.textContent =
          docsModalMode === 'send'
            ? 'Email generates the PDF and sends it to the guest address on file. Sending can take up to a minute — wait for the confirmation.'
            : 'Download PDF or print this booking page. No journals are created.';
      }
      var alertEl = document.getElementById('docsActionAlert');
      if (alertEl) {
        alertEl.classList.add('d-none');
        alertEl.innerHTML = '';
      }
      loadDocumentsCatalog();
    });
    modal.addEventListener('hide.bs.modal', function (ev) {
      if (docsSendBusy) {
        ev.preventDefault();
        showAlert(
          'Please wait — the email is still sending.',
          'info',
          'docsActionAlert'
        );
      }
    });
    var printBtn = document.getElementById('docsPrintPageBtn');
    if (printBtn && !printBtn._arsBound) {
      printBtn._arsBound = true;
      printBtn.addEventListener('click', function () {
        window.print();
      });
    }
  }

  var DOC_CATEGORY_LABELS = {
    contract: 'Short-Term Contract',
    payment_receipt: 'Payment Receipts',
    security_deposit: 'Security Deposit',
    other: 'Other'
  };

  function docCategoryLabel(key) {
    return DOC_CATEGORY_LABELS[key] || DOC_CATEGORY_LABELS.other;
  }

  // Send / re-file controls that live in the unified Documents tab (not a modal).
  function initUnifiedDocuments() {
    document.querySelectorAll('[data-ars-doc-send]').forEach(function (btn) {
      if (btn._arsBound) return;
      btn._arsBound = true;
      btn.addEventListener('click', function () {
        sendBookingDocument(
          btn.getAttribute('data-ars-doc-send'),
          btn.getAttribute('data-ars-doc-payment') || '',
          btn
        );
      });
    });

    document.querySelectorAll('.ars-udoc-refile').forEach(function (sel) {
      if (sel._arsBound) return;
      sel._arsBound = true;
      sel._arsPrev = sel.value;
      sel.addEventListener('change', function () {
        var id = sel.getAttribute('data-ars-attachment-id');
        var next = sel.value;
        sel.disabled = true;
        ajaxPost('set_attachment_category', {
          attachment_id: id,
          doc_category: next
        })
          .then(function (d) {
            if (d.success) {
              rememberDocTab(next);
              location.hash = 'ws-docs';
              location.reload();
            } else {
              sel.disabled = false;
              sel.value = sel._arsPrev;
              showAlert(d.error || 'Could not move the document.', 'danger');
            }
          })
          .catch(function () {
            sel.disabled = false;
            sel.value = sel._arsPrev;
            showAlert('Network error moving the document.', 'danger');
          });
      });
    });

    document.querySelectorAll('[data-ars-attachment-delete]').forEach(function (btn) {
      if (btn._arsBound) return;
      btn._arsBound = true;
      btn.addEventListener('click', function () {
        var name = btn.getAttribute('data-ars-attachment-name') || 'this file';
        if (!window.confirm('Delete "' + name + '"?\n\nThe file is removed from this booking and cannot be recovered.')) return;
        btn.disabled = true;
        ajaxPost('delete_attachment', {
          attachment_id: btn.getAttribute('data-ars-attachment-delete')
        })
          .then(function (d) {
            if (d.success) {
              location.hash = 'ws-docs';
              location.reload();
            } else {
              btn.disabled = false;
              showAlert(d.error || 'Could not delete the document.', 'danger');
            }
          })
          .catch(function () {
            btn.disabled = false;
            showAlert('Network error deleting the document.', 'danger');
          });
      });
    });
  }

  // Documents tab: one sub-tab per document type. The open sub-tab is kept in
  // sessionStorage so the reload after upload / move / delete lands back on it.
  function udocTabKey() {
    return 'arsUdocTab:' + bookingId();
  }

  function rememberDocTab(cat) {
    try {
      window.sessionStorage.setItem(udocTabKey(), cat);
    } catch (e) {}
  }

  function initDocTabs() {
    var tabs = document.querySelectorAll('[data-ars-udoc-tab]');
    if (!tabs.length) return;
    var upload = document.getElementById('udocUploadBtn');
    function onShown(btn) {
      var cat = btn.getAttribute('data-ars-udoc-tab');
      // The header Upload button files into whichever type is open.
      if (upload) upload.setAttribute('data-ars-doc-category', cat);
      rememberDocTab(cat);
    }
    tabs.forEach(function (btn) {
      btn.addEventListener('shown.bs.tab', function () {
        onShown(btn);
      });
      if (btn.classList.contains('active') && upload) {
        upload.setAttribute('data-ars-doc-category', btn.getAttribute('data-ars-udoc-tab'));
      }
    });
    var saved = null;
    try {
      saved = window.sessionStorage.getItem(udocTabKey());
    } catch (e) {}
    var target = saved && document.querySelector('[data-ars-udoc-tab="' + saved + '"]');
    if (target && window.bootstrap && window.bootstrap.Tab) {
      window.bootstrap.Tab.getOrCreateInstance(target).show();
    }
  }

  function initAttachmentModal() {
    var modal = document.getElementById('attachmentModal');
    if (!modal) return;
    modal.addEventListener('show.bs.modal', function (ev) {
      var alertEl = document.getElementById('attachModalAlert');
      if (alertEl) {
        alertEl.classList.add('d-none');
        alertEl.innerHTML = '';
      }
      // "Upload here" buttons preselect the category they sit under.
      var trigger = ev.relatedTarget;
      var preset = trigger && trigger.getAttribute('data-ars-doc-category');
      var catEl = document.getElementById('attachCategory');
      if (catEl && preset && DOC_CATEGORY_LABELS[preset]) {
        catEl.value = preset;
      }
      loadAttachments();
    });
    var up = document.getElementById('attachUploadBtn');
    if (up && !up._arsBound) {
      up._arsBound = true;
      up.addEventListener('click', uploadAttachment);
    }
  }

  function initAmendmentModal() {
    var modal = document.getElementById('amendmentModal');
    if (!modal) return;
    modal.addEventListener('show.bs.modal', function (ev) {
      var trigger = ev.relatedTarget;
      var tab =
        (trigger && trigger.getAttribute('data-ars-amend-tab')) || 'service';
      setAmendTab(tab);
      var root = document.getElementById('ars-booking-view-root');
      var co = root ? root.getAttribute('data-check-out') || '' : '';
      var ext = document.getElementById('amendExtOut');
      if (ext && co) {
        var d = new Date(co + 'T12:00:00');
        if (!isNaN(d.getTime())) {
          d.setDate(d.getDate() + 1);
          var y = d.getFullYear();
          var m = String(d.getMonth() + 1).padStart(2, '0');
          var day = String(d.getDate()).padStart(2, '0');
          ext.min = y + '-' + m + '-' + day;
          if (!ext.value || ext.value <= co) ext.value = ext.min;
        }
      }
    });
    document.querySelectorAll('[data-ars-amend-pane]').forEach(function (btn) {
      if (btn._arsBound) return;
      btn._arsBound = true;
      btn.addEventListener('click', function () {
        setAmendTab(btn.getAttribute('data-ars-amend-pane'));
      });
    });
    var depChk = document.getElementById('amendDmgApplyDep');
    if (depChk && !depChk._arsBound) {
      depChk._arsBound = true;
      depChk.addEventListener('change', function () {
        var wrap = document.getElementById('amendDmgDepWrap');
        if (wrap) wrap.classList.toggle('d-none', !depChk.checked);
      });
    }
    var submit = document.getElementById('amendSubmitBtn');
    if (submit && !submit._arsBound) {
      submit._arsBound = true;
      submit.addEventListener('click', submitAmendment);
    }
  }

  function onDocClick(e) {
    // Never intercept Bootstrap collapse / modal toggles or normal links.
    if (e.target && e.target.closest) {
      if (e.target.closest('[data-bs-toggle="collapse"], [data-bs-toggle="modal"], .ars-journal-lines-toggle')) {
        return;
      }
      var anchor = e.target.closest('a[href]');
      if (anchor && !anchor.hasAttribute('data-ars-ws-tab') && !anchor.hasAttribute('data-ars-action')) {
        return;
      }
    }

    var tab = e.target && e.target.closest ? e.target.closest('[data-ars-ws-tab]') : null;
    if (tab) {
      e.preventDefault();
      openWorkspaceTab(tab.getAttribute('data-ars-ws-tab'));
      return;
    }

    var actionBtn = e.target && e.target.closest ? e.target.closest('[data-ars-action]') : null;
    if (!actionBtn || actionBtn.disabled) return;
    var action = actionBtn.getAttribute('data-ars-action');
    if (action === 'confirm') {
      e.preventDefault();
      e.stopPropagation();
      confirmBooking();
    } else if (action === 'record-payment') {
      e.preventDefault();
      e.stopPropagation();
      if (paymentBusy) return;
      recordPayment();
    } else if (action === 'receive-deposit') {
      e.preventDefault();
      e.stopPropagation();
      receiveDeposit();
    } else if (action === 'checkout') {
      e.preventDefault();
      e.stopPropagation();
      checkoutBooking();
    }
  }

  function initActivityFilters() {
    document.querySelectorAll('.ars-activity-filter').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('.ars-activity-filter').forEach(function (b) {
          b.classList.remove('active');
        });
        btn.classList.add('active');
        activityState.filter = btn.getAttribute('data-filter') || 'all';
        loadActivities(true);
      });
    });
    var more = document.getElementById('activityLoadMore');
    if (more) {
      more.addEventListener('click', function () {
        if (!activityState.hasMore) return;
        activityState.page += 1;
        loadActivities(false);
      });
    }
    loadActivities(true);
  }

  function moneyFmt(n) {
    var v = parseFloat(n);
    if (isNaN(v)) return '—';
    return v.toFixed(2);
  }

  function editStayShowAlert(msg, isError) {
    var el = document.getElementById('editStayDatesAlert');
    if (!el) return;
    el.className = 'alert alert-' + (isError ? 'danger' : 'success') + ' small';
    el.textContent = msg || '';
    el.classList.remove('d-none');
  }

  function editStayClearAlert() {
    var el = document.getElementById('editStayDatesAlert');
    if (!el) return;
    el.className = 'd-none';
    el.textContent = '';
  }

  function editStayDepositMode() {
    var checked = document.querySelector('input[name="editStayDepositMode"]:checked');
    return checked ? checked.value : 'keep';
  }

  function syncEditStayDepositUi() {
    var wrap = document.getElementById('editStayDepAmountWrap');
    if (!wrap) return;
    wrap.style.display = editStayDepositMode() === 'set' ? 'block' : 'none';
  }

  function resetEditStayPreview() {
    var box = document.getElementById('editStayPreviewBox');
    var applyBtn = document.getElementById('editStayApplyBtn');
    if (box) box.classList.add('d-none');
    if (applyBtn) applyBtn.disabled = true;
  }

  function previewStayDates() {
    editStayClearAlert();
    var checkIn = (document.getElementById('editStayCheckIn') || {}).value || '';
    var checkOut = (document.getElementById('editStayCheckOut') || {}).value || '';
    if (!checkIn || !checkOut) {
      editStayShowAlert('Select check-in and check-out dates.', true);
      return;
    }
    var btn = document.getElementById('editStayPreviewBtn');
    if (btn) btn.disabled = true;
    ajaxPost('preview_stay_dates', { check_in: checkIn, check_out: checkOut })
      .then(function (data) {
        if (!data.success) {
          resetEditStayPreview();
          editStayShowAlert(data.error || 'Preview failed.', true);
          return;
        }
        var p = data.preview || {};
        var old = p.old || {};
        var neu = p.new || {};
        var setText = function (id, val) {
          var el = document.getElementById(id);
          if (el) el.textContent = val;
        };
        setText('editStayOldNights', String(old.nights != null ? old.nights : '—'));
        setText('editStayNewNights', String(neu.nights != null ? neu.nights : '—'));
        setText('editStayOldTotal', moneyFmt(old.total_amount));
        setText('editStayNewTotal', moneyFmt(neu.total_amount));
        setText('editStayNewSubtotal', 'AED ' + moneyFmt(neu.subtotal));
        setText('editStayNewVat', 'AED ' + moneyFmt(neu.vat_amount));
        var box = document.getElementById('editStayPreviewBox');
        if (box) box.classList.remove('d-none');
        var applyBtn = document.getElementById('editStayApplyBtn');
        if (applyBtn) applyBtn.disabled = false;
      })
      .catch(function (err) {
        resetEditStayPreview();
        editStayShowAlert(err.message || 'Preview failed.', true);
      })
      .finally(function () {
        if (btn) btn.disabled = false;
      });
  }

  function applyStayDates() {
    editStayClearAlert();
    var checkIn = (document.getElementById('editStayCheckIn') || {}).value || '';
    var checkOut = (document.getElementById('editStayCheckOut') || {}).value || '';
    var mode = editStayDepositMode();
    var extra = {
      check_in: checkIn,
      check_out: checkOut,
      deposit_mode: mode
    };
    if (mode === 'set') {
      extra.deposit_amount = (document.getElementById('editStayDepAmount') || {}).value || '0';
    }
    var applyBtn = document.getElementById('editStayApplyBtn');
    if (applyBtn) applyBtn.disabled = true;
    ajaxPost('apply_stay_dates', extra)
      .then(function (data) {
        if (!data.success) {
          editStayShowAlert(data.error || 'Could not apply stay dates.', true);
          if (applyBtn) applyBtn.disabled = false;
          return;
        }
        var modalEl = document.getElementById('editStayDatesModal');
        if (modalEl && window.bootstrap && bootstrap.Modal) {
          var inst = bootstrap.Modal.getInstance(modalEl);
          if (inst) inst.hide();
        }
        var url = new URL(window.location.href);
        url.searchParams.set('flash', 'stay_dates_updated');
        goTo(url.toString());
      })
      .catch(function (err) {
        editStayShowAlert(err.message || 'Could not apply stay dates.', true);
        if (applyBtn) applyBtn.disabled = false;
      });
  }

  function initEditStayDatesModal() {
    var modal = document.getElementById('editStayDatesModal');
    if (!modal) return;
    var root = document.getElementById('ars-booking-view-root');
    document.querySelectorAll('input[name="editStayDepositMode"]').forEach(function (r) {
      r.addEventListener('change', syncEditStayDepositUi);
    });
    syncEditStayDepositUi();
    var previewBtn = document.getElementById('editStayPreviewBtn');
    if (previewBtn) previewBtn.addEventListener('click', previewStayDates);
    var applyBtn = document.getElementById('editStayApplyBtn');
    if (applyBtn) applyBtn.addEventListener('click', applyStayDates);
    ['editStayCheckIn', 'editStayCheckOut'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('change', resetEditStayPreview);
    });
    modal.addEventListener('show.bs.modal', function () {
      editStayClearAlert();
      resetEditStayPreview();
      if (root) {
        var ci = root.getAttribute('data-check-in') || '';
        var co = root.getAttribute('data-check-out') || '';
        var dep = root.getAttribute('data-deposit-amount') || '0';
        var ciEl = document.getElementById('editStayCheckIn');
        var coEl = document.getElementById('editStayCheckOut');
        var depEl = document.getElementById('editStayDepAmount');
        if (ciEl && ci) ciEl.value = ci;
        if (coEl && co) coEl.value = co;
        if (depEl) depEl.value = dep;
      }
      var keep = document.getElementById('editStayDepKeep');
      if (keep) keep.checked = true;
      syncEditStayDepositUi();
    });
  }

  function init() {
    document.querySelectorAll('.ars-ws-panel').forEach(function (panel) {
      if (!panel.classList.contains('is-active')) {
        panel.style.display = 'none';
      } else {
        panel.style.display = 'block';
      }
    });
    selectWorkspaceTab(TAB_BY_HASH[location.hash] || 'overview', false);
    initActivityFilters();
    initDepositSettleModal();
    initDepositReceiveModal();
    initDepositCurrency();
    initEditStayDatesModal();
    initCheckoutModal();
    initPaymentModalGuards();
    initPaymentPlanTabs();
    initEditPaymentModal();
    initExtensionLineActions();
    initPaymentEvidenceModal();
    initDocumentsModal();
    initAttachmentModal();
    initDocTabs();
    initUnifiedDocuments();
    initAmendmentModal();
    initExtendPanel();
    bindReceiptAccountPickers(document);
  }

  // Public API for inline onclick handlers still used in the PHP markup
  window.selectWorkspaceTab = selectWorkspaceTab;
  window.openWorkspaceTab = openWorkspaceTab;
  window.bookingAction = bookingAction;
  window.checkoutBooking = checkoutBooking;
  window.confirmBooking = confirmBooking;
  window.addCharge = addCharge;
  window.markLinkPaid = markLinkPaid;
  window.deletePayment = deletePayment;
  window.voidBooking = voidBooking;
  window.toggleLinkStatus = toggleLinkStatus;
  window.recordPayment = recordPayment;
  window.receiveDeposit = receiveDeposit;
  window.refundDeposit = refundDeposit;
  window.settleDeposit = settleDeposit;
  window.saveSecurityDeposit = saveSecurityDeposit;
  window.carryOverDeposit = carryOverDeposit;
  window.undoDepositCarryOver = undoDepositCarryOver;
  window.markDepositDuplicate = markDepositDuplicate;
  window.earlyUnusedDecide = earlyUnusedDecide;
  window.reviewLifecycleRequest = reviewLifecycleRequest;
  window.saveInternalNote = saveInternalNote;
  window.showAlert = showAlert;

  // Capture phase so tabs/actions work even if other handlers stop bubbling
  document.addEventListener('click', onDocClick, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})(window, document);
