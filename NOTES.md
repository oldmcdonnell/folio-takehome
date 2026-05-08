# Implementation notes

Short notes on the design decisions behind the three features. The README
explicitly leaves several things up to me; this is where I justify the calls
I made.

## Migrations

There was no migration system, and the README says schema changes must go
through one. I added a tiny forward-only runner (`lib/migrate.php`) and a
`migrations/` directory containing numbered files (`.sql` or `.php`).
Applied migrations are tracked in a `schema_migrations` table, so the runner
is idempotent.

`seed.php` calls the runner after loading `schema.sql`, so a fresh
`docker compose up` always lands fully migrated. On a real, long-lived
database the same runner would be invoked on deploy.

I considered keeping `schema.sql` as the single source of truth (drop +
re-create on every boot), but the README is explicit that new schema goes
through migrations, and the discipline pays off as soon as you have any prod
data you care about.

PHP migrations exist for cases where pure SQL can't express the change —
in particular, backfilling unique slugs on existing rows.

## Feature 1 — Scheduled publishing

- New nullable `published_at` column on `documents`. `NULL` means "publish
  immediately", which preserves the existing behaviour for any old rows.
- `is_published()` is the single source of truth for visibility — it's used
  by both `view.php` lookup paths.
- The admin form has an optional `<input type="datetime-local">`. Times are
  stored as UTC strings (`YYYY-MM-DD HH:MM:SS`) and rendered back in the
  staff timezone (`America/Chicago`, the existing default).
- Reschedule lives on the share page, not the admin index. Rescheduling
  emits a separate `schedule` audit row — the README explicitly calls out
  scheduling as a loggable event.
- Pre-publish, the gate returns 403 and a "Not yet available" page. The body
  never appears in the response — I assert that explicitly in tests so it
  can't regress.

## Feature 2 — Human-readable IDs

Format: `slug-of-title-XXXXXX`, where the suffix is 6 characters from a
Crockford-style base32 alphabet (no `I`/`L`/`O`/`U`/`0`/`1`). That gives
~1B distinct values per title prefix — comfortably collision-resistant at
our scale, and resistant enough to brute-force guessing for a public URL.

**Replace tokens, or complement?** I chose to **complement**. Reasons:

- Tokens are *per-recipient* and audit-trackable. Replacing them would lose
  the "who opened this?" signal that appears to be intentional in the
  existing code.
- Slugs are deliberately the same per document. That's the right call for
  a "type into a URL or paste into an email" identifier, but the wrong call
  for a privacy-preserving share link.
- Two URLs let staff pick the right tradeoff per share.

So the system supports both:

- `/view.php?token=<hex>` — per-recipient, audit-trackable (existing path)
- `/d/<slug>` — public, clean, paste-friendly (new path, via `router.php`)

Both go through the same publish-time gate.

If a customer truly wants tokens gone, removing the legacy path is a
follow-up: drop the `shares` table, point all share UIs at the slug URL,
and add per-view logging if recipient identity is still needed.

## Feature 3 — Search

Substring `LIKE '%q%'` against `title`, case-insensitive (SQLite's default
for ASCII). I picked this over alternatives because:

- **Predictable**: staff can see exactly why each result matched.
- **Cheap**: zero setup; works the same in dev and prod.
- **Right shape for the data**: titles are short; the user usually remembers
  a phrase from somewhere in them, not just the prefix.

Rejected alternatives:

- **Prefix-only** — too restrictive ("packet" wouldn't find "Welcome
  Packet").
- **FTS5** — better at scale (ranking, stemming), but overkill for a few
  thousand rows. It's the natural upgrade when the dataset grows; I left a
  comment in `admin.php` pointing to it.
- **Fuzzy / trigram** — neat for typo tolerance, but harder to reason about
  for staff and not free to implement on SQLite.

## What I'd do with more time

- Edit/delete documents (currently create-only).
- Per-view logging for slug-based access (right now only token views are
  attributable to a recipient, and slug views are anonymous).
- A `migrate` CLI command separate from `seed.php` for production parity.
- FTS5 search with ranking when the dataset grows.
- Real auth — `current_staff()` is hardcoded to staff #1.
- Rate limiting on `/d/<slug>` — guessable enough at 6 chars that brute force
  is impractical but not impossible; rate limiting closes that gap.
