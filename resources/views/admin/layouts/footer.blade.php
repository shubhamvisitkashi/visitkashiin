<!-- core:js -->
<script src="{{asset('backend/assets/vendors/core/core.js')}}"></script>
<!-- endinject -->

<!-- Plugin js for this page -->
<script src="{{asset('backend/assets/vendors/flatpickr/flatpickr.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/apexcharts/apexcharts.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/sweetalert2/sweetalert2.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/jquery-validation/jquery.validate.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/bootstrap-maxlength/bootstrap-maxlength.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/inputmask/jquery.inputmask.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/select2/select2.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/jquery-tags-input/jquery.tagsinput.min.js')}}"></script>
<script src="{{asset('backend/assets/vendors/moment/moment.min.js')}}"></script>
<!-- End plugin js for this page -->

<!-- inject:js -->
<script src="{{asset('backend/assets/vendors/feather-icons/feather.min.js')}}"></script>
<script src="{{asset('backend/assets/js/template.js')}}"></script>
<!-- endinject -->

<!-- Custom js for this page -->
@if(session()->has('selected_theme') && session()->get('selected_theme') == "Dark")
    <script src="{{asset('backend/assets/js/dashboard-dark.js')}}"></script>
@else
    <script src="{{asset('backend/assets/js/dashboard-light.js')}}"></script>
@endif

<script src="{{asset('backend/assets/js/sweet-alert.js')}}"></script>

<script src="{{asset('backend/assets/js/bootstrap-maxlength.js')}}"></script>
<script src="{{asset('backend/assets/js/inputmask.js')}}"></script>
<script src="{{asset('backend/assets/js/select2.js')}}"></script>
<script src="{{asset('backend/assets/js/tags-input.js')}}"></script>
<script src="{{asset('backend/assets/js/flatpickr.js')}}"></script>

<script src="{{asset('backend/assets/vendors/easymde/easymde.min.js')}}"></script>
<script src="{{asset('backend/assets/js/easymde.js')}}"></script>


<script src="https://cdn.ckeditor.com/4.20.2/standard/ckeditor.js"></script>

<!-- End custom js for this page -->
@yield('script')
@stack('scripts')
<script>
    $(document).ready(function() {
            if (document.getElementById('editor'))  { CKEDITOR.replace('editor');  }
            if (document.getElementById('editor1')) { CKEDITOR.replace('editor1'); }
        });

    $(function () {
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true,
        });

        $( document ).ready(function() {
            var success_message = "{{Session::get('success')}}";
            var error_message = "{{Session::get('error')}}";
            var info_message = "{{Session::get('info')}}";
            var warning_message = "{{Session::get('warning')}}";
            if (info_message !== "") Toast.fire({ icon: 'info', title: info_message, timer: 6000 });
            if (warning_message !== "") Toast.fire({ icon: 'warning', title: warning_message, timer: 8000, showCloseButton: true });

            if(success_message != ""){
                success_sweet_alert(success_message);
            }
            if(error_message !=""){
                error_sweet_alert(error_message)
            }

        });

        function success_sweet_alert(success_message){
            Toast.fire({
                icon: 'success',
                title: success_message
            });
        }

        function error_sweet_alert(error_message){
            Toast.fire({
                icon: 'error',
                title: error_message,
                timer: 8000,
                showCloseButton: true
            });
        }

        $('#valid_form').validate({
            errorElement: 'span',
            errorPlacement: function (error, element) {
                error.addClass('invalid-feedback');
                element.closest('.form-group').append(error);
            },
            highlight: function (element, errorClass, validClass) {
                $(element).addClass('is-invalid');
            },
            unhighlight: function (element, errorClass, validClass) {
                $(element).removeClass('is-invalid');
            }
        });
    });

    $(function() {
        $('input[name="daterange"]').daterangepicker({
            autoUpdateInput: false,
            locale: {
                cancelLabel: 'Clear'
            }
        })
        $('input[name="daterange"]').on('apply.daterangepicker', function(ev, picker) {
            $(this).val(picker.startDate.format('MM/DD/YYYY') + ' - ' + picker.endDate.format('MM/DD/YYYY'));
        });

        $('input[name="daterange"]').on('cancel.daterangepicker', function(ev, picker) {
            $(this).val('');
        });
    });

    $(function() {
        $('.daterange').daterangepicker({
            autoUpdateInput: false,
            locale: {
                cancelLabel: 'Clear'
            }
        })
        $('.daterange').on('apply.daterangepicker', function(ev, picker) {
            $(this).val(picker.startDate.format('MM/DD/YYYY') + ' - ' + picker.endDate.format('MM/DD/YYYY'));
        });

        $('.daterange').on('cancel.daterangepicker', function(ev, picker) {
            $(this).val('');
        });
    });

    jQuery.fn.ForceNumericOnly =
    function() {
        return this.each(function()
        {
            $(this).keydown(function(e)
            {
                var key = e.charCode || e.keyCode || 0;
                // allow backspace, tab, delete, enter, arrows, numbers and keypad numbers ONLY
                // home, end, period, and numpad decimal
                return (
                    key == 8 ||
                    key == 9 ||
                    key == 13 ||
                    key == 46 ||
                    key == 110 ||
                    key == 190 ||
                    (key >= 35 && key <= 40) ||
                    (key >= 48 && key <= 57) ||
                    (key >= 96 && key <= 105));
            });
        });
    };
    $(".number_only").ForceNumericOnly();
</script>
<script>
/* ══ Shared confirmation pop-up ══
   vkConfirm({title, text, html, confirmText, danger}) -> Promise<boolean>
   Markup shortcuts (no JS needed on the page):
     <form data-confirm="Delete Rahul's booking?" data-confirm-text="This cannot be undone.">   – asks before submitting
     <a href="…" data-confirm="Set X as inactive?">                                            – asks before following the link
     <button type="button" data-confirm="Delete role?" data-confirm-submit="form-id">           – asks, then submits that form
   Add data-confirm-safe to use the neutral (non-red) style. */
(function () {
  function looksDangerous(t) { return /^(delete|remove|cancel|reset|permanently|deactivate|unpublish|hide|turn off|set .* inactive)/i.test(String(t || '').trim()); }

  window.vkConfirm = function (opts) {
    opts = opts || {};
    var danger = opts.danger !== undefined ? opts.danger : looksDangerous(opts.title);
    if (!window.Swal) return Promise.resolve(window.confirm(opts.title + (opts.text ? '\n\n' + opts.text : '')));
    return Swal.fire({
      icon: danger ? 'warning' : 'question',
      title: opts.title || 'Are you sure?',
      text: opts.html ? undefined : (opts.text !== undefined ? opts.text : (danger ? 'This cannot be undone.' : '')),
      html: opts.html,
      showCancelButton: true,
      confirmButtonText: opts.confirmText || (danger ? 'Yes, ' + (String(opts.title || 'delete').trim().split(/\s+/)[0].toLowerCase()) : 'Yes, continue'),
      cancelButtonText: 'No, keep it',
      confirmButtonColor: danger ? '#DC2626' : '#4F46E5',
      cancelButtonColor: '#64748B',
      reverseButtons: true,
      focusCancel: danger,
    }).then(function (r) { return !!r.isConfirmed; });
  };

  function optsFrom(el) {
    return {
      title: el.getAttribute('data-confirm'),
      text: el.hasAttribute('data-confirm-text') ? el.getAttribute('data-confirm-text') : undefined,
      confirmText: el.getAttribute('data-confirm-button') || undefined,
      danger: el.hasAttribute('data-confirm-safe') ? false : undefined,
    };
  }

  // Forms: capture phase so we run before any other submit handler.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
    if (form.dataset.vkConfirmed === '1') { delete form.dataset.vkConfirmed; return; }
    e.preventDefault(); e.stopImmediatePropagation();
    var submitter = e.submitter || null;
    vkConfirm(optsFrom(form)).then(function (ok) {
      if (!ok) return;
      form.dataset.vkConfirmed = '1';
      if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); else form.submit();
    });
  }, true);

  // Links and stand-alone buttons.
  document.addEventListener('click', function (e) {
    var el = e.target.closest && e.target.closest('a[data-confirm], button[data-confirm-submit]');
    if (!el) return;
    e.preventDefault(); e.stopImmediatePropagation();
    vkConfirm(optsFrom(el)).then(function (ok) {
      if (!ok) return;
      if (el.tagName === 'A') { window.location.href = el.href; return; }
      var f = document.getElementById(el.getAttribute('data-confirm-submit'));
      if (f) { f.dataset.vkConfirmed = '1'; f.requestSubmit ? f.requestSubmit() : f.submit(); }
    });
  }, true);
})();
</script>
<script>
    // Shared delete-button component: same confirmation pop-up as everywhere else.
    $('.deleteBtn').click(function(event) {
        event.preventDefault();
        var form = $(this).closest('form')[0];
        var name = $(this).data('name');
        vkConfirm({ title: name ? 'Delete ' + name + '?' : 'Delete this item?', text: 'This cannot be undone.', confirmText: 'Yes, delete' })
            .then(function (ok) { if (ok) { form.dataset.vkConfirmed = '1'; form.requestSubmit ? form.requestSubmit() : form.submit(); } });
    });
</script>

{{-- ══ Global form feedback ══
     1) Validation errors: list them in a pop-up that stays until closed, mark each
        field red with its message, reopen the modal the form lives in, and put the
        submitted values back (pages that don't use old() would otherwise come back empty).
     2) Double-submit guard: disable the submit button after the first valid submit. --}}
@php
  $vkErrBag = $errors->getMessages();
  $vkOld    = collect(session()->getOldInput())->except(['_token', '_method', 'password', 'password_confirmation', 'new_password', 'current_password', 'old_password'])->all();
@endphp
<script>
(function () {
  var errs = @json($vkErrBag, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
  var old  = @json((object) $vkOld, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
  var keys = Object.keys(errs || {});

  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  // "items.0.price" -> items[0][price]
  function toName(k) { var p = k.split('.'); return p[0] + p.slice(1).map(function (x) { return '[' + x + ']'; }).join(''); }
  // Which form was submitted last (pages like YouTube videos have one edit modal per row with the same field names).
  function lastForm() {
    try {
      var info = JSON.parse(sessionStorage.getItem('vkLastForm') || 'null');
      sessionStorage.removeItem('vkLastForm');
      if (!info) return null;
      var same = Array.prototype.filter.call(document.forms, function (f) { return f.action === info.action; });
      return same[info.idx] || same[0] || null;
    } catch (e) { return null; }
  }
  var scope = document;
  function findField(k) {
    var n = toName(k), base = k.split('.')[0];
    return scope.querySelector('[name="' + n + '"]:not([type=hidden])')
        || scope.querySelector('[name="' + base + '[]"]:not([type=hidden])')
        || scope.querySelector('[name="' + base + '"]:not([type=hidden])')
        || scope.querySelector('[name="' + n + '"]');
  }

  function showErrors() {
    if (!keys.length) { try { sessionStorage.removeItem('vkLastForm'); } catch (e) {} return; }
    var submitted = lastForm();
    if (submitted && keys.some(function (k) { scope = submitted; var hit = findField(k); scope = document; return !!hit; })) scope = submitted;
    var firstField = null, form = null;

    keys.forEach(function (k) {
      var el = findField(k);
      if (!el) return;
      if (!firstField) { firstField = el; form = el.form; }
      if (el.type === 'hidden') return;
      el.classList.add('is-invalid');
      var holder = el.closest('.input-group') || el;
      var next = holder.nextElementSibling;
      var already = next && (next.classList.contains('invalid-feedback') || next.classList.contains('text-danger'));
      if (!already && !el.closest('.form-check')) {
        var msg = document.createElement('div');
        msg.className = 'invalid-feedback d-block vk-auto-err';
        msg.textContent = errs[k][0];
        holder.insertAdjacentElement('afterend', msg);
      }
      el.addEventListener('input', function () { el.classList.remove('is-invalid'); }, { once: true });
      el.addEventListener('change', function () { el.classList.remove('is-invalid'); }, { once: true });
    });

    // Put submitted values back into the form that failed (only empty fields, so pages that already use old() are untouched).
    if (form) {
      Object.keys(old).forEach(function (name) {
        var v = old[name];
        if (v === null || typeof v === 'object') return;
        var els = form.querySelectorAll('[name="' + name + '"]');
        els.forEach(function (el) {
          if (el.type === 'file' || el.type === 'hidden') return;
          if (el.type === 'checkbox' || el.type === 'radio') { el.checked = String(el.value) === String(v); return; }
          // The form we know was submitted always gets its typed values back; otherwise only fill empty fields.
          if (scope !== document || el.value === '' || el.value == null || el.tagName === 'SELECT') {
            el.value = v;
            if (window.jQuery && jQuery(el).hasClass('select2-hidden-accessible')) jQuery(el).trigger('change');
          }
        });
      });
    }

    // Reopen the modal the form lives in.
    var modal = firstField && firstField.closest('.modal');
    if (modal && window.bootstrap && bootstrap.Modal) {
      bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    var all = [];
    keys.forEach(function (k) { (errs[k] || []).forEach(function (m) { if (all.indexOf(m) === -1) all.push(m); }); });
    if (window.Swal) {
      Swal.fire({
        icon: 'error',
        title: all.length === 1 ? 'Please fix this' : 'Please fix these ' + all.length + ' things',
        html: '<ul style="text-align:left;margin:0;padding-left:18px;font-size:.9rem;line-height:1.6;">' +
              all.slice(0, 8).map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') +
              (all.length > 8 ? '<li>…and ' + (all.length - 8) + ' more</li>' : '') + '</ul>',
        confirmButtonText: 'OK, fix it',
        confirmButtonColor: '#4F46E5',
      }).then(function () {
        if (firstField && firstField.focus && firstField.type !== 'hidden') {
          try { firstField.scrollIntoView({ block: 'center' }); firstField.focus({ preventScroll: true }); } catch (e) {}
        }
      });
    }
  }

  // Double-submit guard — runs after every other submit handler, and only when the
  // submit wasn't cancelled (e.g. by a confirm dialog or client-side validation).
  function guardSubmits() {
    // Remember the submitted form (capture phase, so it runs even if a page handler stops the event).
    document.addEventListener('submit', function (e) {
      var f = e.target;
      if (!(f instanceof HTMLFormElement)) return;
      try {
        var same = Array.prototype.filter.call(document.forms, function (x) { return x.action === f.action; });
        sessionStorage.setItem('vkLastForm', JSON.stringify({ action: f.action, idx: same.indexOf(f) }));
      } catch (err) {}
    }, true);
    document.addEventListener('submit', function (e) {
      var form = e.target;
      if (!(form instanceof HTMLFormElement)) return;
      if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
      if (form.hasAttribute('data-allow-resubmit') || form.target === '_blank') return;
      setTimeout(function () {
        if (e.defaultPrevented) return;
        if (form.dataset.vkSubmitting) return;
        form.dataset.vkSubmitting = '1';
        var btns = form.querySelectorAll('button[type=submit], button:not([type]), input[type=submit]');
        if (form.id) btns = Array.prototype.slice.call(btns).concat(Array.prototype.slice.call(document.querySelectorAll('[form="' + form.id + '"][type=submit]')));
        Array.prototype.forEach.call(btns, function (b) {
          b.disabled = true;
          b.dataset.vkLabel = b.innerHTML;
          if (b.tagName === 'BUTTON') b.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving…';
        });
        // Safety net: re-enable after 15 s in case the response never navigates away (e.g. a file download).
        setTimeout(function () {
          delete form.dataset.vkSubmitting;
          Array.prototype.forEach.call(btns, function (b) { b.disabled = false; if (b.dataset.vkLabel) b.innerHTML = b.dataset.vkLabel; });
        }, 15000);
      }, 0);
    });
    // Back/forward cache: re-enable buttons when the page is shown again.
    window.addEventListener('pageshow', function (ev) {
      if (!ev.persisted) return;
      document.querySelectorAll('form[data-vk-submitting]').forEach(function (f) { delete f.dataset.vkSubmitting; });
      document.querySelectorAll('[data-vk-label]').forEach(function (b) { b.disabled = false; b.innerHTML = b.dataset.vkLabel; });
    });
  }

  guardSubmits();
  if (document.readyState === 'complete') showErrors(); else window.addEventListener('load', showErrors);
})();
</script>
<script>
/* ══ Shared status switch ══
   vkToggle(checkbox, url, { offConfirm: 'Hide X from the website?' })
   POSTs with the CSRF token, shows the server's message, and flips the switch
   back with an error toast if the save fails. offConfirm asks before switching OFF. */
window.vkToggle = function (box, url, opts) {
  opts = opts || {};
  var nowOn = box.checked;
  function toast(icon, title) {
    Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: icon === 'error' ? 6000 : 3000, timerProgressBar: true }).fire({ icon: icon, title: title });
  }
  function send() {
    box.disabled = true;
    fetch(url, {
      method: 'POST',
      headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json().catch(function () { return {}; });
    }).then(function (d) {
      toast('success', (d && d.message) ? d.message : (nowOn ? 'Turned on.' : 'Turned off.'));
    }).catch(function () {
      box.checked = !nowOn;
      toast('error', 'Could not save the change. Please try again.');
    }).finally(function () { box.disabled = false; });
  }
  if (!nowOn && opts.offConfirm) {
    box.checked = true; // hold the old state until confirmed
    vkConfirm({ title: opts.offConfirm, text: opts.offText || 'It will no longer show on the website until you switch it back on.', confirmText: 'Yes, turn off' })
      .then(function (ok) { if (ok) { box.checked = false; send(); } });
    return;
  }
  send();
};
</script>
