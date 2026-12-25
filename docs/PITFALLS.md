# Places that are easy to break

For people who change the code. Each point is a rule that looks unnecessary until it is removed. Money has its own
page: [PAYMENTS.md](PAYMENTS.md).

## Requests and sessions

- `config.php` starts the session. An endpoint that must answer without one (the health probe, provider
  notifications, CLI) defines `FILEHOST_STATELESS_REQUEST` **before** loading it, or it waits for the lock of a
  session and sets a cookie nobody sends back.
- The Content-Security-Policy of a page is sent by PHP and only by PHP. A second policy in the web server applies as
  well, and the stricter of the two wins for every script and frame.
- After signing in, the old session id stays for a moment as an empty session marked "replaced". Deleted at once, it
  would make a request already on its way start a new session, whose cookie then replaces the signed-in one.
- When the database does not answer, the request is refused and the session stays. Closing it would sign everybody out
  with every restart of the database.
- "Stay signed in" uses a series and a secret. The next secret is computed from the present one with the application
  key, so a tab that comes with the previous secret is recognised as one step behind and not as a thief. The new token
  keeps the end date of the old one.
- `Origin` and `Referer` are compared with `APP_URL` before the CSRF token is looked at. The same `APP_URL` is written
  into password-reset links, so it is validated and never taken from the request.
- The route decides about methods, sign-in, CSRF and limits before any controller runs. New routes state all of it;
  nothing is inferred from the name or the method.
- Apache on Debian answers `/icons/` from its own folder before `.htaccess` is read, so no address of the site may begin
  with it. The local test server has no such alias: try a new address behind Apache.
- The browser never sees a row of `users` as it is: `UserRepository` lists the columns one by one.

## Files

- The deletion of a file locks its row, queues the bytes and removes the metadata in one transaction. The bytes go
  afterwards. A failed removal stays in `file_deletion_queue` and is tried again by the cleanup.
- Identifiers of files are names, never paths. The directory of an upload may hold other things, so nothing may take
  "the first file" from it: the name and the size come from the database.
- A symbolic link found among the uploads is unlinked itself; what it points at is not touched.
- A preview is the whole file and is not counted as a download. It is therefore refused for links that work once, files
  with a download limit, and visitors who would need a captcha or have used up their transfer.
- HTML, SVG and XML are never served from the site's own address as documents, whatever the list of blocked types
  says: a page like that would run with the visitor's session.
- A limit of streams is a set of named locks in the database. They disappear with the connection of the PHP worker, so
  a crash frees them. The total of all pools must stay below the number of PHP workers.
- The transfer allowance is reserved in steps while a file is being sent, so a worker that dies strands one step and
  not the whole file. PHP and `sidecar/accounting.py` charge the same rows with the same keys and the same UTC periods.
- The signature of a collection's ZIP is computed in PHP and checked in `sidecar/collection_zip.py`. Change both.
- The uploads directory is named in `config/config.local.php`, because PHP needs it before it has a database and Python
  reads the same line.
- An account or a file list that could not be read is treated as compliant: nothing is deleted after a failed read.

## Settings, keys, letters

- Saving settings asks for the password because it can send every password-reset letter somewhere else.
- The cache of settings is written by one process at a time, after the commit and under the same lock the readers use.
  Otherwise an older copy is published after a newer setting.
- A damaged application key is an error. Making a new one would leave every encrypted secret unreadable.
- Two-step sign-in fails closed: a secret that cannot be read means "enabled, unavailable", never "off".
- The letter worker keeps the result of sending even when the database dropped its connection. A lost result means the
  same letter twice.
- `NoNewPrivileges` in the worker's unit takes the setgid bit from Postfix's `postdrop`; `mail()` then never returns.
  Choose the sandbox with `scripts/mail-worker-hardening.sh`.
- A once-only notification is an `INSERT IGNORE` on its unique key. Whoever did not insert sends no letter either.
- A new password also removes webhooks and API keys: both are standing access to the account.

## Database

- Rows locked together are read `ORDER BY id … FOR UPDATE`, and a group is locked before an account. Another order
  ends in deadlocks.
- `last_updated_at` is assigned before the counter in `TotpRepository`, because MariaDB evaluates assignments from left
  to right.
- A migration step may run again on a database that lost a part of it. Values an administrator can edit belong under
  `$firstTime`.
- Letters are claimed with `SKIP LOCKED`; this is why the oldest servers are MySQL 8.0.1 and MariaDB 10.6.
- Retention counts from `group_changed_at`, which moves only when the group really changes.

## Browser

- `data-fh-*` attributes hold calls, not JavaScript: a function registered in `window.FHPanelActions`, with literals,
  `event`, `this`, `this.checked` or the value of one field as arguments. A value from the outside goes through
  `FHUtil.jsArg()`, any other text through `FHUtil.esc()`, which also escapes quotes.
- `event.currentTarget` is empty after the first `await`; read it before.
- Reading `localStorage` throws where site data is blocked. Use `FHStorage`.
- The live language switch compares the open page with a fresh copy of it, element by element. What a script adds is
  marked with `data-fh-runtime`, and ids are never random.
- Hidden fields of a settings form are sent on purpose: they carry the keys of the providers that are not selected.
- A password-reset token is removed from the address bar and never goes back into it.

## Style sheets

- `[hidden]` needs `!important`: any class that sets `display` beats the browser's own rule.
- Text fields have at least 16px on phones. iOS Safari zooms into smaller ones and does not zoom back.
- Grid tracks with file names are `minmax(0, 1fr)`; a plain `1fr` never gets narrower than its longest name.
- There is no global `a:visited`. It outweighs the colour of every button and tab that is a link.
- The panels are see-through without `backdrop-filter`. A blur over the moving background keeps the graphics card busy
  all the time.
