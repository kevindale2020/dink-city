# Dink City

A working court-booking website for a pickleball venue, built with WordPress, Elementor and a custom plugin, with
emails automated in n8n.

**Live demo:** https://dinkcity.warrenlegacy.app

Dink City is a fictional venue, made as a portfolio project. Everything on the site works: you can book a court, get
the emails, cancel, make an account and leave a review.

## What it does

- **Live court booking.** 4 courts, 1-hour slots from 6 AM to 10 PM, 7 days ahead. The form shows how many courts
  are free each hour. Peak and off-peak prices: ₱350, or ₱500 on weekday evenings and weekends.
- **No double bookings.** A unique database key on court and start time makes the database itself refuse a second
  booking, so two people can't take the last court at the same moment. A cancelled booking frees its key.
- **Emails, sent by n8n:**
  - a confirmation, with a cancel link
  - a reminder 2 hours before the game
  - one review request after the game
  - a day summary for the venue at 9 PM
  - account emails and contact-form messages
- **Free cancellation** up to 12 hours before the game, from the email link or the player's account.
- **Player accounts.** These are optional: guests can still book.
  - Sign-up with email confirmation.
  - My bookings, profile and password pages.
  - Forgot password.
  - Bookings made earlier with the same email are linked to the account when it's confirmed.
- **Reviews from real players only.** A review link is tied to one finished booking. The venue approves each review
  before it shows on the homepage, under the average rating. With none approved yet, the homepage says "No reviews yet".
- **Staff screens in WordPress admin:** a day sheet of who plays where, review moderation, and settings.
- **Contact form** with a topic picker. The other pages link straight to it with the right topic chosen.

## How it fits together

```mermaid
flowchart LR
  P[Player's browser] -->|book, cancel, review| WP[WordPress + Dink City Booking plugin]
  WP -->|booking.created, booking.cancelled,<br>review.created, mail.send| N[n8n]
  N -->|every 15 min: who needs a reminder<br>or a review request?| WP
  N -->|9 PM: day summary| WP
  N -->|Gmail SMTP| E[Player and venue inboxes]
```

- WordPress sends each event to an n8n webhook, signed with a shared key.
- n8n also asks the plugin, every 15 minutes, which bookings are due a reminder or a review request. The plugin
  claims each booking in the same database query, so no email goes out twice.
- WordPress's own emails (account confirmation, password resets) go through n8n too, because the server has no mail
  service of its own.

## In this repository

| Path | What it is |
|---|---|
| `plugins/dinkcity-booking/` | The WordPress plugin: booking, emails, accounts, reviews, contact form, admin screens |
| `n8n/` | The n8n workflow to import, and the email code inside it (`build-email.js`) |
| `brand/` | Logo, favicon and editable SVGs, plus the colours and fonts |
| `docker-compose.yml`, `config/`, `.env.example` | WordPress in Docker, using an existing MySQL server |
| `nginx.conf` | The nginx site in front of it (HTTPS, HTTP/2, browser caching) |
| `DEPLOY.md` | Step-by-step setup on a VPS |

The pages themselves (Home, Book a Court, Pricing, Lessons, Events, About & Contact, Privacy, My account) are built
in Elementor. They live in the WordPress database, not in this repository.

## The plugin

About 2,400 lines of PHP, JavaScript and CSS, with no dependencies beyond WordPress.

| File | Does |
|---|---|
| `includes/logic.php` | The venue's rules: opening hours, prices, which days can be booked, the cancellation window, form checks. Plain PHP, so it's tested without WordPress |
| `includes/store.php` | Database tables, creating and cancelling bookings safely, finding the bookings that are due an email |
| `includes/rest.php` | The public booking API, with rate limits and a spam trap |
| `includes/n8n.php` | The endpoints n8n calls, protected by the shared key |
| `includes/notify.php`, `mail.php` | Sending events to n8n, and WordPress's own emails through n8n |
| `includes/accounts.php` | Player sign-up, login, confirmation, password reset, My bookings |
| `includes/reviews.php` | Review links, the review form, moderation, the homepage reviews |
| `includes/contact.php` | The contact form |
| `includes/admin.php` | Day sheet and settings in WordPress admin |
| `includes/hardening.php` | Keeps login names private (author pages, users sitemap, users API) |
| `assets/booking.js` | The booking and review forms (no framework) |

Shortcodes: `[dinkcity_booking]`, `[dinkcity_next_free]`, `[dinkcity_reviews]`, `[dinkcity_account]`,
`[dinkcity_contact]`.

API (`/wp-json/dinkcity/v1/`):

| Method | Route | Used by |
|---|---|---|
| GET | `availability?date=` | Booking form |
| POST | `bookings` | Booking form |
| GET, POST | `bookings/{token}`, `bookings/{token}/cancel` | Cancel link in the email |
| GET, POST | `reviews/{token}` | Review link in the email |
| POST | `n8n/due` | n8n, every 15 minutes (needs the key) |
| GET | `n8n/summary?date=` | n8n, at 9 PM (needs the key) |

## Tests

The venue's rules have 44 checks that run without WordPress:

```bash
php plugins/dinkcity-booking/tests/test-logic.php
```

The rest (booking, accounts, reviews, the contact form and the n8n endpoints) was tested against a local WordPress
in Docker before each release.

## Security notes

- Every form has a nonce, a honeypot field and a rate limit per visitor.
- Cancel and review links use random 32-character tokens.
- The n8n endpoints check the shared key with a constant-time comparison.
- Player passwords are handled by WordPress itself.
- Players are kept out of wp-admin.
- The contact form only ever emails the venue, never an address a visitor typed.
- No secrets are in this repository. The n8n key is made when the plugin is installed, and the database password
  lives in `.env` on the server.

## License

GPL-2.0-or-later, like WordPress. See `LICENSE`. The hero photo on the live site is by Brendan Sapp on Unsplash and
is not part of this repository.
