/* Dink City booking form: pick a day, an hour, then your details. No libraries. */
(function () {
  'use strict';

  var app = document.getElementById('dcb-app');
  if (!app || !window.DCB) return;

  var api = window.DCB.api;
  var state = { date: null, hour: null, data: null };

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') node.className = attrs[k];
      else if (k === 'text') node.textContent = attrs[k];
      else if (k.indexOf('on') === 0) node.addEventListener(k.slice(2), attrs[k]);
      else if (attrs[k] !== false && attrs[k] != null) node.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    });
    (children || []).forEach(function (c) { if (c) node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return node;
  }

  function peso(n) { return '₱' + Number(n).toLocaleString('en-PH'); }

  function request(method, path, body) {
    var headers = body ? { 'Content-Type': 'application/json' } : {};
    if (window.DCB.nonce) headers['X-WP-Nonce'] = window.DCB.nonce;
    return fetch(api + path, {
      method: method,
      headers: headers,
      body: body ? JSON.stringify(body) : undefined,
      credentials: window.DCB.nonce ? 'same-origin' : 'omit'
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        if (!res.ok) { var err = new Error(json.message || 'Something went wrong. Please try again.'); err.data = json.data || {}; throw err; }
        return json;
      });
    });
  }

  function show(nodes) {
    app.innerHTML = '';
    nodes.forEach(function (n) { if (n) app.appendChild(n); });
  }

  function errorBox(msg) { return el('p', { class: 'dcb-error', role: 'alert', text: msg }); }

  /* Step 1 and 2: days and hours. */
  function load(date) {
    app.classList.add('dcb-busy');
    return request('GET', 'availability' + (date ? '?date=' + encodeURIComponent(date) : ''))
      .then(function (data) { state.data = data; state.date = data.date; renderPicker(); })
      .catch(function (e) { show([errorBox(e.message)]); })
      .then(function () { app.classList.remove('dcb-busy'); });
  }

  function renderPicker(message) {
    var d = state.data;
    var days = el('div', { class: 'dcb-days', role: 'group', 'aria-label': 'Day' }, d.dates.map(function (day, i) {
      var label = i === 0 ? 'Today' : day.weekday;
      return el('button', {
        type: 'button', class: 'dcb-day' + (day.date === state.date ? ' is-on' : ''), 'aria-pressed': day.date === state.date ? 'true' : 'false',
        onclick: function () { state.hour = null; load(day.date); }
      }, [el('span', { class: 'dcb-day-w', text: label }), el('span', { class: 'dcb-day-n', text: day.day }), el('span', { class: 'dcb-day-m', text: day.month })]);
    }));

    var open = d.hours.filter(function (h) { return h.available; });
    var upcoming = d.hours.filter(function (h) { return !h.past; });
    var hours = el('div', { class: 'dcb-hours', role: 'group', 'aria-label': 'Start time' }, upcoming.map(function (h) {
      var note = h.free === 0 ? 'Full' : (h.free === 1 ? '1 court left' : h.free + ' courts left');
      return el('button', {
        type: 'button', class: 'dcb-hour' + (h.peak ? ' is-peak' : '') + (state.hour && state.hour.time === h.time ? ' is-on' : ''),
        disabled: !h.available, 'aria-pressed': state.hour && state.hour.time === h.time ? 'true' : 'false',
        onclick: function () { state.hour = h; renderPicker(); var f = app.querySelector('.dcb-form input'); if (f) f.focus({ preventScroll: false }); }
      }, [el('span', { class: 'dcb-hour-t', text: h.label }), el('span', { class: 'dcb-hour-p', text: peso(h.price) }), el('span', { class: 'dcb-hour-n', text: note })]);
    }));

    show([
      el('h3', { class: 'dcb-step', text: '1. Pick a day' }), days,
      el('h3', { class: 'dcb-step', text: '2. Pick a time' }),
      open.length ? null : el('p', { class: 'dcb-muted', text: upcoming.length ? 'No courts left on this day. Try another day.' : 'We are closed for today. Pick another day.' }),
      hours,
      el('p', { class: 'dcb-legend' }, [el('span', { class: 'dcb-dot' }), ' Peak hours, ' + peso(d.hours.length ? Math.max.apply(null, d.hours.map(function (h) { return h.price; })) : 500) + ' per hour']),
      state.hour ? renderForm(message) : null
    ]);
  }

  /* Step 3: details, then book. */
  function renderForm(message) {
    var h = state.hour;
    var me = window.DCB.user;
    var day = state.data.dates.filter(function (x) { return x.date === state.date; })[0];
    function field(name, label, type, extra) {
      var id = 'dcb-' + name;
      return el('div', { class: 'dcb-field' }, [
        el('label', { for: id, text: label }),
        el('input', Object.assign({ id: id, name: name, type: type }, extra || {})),
        el('span', { class: 'dcb-field-error', id: id + '-error' })
      ]);
    }
    var form = el('form', { class: 'dcb-form', novalidate: true, onsubmit: submit }, [
      el('h3', { class: 'dcb-step', text: '3. Your details' }),
      el('p', { class: 'dcb-summary' }, [el('strong', { text: day.weekday + ' ' + day.month + ' ' + day.day + ', ' + h.label }), ' · 1 court, 1 hour · ' + peso(h.price) + ' at the desk']),
      me ? el('p', { class: 'dcb-muted dcb-as' }, ['Booking as ', el('strong', { text: me.name }), ' (' + me.email + ')']) : null,
      me ? null : field('name', 'Name', 'text', { autocomplete: 'name', required: true, maxlength: 80 }),
      me ? null : field('email', 'Email', 'email', { autocomplete: 'email', required: true, maxlength: 120 }),
      me ? null : field('phone', 'Mobile (optional)', 'tel', { autocomplete: 'tel', maxlength: 20 }),
      el('div', { class: 'dcb-hp', 'aria-hidden': 'true' }, [el('label', { for: 'dcb-website', text: 'Leave this empty' }), el('input', { id: 'dcb-website', name: 'website', type: 'text', tabindex: '-1', autocomplete: 'off' })]),
      message ? errorBox(message) : null,
      el('button', { type: 'submit', class: 'dcb-submit', text: 'Book court for ' + peso(h.price) }),
      el('p', { class: 'dcb-muted' }, me
        ? ['No deposit. Free cancellation up to ' + window.DCB.cancelHours + ' hours before, from ', el('a', { href: window.DCB.account, text: 'My bookings' }), '.']
        : ['No account or deposit needed. Free cancellation up to ' + window.DCB.cancelHours + ' hours before. ', el('a', { href: window.DCB.account, text: 'Log in' }), ' to book faster.'])
    ]);
    return form;
  }

  function submit(ev) {
    ev.preventDefault();
    var form = ev.target;
    var btn = form.querySelector('.dcb-submit');
    form.querySelectorAll('.dcb-field-error').forEach(function (s) { s.textContent = ''; });
    form.querySelectorAll('input').forEach(function (i) { i.removeAttribute('aria-invalid'); });
    btn.disabled = true; btn.textContent = 'Booking…';
    var body = { date: state.date, time: state.hour.time };
    ['name', 'email', 'phone', 'website'].forEach(function (k) { if (form.elements[k]) body[k] = form.elements[k].value; });

    request('POST', 'bookings', body).then(renderDone).catch(function (e) {
      var fields = (e.data && e.data.fields) || {};
      var first = null;
      Object.keys(fields).forEach(function (k) {
        var input = form.elements[k]; var out = document.getElementById('dcb-' + k + '-error');
        if (input && out) { out.textContent = fields[k]; input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', out.id); first = first || input; }
      });
      if (first) { first.focus(); btn.disabled = false; btn.textContent = 'Book court for ' + peso(state.hour.price); return; }
      // Someone else took the last court, or another problem: reload the hours and say why.
      var keep = {}; ['name', 'email', 'phone'].forEach(function (k) { if (form.elements[k]) keep[k] = form.elements[k].value; });
      if (e.data && e.data.status === 409) state.hour = null;
      load(state.date).then(function () {
        if (state.hour) {
          renderPicker(e.message);
          var f = app.querySelector('.dcb-form'); Object.keys(keep).forEach(function (k) { if (f && f.elements[k]) f.elements[k].value = keep[k]; });
        } else {
          app.insertBefore(errorBox(e.message), app.firstChild);
        }
      });
    });
  }

  function renderDone(b) {
    show([
      el('div', { class: 'dcb-done' }, [
        el('p', { class: 'dcb-done-badge', text: 'Booked' }),
        el('h3', { text: 'See you on the court, ' + b.name.split(' ')[0] + '!' }),
        el('dl', {}, [
          el('dt', { text: 'When' }), el('dd', { text: b.label }),
          el('dt', { text: 'Court' }), el('dd', { text: 'Court ' + b.court }),
          el('dt', { text: 'Price' }), el('dd', { text: peso(b.price) + ', paid at the front desk' })
        ]),
        el('p', { class: 'dcb-muted', text: (b.emailed ? 'We emailed you the details. ' : 'Take a screenshot of this page for your records. ') + 'Please check in 10 minutes early.' }),
        window.DCB.user
          ? el('p', {}, ['It is in ', el('a', { href: window.DCB.account, class: 'dcb-cancel-link', text: 'My bookings' }), ', where you can also cancel.'])
          : el('p', {}, [el('a', { href: b.cancel_url, class: 'dcb-cancel-link', text: 'Need to cancel? Use this link' }), b.emailed ? ' (it is also in your email).' : ' (save it, you will need it to cancel).']),
        el('button', { type: 'button', class: 'dcb-link', text: 'Book another court', onclick: function () { state.hour = null; load(state.date); } })
      ])
    ]);
    app.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  /* The cancel link from the email: ?dcb_cancel=TOKEN */
  function cancelFlow(token) {
    request('GET', 'bookings/' + token).then(function (b) {
      if (b.status !== 'confirmed') {
        show([el('div', { class: 'dcb-done' }, [el('h3', { text: 'This booking is already cancelled.' }), el('p', {}, [el('a', { href: location.pathname, text: 'Book a court' })])])]);
        return;
      }
      var children = [el('h3', { text: 'Cancel your booking?' }), el('p', {}, [el('strong', { text: b.label }), ' · Court ' + b.court + ' · ' + peso(b.price)])];
      if (!b.can_cancel) {
        children.push(el('p', { text: 'Free cancellation ends ' + window.DCB.cancelHours + ' hours before your game. Please call the front desk.' }));
      } else {
        children.push(el('button', {
          type: 'button', class: 'dcb-submit dcb-danger', text: 'Yes, cancel it',
          onclick: function (ev) {
            ev.target.disabled = true;
            request('POST', 'bookings/' + token + '/cancel').then(function () {
              show([el('div', { class: 'dcb-done' }, [el('h3', { text: 'Cancelled. Nothing to pay.' }), el('p', {}, [el('a', { href: location.pathname, text: 'Book another time' })])])]);
            }).catch(function (e) { ev.target.disabled = false; app.appendChild(errorBox(e.message)); });
          }
        }));
        children.push(el('p', {}, [el('a', { href: location.pathname, text: 'Keep my booking' })]));
      }
      show([el('div', { class: 'dcb-done' }, children)]);
    }).catch(function (e) { show([errorBox(e.message), el('p', {}, [el('a', { href: location.pathname, text: 'Book a court' })])]); });
  }

  /* The review link n8n emails after the game: ?dcb_review=TOKEN */
  function reviewFlow(token) {
    function back(text) { return el('p', {}, [el('a', { href: location.pathname, text: text || 'Book your next game' })]); }
    request('GET', 'reviews/' + token).then(function (r) {
      if (r.reviewed) { show([el('div', { class: 'dcb-done' }, [el('h3', { text: 'You already reviewed this game. Thank you!' }), back()])]); return; }
      if (r.window === 'early') { show([el('div', { class: 'dcb-done' }, [el('h3', { text: 'You can review once your game is over.' }), el('p', { text: r.label + ' · Court ' + r.court }), back()])]); return; }
      if (r.window === 'closed') { show([el('div', { class: 'dcb-done' }, [el('h3', { text: 'Reviews close 30 days after the game.' }), back()])]); return; }

      var rating = 0;
      var stars = el('div', { class: 'dcb-rate', role: 'radiogroup', 'aria-label': 'Stars', 'aria-describedby': 'dcb-rating-error' });
      function paint() {
        stars.querySelectorAll('button').forEach(function (b, i) { b.classList.toggle('is-on', i < rating); b.setAttribute('aria-checked', i + 1 === rating ? 'true' : 'false'); });
      }
      [1, 2, 3, 4, 5].forEach(function (n) {
        stars.appendChild(el('button', { type: 'button', role: 'radio', 'aria-checked': 'false', 'aria-label': n + (n === 1 ? ' star' : ' stars'), text: '★', onclick: function () { rating = n; paint(); document.getElementById('dcb-rating-error').textContent = ''; } }));
      });
      var form = el('form', { class: 'dcb-form dcb-review-form', novalidate: true }, [
        el('fieldset', {}, [el('legend', { text: 'Your rating' }), stars, el('span', { class: 'dcb-field-error', id: 'dcb-rating-error' })]),
        el('div', { class: 'dcb-field' }, [
          el('label', { for: 'dcb-text', text: 'Your review' }),
          el('textarea', { id: 'dcb-text', name: 'text', rows: '4', maxlength: '500', required: true, placeholder: 'How were the courts, the booking, the staff?' }),
          el('span', { class: 'dcb-field-error', id: 'dcb-text-error' })
        ]),
        el('div', { class: 'dcb-field' }, [
          el('label', { for: 'dcb-name', text: 'Name to show' }),
          el('input', { id: 'dcb-name', name: 'name', type: 'text', maxlength: '40', required: true, value: r.name }),
          el('span', { class: 'dcb-field-error', id: 'dcb-name-error' })
        ]),
        el('div', { class: 'dcb-hp', 'aria-hidden': 'true' }, [el('label', { for: 'dcb-website', text: 'Leave this empty' }), el('input', { id: 'dcb-website', name: 'website', type: 'text', tabindex: '-1', autocomplete: 'off' })]),
        el('button', { type: 'submit', class: 'dcb-submit', text: 'Send review' }),
        el('p', { class: 'dcb-muted', text: 'We read every review before it goes on the site. Your email is never shown.' })
      ]);
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var btn = form.querySelector('.dcb-submit');
        form.querySelectorAll('.dcb-field-error').forEach(function (s) { s.textContent = ''; });
        form.querySelectorAll('[aria-invalid]').forEach(function (i) { i.removeAttribute('aria-invalid'); });
        var old = form.querySelector('.dcb-error'); if (old) old.remove();
        btn.disabled = true; btn.textContent = 'Sending…';
        request('POST', 'reviews/' + token, { rating: rating, text: form.elements.text.value, name: form.elements.name.value, website: form.elements.website.value })
          .then(function () {
            show([el('div', { class: 'dcb-done' }, [el('p', { class: 'dcb-done-badge', text: 'Thank you' }), el('h3', { text: 'Your review is in.' }), el('p', { text: 'It will show on the homepage once the team has read it.' }), back()])]);
          })
          .catch(function (e) {
            btn.disabled = false; btn.textContent = 'Send review';
            var fields = (e.data && e.data.fields) || {};
            var first = null;
            Object.keys(fields).forEach(function (k) {
              var out = document.getElementById('dcb-' + k + '-error'); if (out) out.textContent = fields[k];
              var input = k === 'rating' ? stars.querySelector('button') : form.elements[k];
              if (input) { if (k !== 'rating') input.setAttribute('aria-invalid', 'true'); first = first || input; }
            });
            if (first) first.focus(); else form.insertBefore(errorBox(e.message), btn);
          });
      });
      show([el('div', { class: 'dcb-done' }, [
        el('h3', { text: 'How was your game?' }),
        el('p', { class: 'dcb-summary' }, [el('strong', { text: r.label }), ' · Court ' + r.court]),
        form
      ])]);
    }).catch(function (e) { show([errorBox(e.message), back('Book a court')]); });
  }

  var params = new URLSearchParams(location.search);
  var token = params.get('dcb_cancel');
  var reviewToken = params.get('dcb_review');
  if (reviewToken && /^[a-f0-9]{32}$/.test(reviewToken)) reviewFlow(reviewToken);
  else if (token && /^[a-f0-9]{32}$/.test(token)) cancelFlow(token);
  else load();
})();
