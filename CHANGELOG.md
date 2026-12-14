# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versioning follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.4] - 2026-12-14

### Added

- **Latvian and Estonian translations.** The module now ships in Polish and eleven more
  languages.

### Fixed

- **Screen titles are translated.** The title passed to the panel was plain English text.

## [0.2.3] - 2026-12-10

### Added

- **Translations in nine languages**: French, Spanish, Italian, German, Czech, Portuguese
  (Portugal), Ukrainian, Lithuanian and Slovak, in `translations/<locale>/`.

## [0.2.2] - 2026-12-09

### Security

- **Notifuse address must be public https**: the module sends the API key to that
  address, so it now accepts only an `https://` address that resolves outside the
  server's own network, the same check as Quince CMP and Quince Events. The check runs
  on save and before every request; the connection is pinned to the checked address and
  does not follow redirects. Before, any well-formed address was accepted, including
  `http://` (the key went in plain text) and internal addresses such as `127.0.0.1` or
  the cloud metadata service. A rejected address does not replace the saved one and the
  settings page says why. In PrestaShop debug mode the check is off, for a local test
  API. **Before updating, make sure the saved address is `https://` and public**,
  otherwise sending stops until it is corrected.

## [0.2.1] - 2026-12-03

### Fixed

- **Update from 0.1.0**: the update script called methods and constants of the module
  class, which PrestaShop still holds in its old version during an update, so the update
  would stop. The script now creates the table, the setting and the hooks on its own.

## [0.2.0] - 2026-12-03

### Added

- **The shop counts a newsletter sign-up only after the click in the email**, with Quince CMP
  0.6.0. In a language with a list chosen, a sign-up waits for the confirmation: the module
  checks it from the cron (every 5 minutes in the first hour, then hourly, then daily) and
  reports it to Quince CMP with the time of the click. After the number of days set in the
  settings ("Days to wait for the confirmation", 30 by default) the sign-up lapses. Once a
  day the module compares the lists with the shop: a later click still signs the customer
  up, and an unsubscribe made in Notifuse is recorded in the shop.
- The customer sees "Check your inbox: we have sent you a link to confirm your newsletter
  subscription." after registering or saving the account with the newsletter ticked.

### Changed

- A sign-up made by staff in the back office or by an outside system goes to the list as
  active, without the confirmation email.

## [0.1.0] - 2026-11-24

### Added

- Connection to a Notifuse workspace per shop: address, workspace, API key, connection
  check and the lists read from Notifuse.
- Contacts from registration and customer account changes, with language, country,
  shop, customer group, account or guest, date of registration and the list of the
  customer's shops. A change of email address moves the subscriptions.
- Newsletter sign-ups through the Notifuse public sign-up (double opt-in), one list per
  shop language; unsubscribing from every list.
- Events: registration, product viewed, added to cart, added to favourites, price drop
  (with Quince Omnibus), back in stock, abandoned cart (customers and guests), order
  placed and order shipped.
- Recently viewed products saved in a chosen contact field.
- Notifuse web analytics script held back until consent to analytics cookies (Quince
  CMP), with server-signed identification of signed-in customers.
- Email open and click tracking consent on the contact, following the analytics consent.
- Queue with retries, a cron address, a log screen with retry and an email to the shop
  when sending keeps failing.
- Polish translation.
