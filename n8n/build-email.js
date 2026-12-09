// Turns whatever arrived (a booking event, the due list, or the day summary)
// into emails: one item per email with { to, subject, html }.
const SITE = 'Dink City';
const GREEN = '#1F7A5A', NAVY = '#0E2433', YELLOW = '#D9F45A';
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const peso = (n) => '₱' + Number(n || 0).toLocaleString('en-PH');

function layout(title, body, button) {
  return `<div style="background:#F6F5EF;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;color:${NAVY}">
  <div style="max-width:520px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden">
    <div style="background:${NAVY};color:#fff;padding:18px 24px;font-size:20px;font-weight:bold">${SITE}</div>
    <div style="padding:24px;font-size:16px;line-height:1.5">
      <h1 style="font-size:22px;margin:0 0 12px">${esc(title)}</h1>
      ${body}
      ${button ? `<p style="margin:24px 0 8px"><a href="${esc(button.url)}" style="background:${button.danger ? '#fff' : YELLOW};color:${NAVY};text-decoration:none;font-weight:bold;padding:12px 20px;border-radius:12px;display:inline-block;${button.danger ? 'border:1px solid #ccc;' : ''}">${esc(button.text)}</a></p>` : ''}
    </div>
    <div style="padding:14px 24px;font-size:12px;color:#4B5A66;border-top:1px solid #eee">${SITE} · Pasig City, Metro Manila · Open every day, 6 AM to 10 PM</div>
  </div></div>`;
}

function details(b) {
  return `<table style="border-collapse:collapse;margin:8px 0 4px;font-size:16px">
    <tr><td style="padding:4px 16px 4px 0;color:#4B5A66">When</td><td style="padding:4px 0"><strong>${esc(b.label)}</strong></td></tr>
    <tr><td style="padding:4px 16px 4px 0;color:#4B5A66">Court</td><td style="padding:4px 0">Court ${esc(b.court)}</td></tr>
    <tr><td style="padding:4px 16px 4px 0;color:#4B5A66">Price</td><td style="padding:4px 0">${peso(b.price)}, paid at the front desk</td></tr>
  </table>`;
}

const first = (b) => esc(String(b.name || '').split(' ')[0]);
const out = [];

for (const item of $input.all()) {
  const j = item.json;
  const data = j.body && j.body.event ? j.body : j; // the webhook puts the POST body in "body"

  if (data.event === 'booking.created') {
    const b = data.booking;
    out.push({ to: b.email, subject: `Your court is booked: ${b.label}`, html: layout(`See you on the court, ${first(b)}!`,
      `<p>Your court is booked.</p>${details(b)}<p>Please check in 10 minutes before your time.</p><p style="font-size:14px;color:#4B5A66">Free cancellation up to 12 hours before.</p>`,
      { text: 'Cancel this booking', url: b.cancel_url, danger: true }) });
    if (data.notify_email) out.push({ to: data.notify_email, subject: `New booking: ${b.label}, court ${b.court}`, html: layout('New booking',
      `${details(b)}<p>${esc(b.name)} · ${esc(b.email)}${b.phone ? ' · ' + esc(b.phone) : ''}</p>`) });

  } else if (data.event === 'booking.cancelled') {
    const b = data.booking;
    out.push({ to: b.email, subject: `Booking cancelled: ${b.label}`, html: layout('Your booking is cancelled',
      `<p>Hi ${first(b)}, your booking for <strong>${esc(b.label)}</strong> (court ${esc(b.court)}) is cancelled. Nothing to pay.</p>`,
      { text: 'Book another time', url: b.cancel_url.split('?')[0] }) });
    if (data.notify_email) out.push({ to: data.notify_email, subject: `Cancelled: ${b.label}, court ${b.court}`, html: layout('Booking cancelled',
      `<p>${esc(b.name)} (${esc(b.email)}) cancelled ${esc(b.label)}, court ${esc(b.court)}. The court is free again.</p>`) });

  } else if (data.event === 'review.created') {
    const r = data.review, b = data.booking;
    if (data.notify_email) out.push({ to: data.notify_email, subject: `New ${r.rating}-star review to approve`, html: layout('A player left a review',
      `<p style="font-size:22px;color:#E0A800;margin:0">${'★'.repeat(r.rating)}<span style="color:#ddd">${'★'.repeat(5 - r.rating)}</span></p><p>“${esc(r.text)}”</p><p style="color:#4B5A66">${esc(r.name)} · played ${esc(b.label)}</p><p>It shows on the homepage only after you approve it.</p>`,
      { text: 'Approve or hide it', url: r.admin_url }) });

  } else if (data.event === 'mail.send') {
    // WordPress's own emails (confirm email, reset password…). Plain text becomes the same branded layout, links clickable.
    const m = data.mail;
    const body = m.is_html ? m.message : esc(m.message).replace(/https?:\/\/[^\s<]+/g, (u) => `<a href="${u}" style="color:${GREEN};word-break:break-all">${u}</a>`).replace(/\n/g, '<br>');
    out.push({ to: m.to, subject: m.subject, html: layout(m.subject.replace(/^\[[^\]]*\]\s*/, ''), `<div>${body}</div>`) });

  } else if (data.kind === 'reminder') {
    for (const b of data.bookings || []) out.push({ to: b.email, subject: `Reminder: your court today at ${b.label.split(', ').pop().split(' to ')[0]}`, html: layout(`Game time soon, ${first(b)}!`,
      `${details(b)}<p>Please check in 10 minutes early. Paddles (₱100) and balls (₱50) are for rent at the desk.</p>`) });

  } else if (data.kind === 'review') {
    for (const b of data.bookings || []) out.push({ to: b.email, subject: `How was your game, ${String(b.name).split(' ')[0]}?`, html: layout('How was your game?',
      `<p>Thanks for playing at ${SITE} on ${esc(b.label)}. Got a minute to tell other players how it went?</p>`,
      { text: 'Leave a review', url: b.review_url }) });

  } else if (data.count !== undefined && data.notify_email) {
    const rows = (data.bookings || []).map((x) => `<tr><td style="padding:4px 12px 4px 0">${esc(x.time)}</td><td style="padding:4px 12px 4px 0">Court ${esc(x.court)}</td><td style="padding:4px 12px 4px 0">${esc(x.name)}</td><td style="padding:4px 0">${peso(x.price)}</td></tr>`).join('');
    out.push({ to: data.notify_email, subject: `${SITE} today: ${data.count} booking${data.count === 1 ? '' : 's'}, ${peso(data.total)}`, html: layout(`Your day: ${data.label}`,
      `<p style="font-size:18px"><strong>${data.count}</strong> booking${data.count === 1 ? '' : 's'} · <strong>${peso(data.total)}</strong> at the desk · ${data.occupancy}% of court hours</p>
       <p>${data.cancelled} cancelled · ${data.tomorrow_count} booked for tomorrow${data.pending_reviews ? ` · <a href="${esc(data.reviews_url)}">${data.pending_reviews} review(s) to approve</a>` : ''}</p>
       ${rows ? `<table style="border-collapse:collapse;font-size:14px;margin-top:8px">${rows}</table>` : '<p>No bookings today.</p>'}`,
      { text: 'Open the day sheet', url: data.admin_url }) });
  }
}

return out.map((json) => ({ json }));
