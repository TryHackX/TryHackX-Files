# Changelog

Notable TryHackX Files changes are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

Only the newest release is supported. Listed are its changes and those of 2.82.0, the big release it builds on; an
upgrade from any older release follows [docs/MIGRATION.md](docs/MIGRATION.md).

## [2.83.6] - 2026-12-31

### Changed

- The transfer server uses annotated-types 0.9.0. The program itself has not changed.

## [2.83.5] - 2026-12-31

### Changed

- The transfer server runs on FastAPI 0.169.1. The program itself has not changed.

## [2.83.4] - 2026-12-30

### Changed

- The transfer server runs on FastAPI 0.168.4, and the test tools use Pygments 2.21.1. The program itself has not
  changed.

## [2.83.3] - 2026-12-26

### Added

- README: a chapter [Support the project](README.md#support-the-project), with a button at the top that leads to it. The
  program itself has not changed.

## [2.83.2] - 2026-12-26

### Added

- Screenshots in the README: the home page, the page of a file, a drop box, My files, the dashboard, the settings and
  the site on a phone, all with made-up data. They are in `docs/images/` and stay out of the Docker image. The program
  itself has not changed.

## [2.83.1] - 2026-12-25

### Fixed

- The icons of an added package are served from `/iconpacks/`. In 2.83.0 the address was `/icons/`, which Apache on
  Debian keeps for its own pictures, so the site showed no icons at all once a package was chosen.
- The Debian installer, the Docker image and the list of requirements name the PHP extension `zip`, which adding a
  package needs.

## [2.83.0] - 2026-12-25

### Added

- **Icons from your own Font Awesome package.** Settings > Site > Icons takes the zip of version 6 or 7, Pro or
  Free, and draws the whole site with it: up to 16 styles, a preview before anything is saved, and icons that only
  Pro has where they fit better (a file shows ZIP, MP3 or PDF in its icon). Only the fonts and the names of the
  icons are taken out of the package. They stay in the data directory of that server and are never part of this
  repository. The same from the command line: `scripts/icon-pack.php`.
- An eye inside every password field shows what was typed. The password is hidden again when the form is sent or
  its window is closed.

### Changed

- The name of the chosen theme appears at the theme button instead of at the bottom of the page.
- The buttons over the mail queue stand in the middle.

### Fixed

- The counters in buttons, tabs and notifications stand level with their text and can be seen in the light theme.
- The padlock of a protected file no longer sticks to the file's number in the panel.

## [2.82.0] - 2026-12-25

### Security

- A translation found on the net can no longer bring code or buttons into the panel. Every text is compared
  with the English one, and markup or a link that English does not have there is left out, with a list of
  what was skipped. Adding, copying and switching languages asks for the password.
- The data behind the panel now asks for the password under the same rule as the panel itself. A session
  restored by "stay signed in" could read account e-mails, addresses, the file list, payments and the audit
  log from the API without a password. After the idle time set in Settings > Security one password dialog
  appears and the lists load again by themselves; refreshes in the background no longer keep the panel open.
- The password gate counts wrong passwords per account, so deleting the session cookie no longer avoids its
  CAPTCHA, and refused attempts leave one audit line per time window. Accounts the gate does not apply to
  are sent on to the panel.
- "Sign out" reports success only when the server confirmed it. In a tab left open longer than the session,
  the click was refused, the page said "signed out" and the account stayed open.
- When a "stay signed in" cookie is found to be copied, the owner is told: a notification and an e-mail with
  the time and address, and one sentence at the next sign-in saying why every device was signed out.
- Thumbnails can no longer hold up the whole site. A crafted film and a hundred requests for its
  thumbnail used to occupy every Apache worker for half a minute. Now at most 4 requests wait for one
  thumbnail and 16 for all of them, the rest get an icon at once, and a file that could not be read is
  not tried again for a week. A new `<Proxy>` block for the virtual host keeps thumbnails to a few
  Apache workers (`docs/DEBIAN.md`).
- A crafted `.mp4` can no longer show a frame of somebody else's film, even one behind a password.
  Thumbnails are made by a separate small program that opens only ordinary picture and film formats,
  gets no secrets from the service, and has a memory, time and frame-size limit.
- A one-time picture has no thumbnail any more, because the thumbnail already showed it. Its owner sees
  an icon in the lists as well.
- A file name made of thousands of dots no longer stops every transfer for a third of a second.
- The marks that turn text around are removed from names of files and collections, so `gpj.scr` cannot
  be shown as `rcs.jpg`. Names in Arabic, Hebrew or with emoji are not changed.
- The blocked extensions now include `scr`, `com`, `pif`, `msi`, `lnk`, `hta`, `vbs`, `ps1` and `svgz`.
  The upgrade adds them once to the list saved in **Settings → Storage**; remove the ones you do not want
  blocked (`svgz` stays, like `svg`).
- Nobody can lock an account out of signing in any more. After ten wrong passwords the server asked
  everybody for a CAPTCHA, but the sign-in window did not show it, so the right password was refused too.
  The window now shows the CAPTCHA whenever the server asks for it.
- Moving an account to another e-mail address needs a press of a button on the page behind each link, so
  programs that open links in mail no longer agree for the owner. "No, this was not me" cancels the change,
  and so does any new password, a reset or a change of two-factor sign-in.
- Warnings about a new password, two-factor sign-in, the e-mail address, API keys and webhooks can no longer
  be switched off by the account itself, and saving the defaults for everyone asks for the password. A
  password set through a mailed link and every change of two-factor sign-in are announced as well, and all
  of them are written to the audit log.
- A password set by an administrator is announced as such, without the administrator's IP address.
- Only the owner of the installation can take the administrator role away from another administrator or
  delete the owner's files. Older password hashes are renewed at the next sign-in.
- A blocked account stays blocked. An activation link from before the block, or a new one asked for at
  sign-in, could switch it on again.
- A delete link saved by an old version in plain text works again, once, like the newer hashed ones.
- 5 GiB of the disk always stays free (a tenth of a smaller disk). Below that new uploads are refused with
  "no space", while downloads, the panel and the database keep working. A guest may upload 2 GiB per day
  from one network. Both limits are in **Settings → Storage**; 0 switches a limit off.
- Guessing a file's password no longer closes the file for everybody. After 100 wrong passwords from all
  networks together the right one was refused too, for an hour, to anyone. Now such a file asks for a
  CAPTCHA, or gives each network three tries an hour, and its owner is told that somebody is guessing.
- One request could make the server check 200 passwords and occupy the processor for half a minute. A
  request now checks at most 30, and one network 60 a minute (**Settings > Security > Passwords checked per
  minute**); the page sends the rest by itself.
- The name of a password-protected file is hidden until the password is given, on its page, in the report
  window and in the API. **Settings > Security > Password-protected files** switches this off. Such pages
  also stay out of search results.
- A password put on a file after it joined a collection now protects it there as well, in every mode. Files
  added before this release are asked for once, because nothing recorded how they got in.
- The upload token and file passwords are no longer accepted in the address, where the web server's log kept
  them.
- A link that expired or was used up no longer tells the file's name through the API.
- The CAPTCHA before a download now covers the ZIP of a collection as well, and "every Nth download" is
  counted per network, so a client without cookies no longer starts from one each time. People behind one
  address may see it more often. **Settings > Security > Embedded pictures without a verification** (on)
  keeps pictures placed on other sites visible.
- The page of a file, a collection or the plans no longer connects every visitor with the CAPTCHA provider.
  Its script is fetched only when a verification is really shown.
- A checkout in test mode is open to administrators only. The environment was a text field where any word
  except `production` meant the sandbox, and a visitor could get a real plan for play money.
- Payment keys never reach the browser. The form shows whether a key is saved, an empty field keeps it, and
  a key can be deleted.
- A moderator who manages ads can no longer turn an HTML or AdSense ad into a picture.
- Payment notifications to a provider that is not set up answer 404, bodies over 64 KB are refused, and
  refusals leave one audit line per time window.
- The list of blocked extensions may be written with commas, spaces, semicolons or in separate lines, and
  also as `*.exe`. Only commas worked before: anything else blocked nothing while the panel said "saved".
  Entries that can never match, such as `tar.gz`, are named and left out.
- A captcha without both keys of its provider can no longer be switched on. The panel showed it as on while
  the forms were open. Where that is already so, the dashboard and **Settings > Security** say it.
- The encryption of SMTP starts at TLS. On a new installation the field stood on "None", so the mailbox
  password crossed the network as plain text. "None" together with a user name now shows a warning.
- When `APP_SECRET_KEY` has changed, a red bar in the panel names the stored passwords that can no longer be
  read. Mail, payments and the captcha used to stop without a word.
- Without a configured sender the address is made from the address of the site, not from the `Host` header a
  visitor sends.
- A deleted account takes its data with it: messages sent and waiting, the name and e-mail in orders that
  were never paid, addresses held after an e-mail change and, when the owner deletes the account, the copies
  of files deleted earlier. Only paid orders keep the buyer, for 6 years (**Settings > Premium** or
  **Ads**).
- The text of a message is erased once it is sent, because it holds links with tokens. The log of the mail
  worker no longer names addresses.
- Addresses of guests in transfer allowances are kept for days, not for two years. Finished webhook
  deliveries go after 30 days, and addresses held after an e-mail change when their time is up; their owner
  may take such an address back earlier.
- While registration is closed, nobody can find out through the live checks of the sign-up form whether an
  address or a name has an account. Asking for a new password answers the same when the letter could not be
  sent.
- A moderator with the right to delete reported files can only delete a file that has an open report.
  Before, any file could be deleted that way, the owner's included, without a trace.
- The network address of a reporter is shown only to those who may see addresses, and the list of reports no
  longer carries data it does not show.

### Added

- **Large uploads go in parts and can be resumed.** After a broken connection the upload goes on by itself from where it
  stopped; after closing the tab it is enough to choose the same file again within a day. The size of a part and the
  time are in **Settings → Storage**. ShareX and the API work as before.
- **Films no longer stop at four viewers.** The upload server sends films and large previews; until now each one held a
  PHP process, four at most. A switch in **Settings → Storage** gives them back to PHP.
- **Blocked files.** Deleting a reported file can also refuse the same content for the future, under any name, and
  delete its other copies. Moderation → Blocked files lists them with the attempts to send them again; the staff is
  told about each. The file page and the API show the SHA-256 of a file.
- **Trash.** Moderation → Trash lists every deleted file with its owner, who deleted it and why, and restores it or
  deletes it for good. My files → Trash gives accounts back what they deleted themselves; **Settings → Storage** can
  switch that off. After deleting files in the panel, "Undo" stays on the screen for fifteen seconds.
- **Settings → General** has the time zone of the site. Hours on pages and in e-mails now carry its name
  (`22:40 CET`), receipts get the date the buyer saw, and the days of all statistics begin at local midnight.
  Before, PHP counted in UTC unless php.ini said otherwise. A new installation takes the zone of the browser.
- **Settings → System** sets how long the transfer log with IP addresses (30 days) and the daily sums of traffic
  (730) are kept.
- `scripts/set-setting.php` lists and changes the technical settings that have no field in the panel
  (`docs/DEBIAN.md`).
- **Settings > Site**: a new tab for the options of the public pages, starting with how many files one
  visitor uploads at once (3) and whether finished uploads come back after a reload (on).
- The upload page has "Retry all", "Copy with tokens" (names, links and delete tokens of all files),
  "Clear the list", and a delete button on every uploaded file.
- The folder for uploads cannot be placed inside `public/` or `data/`, or around them, neither in the panel nor
  in the installer. From `public/` everybody could fetch the files without their passwords and limits.
- `docs/API.md` describes the API for programs: the addresses, uploading, limits and errors, with examples
  for `curl`. The window of a new API key shows it with the address of the site and says what a key may do.
- With **Activation: approval by an administrator**, administrators get a notification about accounts that
  wait (one line for all of them; a letter can be switched on in **Settings > Notifications**), and the
  owner of the account gets a letter once it is enabled.
- The password window in front of the panel has "Forgot your password?". A reset link opened in a browser
  that is still signed in now shows its form instead of the account.
- Deleting ticked files or collections takes one request for every 200 of them, with a counter on the
  button, instead of one request per file that stopped at the limit of 60 a minute. The question names the
  first files, and the result says which ones stayed and why.
- "Select all" in the four lists of files and collections ticks everything that matches the search and the
  filters, on every page. The box in the heading ticks the page on screen.
- The list of subscribers has pages and a search box; it used to end at 200 people without a word.
- Reports are kept as proof: when a file goes, whether its owner deletes it, its time is up or its account
  goes, the report stays with the name of the file. A decision is stored with the person, the date and the
  reason, listed under **Moderation > Closed** and written to the audit log. The reporter's data is removed
  12 months after the decision (**Settings > General > Logs**).
- Deleting a reported file answers everybody who reported it, not only one of them. A report whose file is
  already gone is closed with one click, and the reporter is told.
- Before an announcement goes out, the panel shows how many accounts get it in the app and how many by
  e-mail.
- E-mails with notifications have a button that opens what they are about and a link to the notification
  settings.
- "Ad settings" in the footer of pages that ask for consent to Google ads: the answer can be changed at any
  time, and the question comes back after a year.
- **Rules, privacy and contact pages** (**Settings > Site**). You write them in the panel, one text per language,
  starting from a ready template; the days data are kept come from your settings, so they are always true. The
  footer links to the pages that have a text, the upload field and the sign-up form point to the rules, and the
  date of acceptance is stored with the account. Without texts nothing is shown. The template does not replace
  a lawyer: read it and make it yours.
- A wrong address shows a page of the site instead of the plain one of the web server. `/robots.txt` asks search
  engines to stay out of the panel and the API; `/.well-known/security.txt` names the contact address from
  **Settings > Site** and exists only when there is one.
- **Drop boxes**: a link through which somebody without an account puts files straight on yours. **My files > Drop
  boxes** makes one with a title, an end, a space limit and, if you like, a password. The files go to a collection of the
  box, count towards the space of its owner, and the owner gets a notification; whoever sends sees no files of others.
  Administrators can use them at once, groups get the new right **Drop boxes for files from people without an account**.
  **Settings > Site** limits their number, time and size, and 0 boxes per account turns them off. After the upgrade the
  upload server has to be restarted.
- **Options of many files at once**: ticked files get a **Change options** button for the end, the download limit, a
  one-time link, the password and an existing collection. Fields left empty change nothing. An administrator can do the
  same with files of others; that is written to the log.
- **Recently uploaded in this browser**: a guest who agrees finds the links to the last 100 files on the home page for
  30 days and can delete them there. The list stays in the browser. **Settings > Site** sets the days, 0 turns it off.
- **Folders and the clipboard**: a dropped or chosen folder is sent file by file, and the page then offers a
  collection named after it. Ctrl+V sends a picture or a file from the clipboard. **Settings > Site** limits how many
  files can be added at once (500) and can switch both off.
- **Options before the upload**: a password, an end, a download limit or a one-time link for the files that are
  about to be sent, also for guests. They hold from the first second; until now a file was open until its options
  were set afterwards. The choice, without the password, is remembered in the browser. **Settings > Site** can
  switch it off.
- **Short links**: `/f/ID` for files and `/c/ID` for collections, also in e-mails, ShareX, QR codes and the API. The
  old addresses work for ever. **Settings > Site > Links to files** brings the long ones back for a web server
  that does not read `.htaccess`.
- A link pasted into a messenger or a forum shows a card with the name of the file, its size and thumbnail. For a
  file with a password, an expiry date, a limit or a one-time link it says only that something is shared here.
  The card uses up no download and can be switched off in the same place.
- The page of a text file or of code shows its beginning (200 KiB, **Settings > Site > Links to files**) with a copy
  button, in UTF-8 or the older Windows encodings. HTML and SVG are still not shown. Recordings from phones
  (m4a, opus) have a player.
- The theme can follow the device. That is what a new visitor gets now; the button in the header goes through
  light, dark and "as on this device". **Settings > Site > Look** sets what visitors start with: choose
  "dark" there to have it as before.
- A magnifier in the header of the panel, also on a phone, opens the search of pages and commands that only
  Ctrl+K opened before. It now knows every page the account may open, with the parts of Moderation and
  Settings, and finds them without Polish letters too.
- The charts of traffic, sales and ads tell their values under the chart: the sums at first, one day after
  touching it, pointing at it or moving there with the arrow keys. A screen reader gets a table.
- **Settings > E-mail** shows the mail queue: how many messages wait, how many went today, which failed and
  why. A button sends a test message to your own address and says how it went, another one sends the failed
  messages again (`scripts/mail-worker.php --requeue-dead` does the same).
- **The dashboard shows the state of the service**: the file server, mail, housekeeping, free space,
  webhooks, reports and maintenance mode, each with what to do when it is down. When the file server or mail
  has been down for 15 minutes or space has run out, administrators get one message, and another one once it
  works again (**Settings > System**, 0 = never).
- With a free Google Safe Browsing key (**Settings > Security**) the program asks Google once a day whether
  browsers warn about the site, tells administrators when they start to and when it is over, and shows it on
  the dashboard. Nothing is asked without a key, and Google only learns the address of the site.
- **A history of the settings with an undo** (**Settings > System**): the last 50 saves with who changed
  which field, what it was and what it became. **Undo** brings the former values back the way an ordinary
  save would, and asks first when files would be deleted. Passwords, keys and the folder of the files are
  listed without their values and cannot be taken back there.
- **A letter about a sign-in from a new device**: when somebody signs in from a browser or a network the
  account has not used for 90 days, its owner is told, by e-mail at most once a day. The **It was not me**
  button in the letter signs everybody out, removes API keys and webhooks, stops the old password and leads
  to a new one.
- **Account > Signed-in devices** lists every browser the account is signed in with, not only the remembered
  ones, by a readable name, and each can be signed out alone.
- **API keys with rights and an end date**: a new key may upload, browse or delete, as ticked, forever or
  for 30, 90 or 365 days. The settings file for ShareX is offered for a key that may only upload. Keys made
  before keep full access and are marked so on the list. The API answers 403 with `needs` when a key lacks a
  right, and `whoami` lists the rights.
- **The API changes options and makes collections**: `PATCH /api/v1/files/{id}` sets a password, an end
  date, a download limit or a one-time link, `/api/v1/collections` lists, makes and fills collections, and
  `/api/sharex` takes `X-Expiry-Days`, `X-Max-Downloads`, `X-On-Limit-Action` and `X-One-Time` with the
  file. It needs a key with the new right to edit; the rights of the group apply as in the panel. Errors of
  `/api/v1` are always in English, and scripts of other pages can read the rate-limit headers. Everything is
  described with examples in `docs/API.md`.
- **An administrator can move an account to another e-mail address** (**Users > Manage**), for somebody who
  lost the old mailbox. The new address confirms it with a link valid for 24 hours, the old one gets a
  notice, and once confirmed every session, API key and remembered device of the account ends. Only the
  owner of the installation may do this to another administrator.

### Changed

- Browsers keep thumbnails and only ask whether they have changed, so lists of files open faster and use less
  data. A file that gets a password still loses its thumbnail at once.
- Pages of files and collections ask search engines not to list them, because a file is for those who got its
  link. **Settings > Site > Search engines** allows it again.
- The installer is a page of 316 lines instead of 1553: who may use it, the steps and the style have files of
  their own, the steps are tested without a browser and the page allows no inline styles.
- The right to an API action is checked in one place, the route table. About 60 repeated checks and 30 functions
  nothing used are gone, among them the reverting of an upload by an address of its own and
  `api.php?action=download`, which only passed old links on to the file server.
- The structure of the database is compared with the code once a day by the housekeeping, in three queries,
  instead of every five minutes by whichever visitor came along, who waited for about 300 queries.
- The code that upgrades the database left `Database.php` (5985 lines, now 830) for `src/includes/schema/`.
  Every version is a method of its own, indexes and foreign keys are listed in one place, and a normal page
  view no longer loads any of it. A new installation creates its database in half the time.
- The guides for upgrading and going back, moving uploads to another disk and joining several disks were
  rewritten and every command was tried on a clean Debian 13. Cron entries now read `/etc/default/filehost`, a
  proxy that ends HTTPS is explained, and everything about tests is in `tests/README.md`.
- Two downloads started at the same moment no longer end with an error for one of the visitors on MariaDB 11.6 and
  newer, and on older servers and MySQL a download cap, a one-time link and the limit of simultaneous downloads
  can no longer be exceeded that way. The upload server uses the READ COMMITTED isolation level; with a binary
  log, `binlog_format` has to be MIXED (the default) or ROW.
- One expired, used or spent file no longer blocks the download of a whole collection. The archive leaves it out,
  and the page marks such files before the download.
- A download cap set on a file counts when the file leaves in a ZIP of a collection, whatever the setting says.
  Existing collections start to use the caps of their files.
- Docker: the mail worker starts again by itself when the database was not ready after a restart of the machine or
  an upgrade; it used to give up after a few seconds and stay stopped. [docs/DOCKER.md](docs/DOCKER.md) describes
  a copy, restoring it and upgrading.
- Debian 12 (PHP 8.2 with MariaDB 10.11) is tested in CI.
- Maintenance mode holds the upload server too. New uploads, from the page and from ShareX, and new downloads get
  HTTP 503 with the text of the notice, the running ones finish, and the housekeeping removes no files meanwhile.
  Administrators work as usual and see a bar on every page while the mode is on.
- `api.php?action=health` answers `HEAD` too, which many monitors send, and with `&all=1` it also reports e-mails, free
  space and the housekeeping. [docs/DEBIAN.md](docs/DEBIAN.md#health) says how to set up an alarm from outside.
- `api.php?action=health` answers 503 when the database or the upload server does not work, and says which one.
  Until now it always answered 200, so a monitor that looks at the code starts to work and may begin to report.
- When the database does not answer, pages say that the site is temporarily unavailable (HTTP 503) and no longer
  that the file does not exist. The APIs answer 503 instead of "invalid key", a list the database refused is an
  error and not an empty list, and "delete all my files" no longer reports success when nothing was deleted.
- Pictures embedded on other pages no longer count towards the limit of simultaneous downloads, so a forum post with
  two photos shows both, also while the reader is downloading a file. Browsers keep an embedded picture for 10
  minutes (Settings → Storage), and seeing it again in that time is not another download; view counts will drop.
  A password or an expired link takes effect for such a reader after that time.
- When every place for previews is taken, a request waits up to 3 seconds for one instead of failing at once. The
  player on the file page tries again by itself from the same place, and says why when it gives up. A film no longer
  stops half-way in a group with a transfer allowance.
- The upload page shows the size limit that really applies. A group with 0 takes the limit of the site; until now
  the page showed "Max. 0 MiB" and refused every file, and members of a paid group left at 0 were held to the limit
  of the ordinary group. Plan cards show the same number.
- The upload page asks the server about a file of 8 MB and more before sending it, so a full account, a session at
  its limit or a file that is too large is told at once and not after an hour. When the server refuses an upload
  that has begun, the reason now reaches the browser and ShareX through Apache.
- A banned address and a switched off account are told so when they upload. A correct API key is no longer called
  wrong while the database is busy.
- A moderator gets the larger number of files per upload session of the two groups, also when one of them is left
  at 0 (the general setting).
- An interrupted download can be resumed. The same download link works for 24 hours in the network it was issued
  to, also for programs that fetch a file in several parts. A file with a download cap or a one-time link can only
  be finished, within an hour of the break. Both times can be changed or switched off in Settings → Storage. The
  upgrade adds an index to the table of downloads.
- A download counts once, when the whole file has been sent; a part of a file alone is not a download. A download
  that broke off just before the end takes up a place in the download cap, so breaking the connection no longer
  gets around it. Files that left in a broken ZIP of a collection count as well.
- Upload and download tokens work in the whole network they were issued to. A phone that changes the end of its
  IPv6 address no longer loses an upload that has begun.
- Languages added in the panel are plain data in `data/lang`, no longer PHP files in `src/lang`. Adding one
  now also works where PHP cannot write to the program (Debian, Docker), and an update leaves them alone. The
  upgrade copies existing ones; the old files stay for a return to the previous version.
- A text missing from a language is shown in English, not in Polish. **Settings → Languages** counts only
  texts that this version really uses, offers the missing ones as a file, and an upload can be added to the
  texts a language already has. Your own version of Spanish or Chinese can be taken back to the original.
- When the disk with the files is not mounted, a file page answers 503 "not available right now, not deleted"
  instead of 404 "deleted", uploads are refused and nothing is removed by the housekeeping. The dashboard says
  so. A small file `.filehost-storage` in the uploads folder marks the right disk; the program makes it by itself.
- **Settings → Storage** shows whether the upload server can write to the folder, and why not.
- Deleted files are kept for 14 days, so a mistake can be undone. The upgrade turns this on when it was off
  and the housekeeping works; set **Settings → Storage → Trash** to 0 to delete at once.
  The files are moved to `uploads/.quarantine/` instead of being copied to `data/file-quarantine/`, which
  costs no time and no space whatever their size, and together they take at most 10 GiB. Older copies stay
  usable. `FILE_QUARANTINE_PATH` on another volume still copies, and now compares the copy with the original.
- Downloading your own file or collection no longer uses up a one-time link or a download cap, and works after the
  link has expired. The download counter does not grow from the owner's downloads; the transfer allowance of the
  group still applies.
- The options of a file and of a collection change only what was edited. Saving a new password or name used to
  reopen an expired or used link without a word and to move its end date. A closed link now says why it is closed,
  with **Extend** and **Activate again** next to it, and the lists mark expired links and used-up caps.
  `user_set_file_options` and `user_update_collection` treat a field that is not sent as "leave it".
- A download cap not above the number of downloads so far is refused, with that number in the message.
- Automatic removal no longer works backwards. A shorter period, set in **Settings → Storage**, in a group or by
  making another group the default, counts from the moment it is saved, so files already on the server stay
  for the full new period. Before, a year-old file could go within 15 minutes and nobody was warned.
- A smaller file size limit, in a group or for the whole system, applies to new uploads only. It used to delete
  larger files already stored after 15 days. The new switch **Also remove files larger than the allowed size**
  brings that back; it is off after the upgrade.
- Before a change of a group, of an account's group or of **Settings → Storage** that would delete files, the panel
  shows how many files and accounts it reaches and asks.
- Owners are told what an account limit removed, by bell and e-mail, and a warning about files over the size limit
  says so instead of speaking about the quota. Warnings about files at the end of their period come in one letter
  with a list of dates; **Settings → Notifications** sets how many days it takes in.
- The settings for accounts over their limits and both collection settings moved from **Security** to **Storage**.
  The button for removing old and large files by hand is always there for administrators.
- The list of files without downloads counts pictures shown on other sites and files taken in a ZIP, and may go
  back further than 30 days.
- The housekeeping runs every step on its own: a broken quarantine folder no longer stops retention, warnings
  and payments. `scripts/cleanup.php` exits with 1 when a step failed. The dashboard and **Settings → System**
  show what failed and when it last worked. A failed run is repeated after 1, 2, 4... minutes instead of
  every minute. On a new installation the upload server runs it without cron.
- Links in warning e-mails sent by the housekeeping have the address of the site, and the e-mails carry its
  name. They used to say `/panel.php?tab=myfiles` and "TryHackX Files".
- The upload server compares the folder with the database once a day and shows the result in
  **Settings → Storage**. `scripts/check-storage-integrity.php` lists folders that belong to no file, and
  `--remove-orphans` deletes them.
- A second upload server with the same data directory refuses to start.
- An ordinary sign-in now lasts 8 hours without a click instead of about 24 minutes. Settings > Security >
  "Sign out after inactivity" changes it. The panel password window is limited to 480 minutes and never
  outlives the sign-in.
- A page left open renews its security token by itself and repeats the action once, for the same account
  only. A remembered device whose last answer got lost on the way has 10 minutes, not one, to ask again.
- The thumbnail of a new picture appears about a second sooner. A failure leaves one line in the
  service log with the file id and the reason, at most once a minute.
- After a change of the thumbnail size every picture is made in the new size, also the ones viewed in
  the same minute. A thumbnail of a file deleted while it was being made is removed, and orphaned ones
  are swept once a day.
- `FILEHOST_THUMB_MAX_MEMORY_MB` (1024) limits the memory of one thumbnail process.
- A compressed file such as `photo.jpg.gz` or `film.mp4.gz` is stored as an archive, not as a picture or a
  film, so its page no longer shows a broken preview. The upgrade corrects files already stored.
- Picking many files at once no longer drops the ones over the session limit. All of them are listed, three
  go at a time and the rest wait. Without a CAPTCHA the next session opens by itself; with one the queue
  stops and asks once per batch. The number of files is gone from the upload card, since it limits no single
  choice any more, and the session line shows only when there is a CAPTCHA.
- The links and delete tokens of finished uploads come back after a reload of the page and go with the tab.
- Files can be dropped anywhere on the upload page, and pulling the page down on a phone no longer reloads it.
- A file lost with the network goes again by itself when the network is back, three times at most. Stopping
  a big or a long upload takes a second click. The time left is written as "12 min" or "1 h 5 min".
- Messages look the same on every page: errors are red with a cross, long ones stay longer, and they wait
  while the pointer or the focus is on them.
- The link for changing the e-mail address lives 60 minutes instead of 15, both messages say so, and the
  panel names the mailbox to open. Settings > Security > "E-mail change link valid for" changes the time.
- The user list tells blocked accounts from those that wait for an e-mail confirmation or an administrator's
  approval.
- The audit log keeps the name of a deleted account or group, the value of a removed ban, and the reason,
  length and addresses of a block.
- All pages share one verification window. The panel shows it for its own downloads too, so "Download" in
  the lists works with a CAPTCHA before every download.
- A collection with a password shows its files, thumbnails and pages after the password, for an hour and in
  this browser only. A file opened from that list has its own address, which works without the password of
  the collection, as before.
- A refund takes back exactly what the order paid for: the unused part of an extended plan, or the whole
  plan, with the earlier one restored when it is still valid. The panel says which before anything is sent.
- Orders that were paid but cannot be delivered have their own filter, **Needs attention**, with the reason
  in words, a **Try again** button and a refund. The buyer hears that the money arrived and not to pay twice.
- Buying another plan while one is running needs a ticked box saying which plan is lost. A plan held without
  an end date cannot be bought again.
- Plan and package prices are typed as money (`19.99`), the currency is chosen from a list, and the plan
  list shows what the checkout charges. A plan or package in another currency than the checkout is not sold.
- After a payment the page asks for the result by itself for a minute and then says what happened.
- Extra ad placements for a running ad cost only the days that are left. A stronger boost turns the time of
  the weaker one into its own; a weaker one waits until the stronger ends.
- An ad paused by an administrator gets its time back, with the reason in a message to the buyer. Ads of a
  deleted account that are paid for run to their end.
- An account may keep 5 unpaid ad drafts, and a draft untouched for 14 days is removed. Both are in
  **Settings → Ads**; 0 switches a limit off.
- Bulk grants leave out people on another paid plan unless you say otherwise.
- Lists in the panel are drawn again only when something in them has changed, and the keyboard stays on the
  button it was on. Behind Apache's compression the check for "nothing new" never worked, so every open
  panel fetched and redrew its whole list every 20 seconds.
- A list that cannot be loaded says why and has a "Try again" button; a failed refresh in the background
  leaves the rows alone. Before, a lost connection could look like an empty list of collections or ads.
- `%` and `_` in the search boxes are ordinary characters: "report_2026" no longer finds "reportX2026".
- Columns of lists cut into pages (reports, audit log, payments) are no longer sorted by a click, which
  touched only the page on screen. Both lists of collections are sorted as a whole.
- Settings are saved whole or not at all, and the panel says when the database refused. A number left empty
  keeps its old value and is named in the message: it used to become 0, and 0 switches the panel password
  off or removes files without the grace period. To switch something off, enter 0. Numbers outside their
  limits are named too, with the value that was saved.
- A form in **Settings** filled in for longer than ten minutes asks for the password in a window and is then
  saved. It used to be thrown away. Unsaved changes are marked next to the Save button, and leaving the page
  asks first.
- When the same tab of **Settings** was changed elsewhere in the meantime, the older form is not saved over
  it. The panel says so and shows what was typed; saving again replaces the other change.
- Files of a collection can be sent to the top or to the end with one click. The new order is saved once,
  half a second after the last move, instead of one request per step that stopped at the limit.
- Helpers see only the buttons of the collection lists that work for them. With the right to delete all
  collections the bin works on a single row too.
- An account nobody confirmed is removed 7 days after its activation link expired, so its name and address
  are free again. **Settings > Security** changes the number of days; 0 keeps such accounts. Banned
  accounts, accounts waiting for an administrator and accounts with files stay.
- A click beside a dialog no longer throws away what was typed into it, and Escape or the cross ask first.
  A new API key, a webhook secret and the backup codes stay on the screen until their dialog is closed
  with a button.
- Refunds, deleting a reported file, rejecting a report and approving an ad say what they are about: the
  buyer and the plan, the file and the reason, the ad and its places.
- "Take the plan away" asks first, with the plan and its end date, and shows only for people who have one.
- **Visitors who have not picked a language see the site in the language of their browser**, when the site
  has it. The panel promised that, but once the general settings had been saved everybody got the default
  language. **Settings > General > Follow the language of the browser** turns it off.
- Dates name the month and sizes use the decimal sign of the language of the page (`10 paź 2026`, `Oct 10,
  2026`, `2,40 GiB`), the same in pages, tables, notifications and messages. A language added in the panel
  can set both (`common.date_format`, `common.months`, `common.decimal_separator`).
- Panel pages are a quarter of their former size (the Account tab: 39 KB instead of 284 KB). A page carries
  only the scripts its tab uses, their texts and the dialogs they can open, so ordinary accounts no longer
  receive the administrator's.
- The moving background stands still in the panel and on phones. Settings > Site > Appearance stops it on
  the public pages too.
- The panel loads the scripts of plans, payments and advertising only on the screens that use them, up to 140 KB
  less for everybody else. The unused public action `premium_plans` is gone.
- Lists in the panel never have to be scrolled sideways: one that does not fit its box, on a phone or in a
  narrow window, becomes a column of cards with the whole name, the values and the buttons.
- On phones the tabs of Settings and Moderation stand in one row that scrolls, and the buttons of a long
  dialog (filters, groups, plans) stay at its bottom edge.
- Violet texts and links are a little lighter in the dark theme and darker in the light one, and so are the
  grey hints and the green, amber and red labels in the light theme: every small text now has the contrast
  the accessibility rules ask for. A style sheet of your own that colours text with `--accent` should use
  `--accent-text`; `--accent` is for fills and borders.
- Buttons use the font of the page; until now they were set in the default font of the browser.
- The guide for a shared server closes a gap: the PHP pool it described could be used by every other site on the
  machine to run code as the account of this one. The socket now opens only for Apache
  (`docs/DEBIAN.md`, "Service account"); an existing pool needs the same three steps.
- Every page has one main heading, a main part and a "Skip to content" link, and the tab of the browser names
  the tab of the panel. A theme of your own that styles `.settings-section h3`, `.stat h3` or
  `.delete-section h3` has to follow the new levels (`h2`, `strong`, `h2`).
- Unused texts, styles and scripts of the panel are gone. The old address for cleaning files by a plain form,
  which only ever answered with an error, and the setting `email_verification_required`, which nothing read, went
  with them.
- The script of the home page is split into parts, and what makes collections is loaded only for signed-in people. A
  cache or a proxy that lists the scripts by name has to know the new ones (`upload-*.js`).
- The script of the file lists in the panel is split as well: all files, own files, filters, collections and options.
  Somebody without the right to all files no longer downloads the part of the administrator.
- The styles of the price list have their own sheet, `premium.css`, loaded by that page only, and lists in the contact
  text for advertisers are indented as on the page of plans.

### Fixed

- A database moved from MariaDB to MySQL passes the check of its structure: the two servers name the default rule of
  a foreign key differently.
- On a phone the buttons of a row stay at the right edge in every table of the panel. In reports, plans, codes,
  subscribers, keys, webhooks, bans and transfers they were off the screen until the table was moved sideways.
- The installer counts the free space to keep on the disk that was chosen for the files, not on the one the
  program is on, and Firefox no longer reports an error in the pattern of the user name.
- A file deleted in the panel leaves the disk at once even when older deletions wait for another try.
- A repair of the database no longer resets what an administrator chose. One moderator without the
  Moderator group was enough to delete the limits of that group and give back the permissions taken from it.
- An upgrade from schema 53 or older no longer stops at webhooks or collections of deleted accounts, and an
  index a foreign key needs can be repaired. A missing basic table is reported by name.
- Two indexes were added for the housekeeping and five that repeated other indexes were removed.
- An installation moved to an account of its own could not read `/etc/default/filehost`, so a cron entry did nothing.
- One long file name among the most downloaded no longer squeezes the traffic chart into a strip.
- The traffic chart no longer shows zeros for hours it does not know: hours are drawn for up to 7 days within
  the log of single transfers, days otherwise, with a note. Swapped dates are put in order, a wrong date is
  refused, and on an hourly chart you can see which day a bar belongs to.
- Every part of the dashboard loads on its own and says what went wrong in its place instead of staying on
  "Loading…". The dot of the live tables goes grey after three refreshes without an answer. A slow answer to
  an older choice no longer replaces a newer chart.
- Charts put every transfer and payment under its own day whatever the time zone of the database, also across
  a change to summer time. Tiles, tables and charts of ads and sales cover the same days.
- **Moderation → Tracking**: the number of hours works without a threshold too, stays within the log, and the
  tile called "today" says that it means 24 hours. A low threshold lists 200 addresses and says how many there
  are; it used to print every address on one page. IPv6 addresses are shown whole.
- The audit log tells moderators the real time entries are kept, not always 30 days, and Tracking no longer
  offers them a link to a list only administrators can open.
- **Change group** saved without a change no longer turns paid time into a plan without an end. The window
  shows until when access is paid, warns that another group ends it, and has a box for "without an end".
- A short loss of the connection can no longer take a paid group away: without the list of groups the window
  does not open.
- A group sold by an enabled plan cannot be deleted. When people have paid access to a group, their number is
  shown first, and afterwards each of them is told.
- An emptied storage limit of an account is really removed.
- Speed limits are labelled KiB/s, MiB/s and GiB/s, which is what they always were. "10 Mb" meant 10 MiB/s,
  over 80 megabits. **Look through the limits of your groups**, in case they were typed as megabits.
- The group form follows the same rules as the server, so a permission that would be dropped cannot be ticked,
  and a box ticked by mistake no longer clears the ones below it for good. The preview of a group lists every
  kind of permission.
- **Grant a plan** starts with nothing chosen and offers only plans that can be granted, the free one last. The
  bulk grant forgets its preview when anything in the window changes, and finds ordinary accounts when the
  default group is chosen.
- A language with a three-letter code (such as `fil`) works in e-mails and is chosen by the browser setting.
- A language that could not be saved no longer switches off the languages of future versions.
- The installer finishes with any table prefix. With a prefix other than `fh_` it created the tables and
  then stopped at the settings. It also has no time limit while it creates the tables.
- Installing again over a database that survived keeps its settings: only the missing ones are added. Before,
  registration, limits, CAPTCHA and mail silently went back to the defaults.
- A new installation really gives every account 500 MiB, as the installer always promised (it was unlimited),
  and the last screen says so, together with the uploads directory and the state of e-mail.
- An administrator that already exists is accepted only with the right password. A different one used to be
  skipped with a green tick, and signing in was then impossible.
- A changed uploads directory asks for the connection test again, so the typed path is the one that is saved.
- The error log says why the installer answers "Not found": a used secret or an address that is not allowed.
- Mail goes through the mail server of the machine when one answers during the installation.
- An upload cut off by a restart, a lost connection or a full disk leaves nothing behind. Its folder and the
  space reserved for it used to stay for up to a day, and a stop of the service waited for it without end.
- A file set to disappear after its last download is deleted even when the server was restarted in the
  second between the two.
- Uploads from ShareX appear on the list of active uploads and can be stopped there.
- The site keeps working when `data/` cannot be written to, for example on a full disk. Every page used to
  answer "is being upgraded".
- Changing the uploads folder in the panel can no longer break a `config/config.local.php` edited by hand: an
  entry written in an unusual way is left alone and the panel asks to change it by hand. A relative path is
  checked and created in the project, not in `public/`.
- The upload server reads the database password from the same line as PHP, not from a commented one above it, and
  accepts it in double quotes.
- The Debian installer opens storage folders with a space or a percent sign in their path to the services.
- Opening the options of a file from the list of all files and saving no longer switches off "delete after the last
  download".
- The warning in the window that removes files by hand has a frame and colour again.
- A file restored from the quarantine is no longer deleted again at the next housekeeping because of its age.
- Turning the removal for accounts over their quota off and on again starts a new grace period with a new
  warning. Files used to go at once.
- The system file size limit is compared with the limits of all groups, not only Guest and User.
- Deleting a file whose address was typed in the wrong letter case no longer leaves its data on the disk.
- The panel gate accepts passwords longer than the current maximum length, like the sign-in form does.
  Lowering the limit could lock an administrator out of the panel.
- Signing in while another request of the same page was still on its way could sign you out at once: the
  late answer replaced the new session cookie, and the "stay signed in" one as well. The old session number
  now stays valid for 30 seconds as an empty session that changes no cookie.
- Opening the upload page no longer uses up an upload session. The eleventh tab opened from one network
  within five minutes could not upload anything. The page now asks for a session with the first file, waits
  as long as the server says and goes on by itself.
- The link of an uploaded file appears at once instead of after one more request, which could hang while
  other files were still going.
- A file that could not be uploaded can be picked again. The words "click to retry" are a button.
- After signing in on the upload page the "Create collection" button and the notification bell appear without
  a reload.
- The new address got two messages about the same e-mail change.
- A ban from **Users > Bans** lasts as long as chosen. It lasted 60 times longer: one hour became 60 hours,
  30 days almost five years. Check the timed bans added there before this release, their end dates are still
  wrong.
- Blocking an account for an hour or a day switched it off for good. It now comes back by itself, the person
  sees the reason and the end date at sign-in, and enabling the account earlier also takes off the bans of
  its e-mail address, name and IP address. An account switched off with "Deactivate" still waits for an
  administrator.
- The list of bans showed only the 20 newest. It has pages and a search box.
- An administrator can no longer block the address they are using, and one who is already signed in keeps
  the panel even from a blocked address.
- A blocked address sees the reason and the end date on every page, not only on the home page, and at
  sign-in.
- The panel says exactly what was blocked together with an account, and warns when its IP address is not
  known. The address is now also taken from remembered devices and the sign-up.
- Searching accounts by an IPv6 address finds every account from the same network, by files and by sign-up.
- Ban reasons longer than 255 characters are cut instead of failing, malformed addresses are refused, and
  names as short as the site allows can be banned.
- In a database that started before 2.76.4, signing up could end with "Database error" when accounts did not
  need confirming by e-mail.
- A mistyped password of one file gave a shorter ZIP without a word and spent a one-time link. Nothing is
  downloaded now: the wrong fields are marked, and "Download without these files" is a choice. One field
  fills the password for all files.
- "Apply to all uploaded files" could leave some files without a password and still report success. It is
  one request now, and the window names the files that were left out.
- A protected film stopped an hour after the password was typed. The permit now lasts as long as somebody is
  watching, and ends at once when the password changes.
- After a wrong password the Download button sent the same password again and used up another try.
- A refused download keeps the visitor on the page of the file or the collection, with a sentence in their
  language, instead of a white page with `{"detail": ...}`. The page checks the limit of downloads at once
  and the transfer allowance before it leaves, with the same rules as the upload server; the server itself
  sends a browser back to the page with the reason. Programs still get the status code and JSON.
- "Buy" pressed without signing in, twice, after a long pause or during maintenance returns to the plans or
  the ads with the reason. A link from an e-mail opened during maintenance shows the maintenance page.
- A collection unlocked more than 15 minutes ago asks for its password again, a double click on "Download
  all" starts one download, and a broken connection is no longer described in English technical words.
- The API says "not found" for a missing file instead of "malformed JSON", and mistakes of the client no
  longer fill the error log. A page number beyond any list returns an empty list instead of an error.
- When an ad blocker stops the CAPTCHA, the window says so and offers to try again, instead of leaving an
  empty place. The same goes for sign-in, sign-up and the panel password.
- A second try to sign up after a refusal gets a new CAPTCHA; the old answer could never work twice.
- After a wrong file password the page asks for the password again instead of spending the verification on
  the same wrong one. Enter works in the field for the delete token. A deletion confirmed too late asks
  again instead of calling a good link wrong.
- Przelewy24: a payment waiting for verification was treated as unpaid, and a returned one as paid.
- A refund whose answer got lost on the way was reported as failed and could be sent twice. It is now
  checked with the provider until it is clear, also when it was made in the provider's own panel.
- An ad could be paid for in a place that was full or switched off, and approved without a picture or a
  valid payment.
- Buyers had no way to delete a draft, remove an unpaid placement, return to a payment they had closed or
  buy a rejected ad again. All four are now on **My ads**, also while sales are paused.
- A banner upload that failed did not stop the payment, and trying again made a second draft.
- PNG and WebP banners keep their transparency, and a new banner replaces the old one everywhere at once.
- Reminders about an ending plan or ad no longer come on the day it was bought.
- Emphasis in descriptions no longer breaks links and code that contain an asterisk.
- An administrator who had kept the list of files open for half an hour could not delete anything
  ("Connection error"). Deleting now asks for the password in place and goes on.
- Files that search, a filter or a deletion took off the list are no longer still ticked for deletion.
- After the last row of the last page is gone the list shows the page before it instead of "No files". The
  same goes for collections, reports, notifications, bans and users.
- "My files" says when it shows only the newest 5000 files, and how to reach the older ones.
- Coming back to the list of files with the browser's "Back" button searches for what the search box says.
- **Settings > Premium** and **Ads** arrive with their values. Pressing Save before a script had filled them
  in switched the sales off and erased the texts. Switching a plan on or off keeps a text that is being
  written.
- Saving notification choices from a list that did not load is refused; it used to clear them. A choice
  about a kind that an administrator switched off for a while is kept.
- Opening **Settings > E-mail** no longer replaces a sender whose domain differs from the address of the
  site. An empty or wrong sender, and SMTP without a server, are refused, because no mail could go out.
- After changing the folder for uploads the form shows the new folder. It showed the old one, and the next
  save changed it back. Reloading the page after saving no longer asks to send the form again.
- The `.sxcu` file for ShareX gave links ending in `$json:id$`, because it mixed the old and the new syntax.
  Download it again with a new key, or in ShareX change the four fields from `$json:id$` to `{json:id}`.
- A list of API keys, webhooks or languages that could not be read says so instead of looking empty, and an
  unreadable state of two-factor sign-in is no longer shown as switched off.
- Switching two-factor sign-in on or off and new recovery codes say beforehand that the other devices are
  signed out and the API keys deleted, and afterwards how many keys there were.
- A webhook address that is refused comes with the reason: the port, a home or server address, an unknown
  domain, or an incomplete address.
- Embedded pictures, previews and `/api/v1` answer `HEAD`, so forums and link checkers no longer take them
  for broken. It counts no download.
- `/metrics` also counts webhook deliveries that are being sent (`processing`).
- Signing up on a phone or a laptop showed nothing after the button was pressed, because the message was out
  of sight at the top of the window. It is now brought into view, and after a success the form is gone.
- After a first mistake in the sign-up form every further try was refused, because the same CAPTCHA answer
  was sent again. The invisible reCAPTCHA v3 is asked for an answer at the moment of sending, so filling the
  form in slowly no longer fails.
- Two different passwords are no longer accepted when signing up.
- The second activation letter arrived as unreadable code without a button.
- A user name with a wrong character is no longer called "taken"; the form says which characters are
  allowed.
- Asking for a new password again within five minutes no longer uses up the attempts, which used to close
  the recovery for two days. A refusal says in how many hours the next request is possible. After setting a
  new password signing in works at once, also after ten mistakes, and three mistakes while changing the
  password no longer block it for four hours.
- Opening a tab of the panel without being signed in leads back to that tab after signing in.
- The plans page and links to the sign-up form say that registration is closed instead of offering a form
  that is refused.
- Pages for visitors no longer ask the server for the settings of the account window until it is opened. The
  unused address `api.php?action=captcha_config` is gone.
- "Add to collection" no longer disappears from every row after it was used once.
- "Edit" after making a collection opens it even when search, a filter or another page hides it.
- "Copy" next to a new collection and a new Premium key says that it copied.
- Without the right to see owners the collections no longer all read "account deleted".
- In "My collections" the filter "only empty" works together with the other ones, and a limit of zero
  shows among the active filters.
- A group with filters for its own collections but not for its files gets the "Filters" button. A group
  without collections no longer sees an empty section for them.
- An error inside a dialog stays until the next attempt; it used to vanish after three seconds.
- Closing a dialog opened from another one puts the keyboard back on the button it came from.
- Long file names wrap in the questions, so the end of the name can be read before it is deleted.
- Refusals while a picture or a file is shown in a page are plain text instead of text announced as JSON,
  and the remaining fixed English messages follow the language of the page.
- A language picked in the header stays: it is saved with the account of whoever is signed in. It used to
  last until the next click.
- The panel is loaded again in the new language as a whole. Before, half of its tables stayed in the old one
  and the numbers of the statistics turned into dashes. Unsaved settings are asked about first.
- The first page after coming back with "stay signed in" is in the language of the account.
- Tables sort dates and long numbers by their value also when they are written the American way.
- A warning that somebody removed from their notifications was announced and e-mailed again with every
  housekeeping, every few minutes. It is now sent once.
- On a phone the button that deletes a notification was invisible but worked, so touching the right end of a
  row deleted it instead of opening it.
- An announcement by e-mail that no account would get reported success and emptied the form. It now says so
  and keeps the text. A message in HTML that has no text left after cleaning is refused.
- Mails to an account made on the English page, and the reset of its password, are in English. The footer of
  an announcement is in the language of whoever reads it.
- Moderators hear about advertisements and reports only when they may open them.
- Reading the notifications in the panel puts the bell out, **Clear** removes only what was read, and a
  deletion that was refused says why.
- A notification that could not be stored, and an invalid sender address, leave a line in the server log.
- **An hour without the mail server no longer loses every waiting message.** Messages are tried for 48 hours
  (a setting), a link that has expired in the meantime is not sent, and a server that refuses an address for
  good ends the tries at once.
- A mail server that confirms slowly no longer delivers the same message up to eight times, and neither do
  two workers started from cron.
- A message that kills the mail worker is given up on after its last try instead of holding up the queue.
  Stopping the service lets the message on its way finish and gives the rest back to the queue.
- A long subject in Chinese was not sent at all; long subjects are now written the way every mail program
  reads.
- Plans, packages and promotion codes that are off say "Inactive" again instead of the raw name of the text.
- The names of files in a shared collection show in full on a phone; files that differ only at the end of
  the name used to look the same.
- With a phone held sideways the button of the collection password dialog was outside the screen.
- In Settings > Storage the result of checking the folder is visible on a phone.
- The account button no longer drops to a row of its own on the smallest phones.
- Moving through the panel with the Tab key always shows where you are, also on switches and boxes to tick,
  and a screen reader says which switch it is.
- In the light theme the scroll bars are grey instead of nearly black.
- A screen reader hears what is new in the bell, why a form of the account does not go through, a wrong
  password at the password gate, and the name of an advertisement without a description.
- A banner no longer pushes the page down when it arrives, so nobody taps it instead of "Download".
- Repeating a password no longer says "the passwords differ" while the repeat is still being typed.
- Enter sends every dialog of the panel and the three forms of two-factor authentication. In a search field
  inside a dialog it does nothing, in a field with several lines it starts a new line.
- Every field, list of units and slider in the panel has a name for a screen reader, and a chosen range,
  filter or tag is announced, not only coloured.
- An advertiser without a mouse can place a banner in its frame with the arrow keys.
- On a phone the names of ad places in Settings > Ads were covered by the size fields.
- One thing has one name in every text: two-factor authentication, upload server, e-mail, sign in and sign
  out. Labels no longer Capitalise Every Word, one day is "1 day", and the Polish texts lost their jargon and
  long dashes.
- A refused name or password gives the number that is really set in Settings > Security. A long password with
  accented letters used to be refused with "at most 1024 characters", although the limit is 72 bytes.
- Messages about the "I am not a robot" check no longer name reCAPTCHA when another provider is used.
- The description of the activation address in Settings > Premium says that `reference` is required, as it always
  was, and no longer advises changing the security policy in `.htaccess`, which never helped.
- A document opened in the panel keeps a point with several lines whole and the numbers of its lists.
- The example path of PHP in Settings > System is that of the program, not of PHP-FPM, and saving a path of
  PHP-FPM or CGI says that the housekeeping cannot use it.
- An unknown sub-tab in the address of the settings opens the first one instead of an empty form that "saved".
- A window without a message no longer has a gap above its first field.
- A password that is too short for a collection or a file on the home page is refused in the language of the page,
  not in that of the browser.

### Upgrade notes

- Schema 68. An extra ad placement that ran without an end date gets the date of its ad.
- Check **Settings → Premium → Payment plugins** if you sell plans or ads: anything but `production` in the
  old environment field meant test mode, and test mode now sells to administrators only.
- If PHP keeps its sessions in a directory cleaned by the system (Debian's default
  /var/lib/php/sessions), raise session.gc_maxlifetime in php.ini to the inactivity time as well; a pool
  with its own session.save_path needs nothing (docs/DEBIAN.md).
- The unit `filehost-upload.service` changed (`OOMPolicy=continue`, lower memory limits): run
  `sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh` after copying the files. Add the `<Proxy>`
  block from `docs/DEBIAN.md` to the virtual host and reload Apache. Then open a list with a new
  picture and a new film: icons instead of thumbnails mean the memory limit is too low, and the
  service log says so.
- Check **Settings → Storage** after the upgrade: the space kept free, the daily limit for guests, the days
  deleted files are kept and the space for them. In Docker the container now gets 40 seconds to stop.
- Films need the new proxy rule for `api/preview`. It is in `public/.htaccess`; if you copied these rules into
  the virtual host, add it there too, or switch the option for films off in **Settings → Storage**.
- Load the settings again in a panel that was open during the upgrade. A form from before it saves nothing and
  says so.
- The upload server is now `upload_server.py` together with the folder `sidecar/`. If you copy single files, copy
  both; the service, its name and its settings stay as they were.
- The Python package `bcrypt` is no longer needed. Delete tokens of new files are stored as SHA-256 digests;
  older ones keep working. After going back to an older version, guests cannot delete files uploaded in the
  meantime with their token.
