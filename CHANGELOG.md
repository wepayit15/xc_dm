# XC_DM changelog

XC_DM is a self-hosted build of XC_VM 2.7.4 (Vateron Media, AGPL-3.0) for Ubuntu 24.04.
It runs with no licence, no external downloads and no closed components. Each version ships as:

- `xc_vm-selfhosted-vNNN.run`: the one-file installer for a new MAIN.
- `xc_vm-selfhosted-vNNN-hotfix-main.tar.gz` and `…-hotfix-lb.tar.gz`: update an existing MAIN or load balancer with `tar xzf FILE -C / --no-overwrite-dir`.
- `xc_vm-selfhosted-vNNN.zip`: the build kit (patches, build scripts, open fanout daemon source, tests).

Versions are listed newest first.

**Current stable: v042** (marked stable 2026-12-20). Use v042 for production installs.

**v042 is the fast-zapping, on-demand-safe baseline.** Its measured start times, the settings that belong to it, what each later version changes (v043–v050) and how to go back to it are in [docs/V042-BASELINE.md](docs/V042-BASELINE.md). Later versions are judged against it: none of v045–v050 changes the start path.

---

## v105 — iStream wordmark: remove the outer glow

### Changed
- **Removed the outer glow/shadow** from the login wordmark — clean ice-white letters, no halo or flicker, cyan "i". Asset version v8.
- Code: `Public/assets/admin/xcvm/login-nebula.css`, `Public/Views/admin/login.php`, `Public/Views/reseller/login.php`.

## v104 — iStream wordmark: ice-white electric

### Changed
- **Dropped the chrome/metal wordmark for a clean ice-white one with an electric-blue glow** that flickers like a thunder spark. Clear bright letters, no bevel or metal. Asset version v7.
- Code: `Public/assets/admin/xcvm/login-nebula.css`, `Public/Views/admin/login.php`, `Public/Views/reseller/login.php`.

## v103 — iStream wordmark: crisper, less faded

### Changed
- **The 3D chrome wordmark was washing out** (big halo + light gradient made it look faded white). Tightened the glow, deepened the chrome contrast, and added a thin dark edge (`-webkit-text-stroke`) so the letters read sharp and clear. Asset version v6.
- Code: `Public/assets/admin/xcvm/login-nebula.css`, `Public/Views/admin/login.php`, `Public/Views/reseller/login.php`.

## v102 — iStream 3D chrome wordmark

### Changed
- **The login wordmark is now a 3D chrome treatment** — polished metallic gradient with highlight glints, a deep extruded steel edge and a blue neon halo; the first letter ("i") is a bright cyan gradient. Scales down on narrow phones. Asset version bumped to v5.
- Code: `Public/assets/admin/xcvm/login-nebula.css`, `Public/Views/admin/login.php`, `Public/Views/reseller/login.php`.

## v101 — iStream branding on the login

### Changed
- **Login rebranded to iStream** on the Nebula design. The logo badge is now a blue app-style icon (blue gradient, animated cyan ring, orange accent dot) instead of the orange one; the wordmark (driven by the panel's name setting) is clean white with a cyan first letter. The footer product name now uses the panel's own name instead of the hardcoded "XC_DM", while keeping the "based on XC_VM by Vateron Media · AGPL-3.0" attribution.
- Code: `Public/assets/admin/xcvm/login-nebula.css` (logo overrides), `Public/Views/admin/login.php` and `Public/Views/reseller/login.php` (footer brand, asset version bumped to v4).

## v100 — Movies page: status filter

### Fixed
- **The Movies page had no status filter.** `TableController::handleMovies` reads `filter` 1–8 (Encoded, Encoding, Down, Ready, Direct, No TMDb Match, Duplicate, Transcoding), and the Streams and Episodes pages offer it, but the Bootstrap 5 Movies view never had the dropdown nor sent the value. The view now has a Filter select next to Server, sends it with the table request and reloads the table on change; Resolution, Video and Audio stay as text boxes, narrower to make room.
- Code: `Public/Views/admin/movies.php`.

## v099 — Import from Odin: resellers land in the right group

### Fixed
- **Resellers imported from Odin were in no group (shown as admins).** The core migration copies only Odin's own groups (`can_delete = 1`); Odin's built-in groups (1 Channel Admin, 2 Registered Users, 3 Banned, 4 Resellers) are not copied, so their accounts kept ids that mean other groups here or none: Odin's 72 resellers sat in group 4, which does not exist, and Odin's Registered Users landed in this panel's Resellers. Before the migration the tool now reads where those accounts go from the backup (`OdinImport::builtinGroupMap`: an admin group to 1 Administrators, a reseller group to 2 Resellers, any other to 2 and disabled — they had no panel role in Odin), keeps it in the job's state for a retry, and moves the accounts after the copy in one statement (`OdinImport::remapGroups`), with a line in the log.
- Code: `Domain/Import/OdinImport.php`, `Cli/Commands/OdinImportCommand.php`. Test: `OdinImportTest::testOdinsBuiltInGroupsLandInAdministratorsOrResellers`.

## v098 — Import from Odin page: sidebar works

### Fixed
- **On the Import from Odin page the sidebar did not open or navigate** (Dashboard, User Lines and the rest could not be reached). The view never called `LayoutRenderer::renderFooter('admin')`, so the shell was not closed and the core scripts (jQuery, Bootstrap, `menu.js`, `main.js`) never loaded. The view now renders the footer before its own script and closes `</body></html>`, like every other admin page.
- Code: `Public/Views/admin/odin_import.php`.

## v097 — fail2ban set up by the installers

### Added
- **SSH brute-force protection on every new install.** New `bin/install/install_fail2ban.sh` (root): installs fail2ban (with `python3-systemd`, and `nftables` when there is no firewall tool), writes `/etc/fail2ban/jail.d/xcdm-sshd.local` — one jail, `sshd`, 3 failed SSH logins from one address within a day = banned for good (`bantime = -1`, `findtime = 1d`, `maxretry = 3`, `mode = aggressive`, nftables ban actions or iptables where nft is missing, systemd backend or `/var/log/auth.log` without systemd) — and `/etc/fail2ban/fail2ban.d/xcdm-db.local` (`dbpurgeage = 3650d`, bans kept across restarts). The addresses given are never banned, nor those an earlier run listed (a re-run only adds). A jail that does not start is taken back to the old file. Unban by hand: `fail2ban-client set sshd unbanip <ip>`.
- **MAIN installer** (`.run`): runs it after the host maintenance step with this server's address and the address the install is run from over SSH (`SSH_CONNECTION`, `SSH_CLIENT`, or `who -m`), and prints the never-banned list; `--no-fail2ban` skips it.
- **Load balancer install** (`server:install`, both the current and the legacy 24.04/26.04 flow): MAIN sends the script and runs it with every server of the panel (public and private address) and the addresses MAIN's own jail never bans (`LbInstallFlow::fail2banIgnore`, `installFail2ban`; only valid addresses and ranges reach the node's shell).
- Test: `LbFail2banIgnoreTest`.

## v096 — Import from Odin: unticked stream types stay

### Fixed
- **Import from Odin replaced streams that were not ticked.** The core migration empties `streams`, `streams_servers` and `streams_options` whole when any stream group (live, movies or series) is imported, and the types not ticked were then dropped: importing only live channels deleted the panel's movies and episodes. The panel's streams of the types not ticked are now copied aside before the migration (`_odin_keep_*` tables, once per import so a retry keeps the first copy) and put back after it, with their server rows, on-demand setting and options as they were; stream versions are re-seeded so load balancers see them. A kept stream whose id an imported stream now has is not put back and is reported (it is in the panel backup taken first). With no stream group ticked the stream tables are not touched, as before.
- Code: `OdinImport::keepTypes`, `keepStreams`, `streamsKept`, `restoreStreams`, `dropKept`; `OdinImportCommand::run`.
- Tests: `OdinImportTest::testOnlyTickedStreamTypesAreReplaced`, `testThePanelsUntickedStreamsComeBackAsTheyWere`.

## v095 (2026-12-31)

- **"Nebula" sign-in design** (Settings → Login design → Nebula (blue)), for the admin and reseller sign-in pages, next to Simple and Sci-Fi. Deep blue sci-fi, drawn without images: drifting nebula glow, star dust, a live particle network (canvas), a moving perspective grid under a glowing horizon, a scan line; HUD rings turning behind the panel; read-outs in the screen corners (status, a live clock, scrolling code, a signal meter). The panel is a 3D HUD plate like the Sci-Fi one: cut corners, a glowing neon edge (blue to orange, slowly turning) that follows them, an inner frame line, visible depth under it with an orange edge, neon legs off the lower corners and accents on the top and sides; a "secure channel" strip and a holographic shimmer; fields and button with cut corners and a bevel; the dashboard's orange bolt with an orbiting spark above the panel name; an orange sign-in button with a light sweep. On phones the rings and two read-outs step aside; animations stop for "reduce motion".
  - The required credit ("based on XC_VM by Vateron Media · AGPL-3.0", AGPL-3.0 §7(b), see README) stays on the page, in small, quiet type.
  - `Public/assets/admin/xcvm/login-nebula.css` and `login-nebula.js`, `Views/layouts/login_nebula_bg.php` and `login_nebula_rings.php`; `UiReference::loginDesigns()` has `nebula`; `Views/admin/login.php` and `Views/reseller/login.php` load it and draw its background, corners and mark (the Sci-Fi frame and glow stay for Sci-Fi only).

## v094 (2026-12-31)

- **Import from Odin** (admin: profile menu → Import from Odin; full admins with the `database` permission). An Odin / Xtream Codes database backup into this panel, by groups, in replace mode: each chosen group is emptied here and filled from the backup; groups not chosen are not touched.
  1. The backup (`.sql` or `.sql.gz`) is uploaded in 6 MB pieces (the panel takes requests up to 8 MB) or copied to `/home/xc_vm/backups/import/`.
  2. **Load** restores it into the migration database `xc_vm_migrate` (not the panel) in the background and counts what it holds per group; a backup that is not an Odin / Xtream Codes schema is refused.
  3. Groups: resellers and admins (with their groups), packages, lines, MAG and Enigma2 devices (they bring their lines), bouquets, categories, live channels and radio, films, series and episodes, EPG sources, transcoding profiles, RTMP IPs, blocked IPs / user agents / ISPs, tickets. Options: live channels and radio on demand; keep this panel's name, time zone and reCAPTCHA keys; keep this panel's admin accounts next to Odin's.
  4. **Import** backs up this panel first (`pre_odin_import_…` on the Backups page), runs the core migration for exactly the chosen groups' tables, then: streams of types not chosen are taken out (the stream tables hold every type), every stream is put once on this panel's MAIN server (Odin's servers are never imported; a live channel with no server gets one), live and radio optionally on demand, bouquets lose the ids of streams not imported, and the kept settings and admin accounts are put back. Progress is shown live on the page.
  - Load drops Odin's logs and statistics (`MigrateCommand::LEGACY_JUNK`, `odin_blocker` among them) from the migration database: never imported, and the migration's recovery copy of the source paged through them for an hour. The backup file stays in the import folder.
  - Before the import starts, the panel must be able to write `Modules/migration/` (where the migration saves the backup's other tables): a folder left there by a migration run as root stopped an import at its very end.
  - What is kept (settings, admin accounts) is taken before the first attempt and remembered until an import finishes, so a retry after a stop does not keep what the stopped attempt brought from Odin. The job's state and log are in the import folder (`.state.json`, owner only; `.import.log`), not TMP_PATH, where `cron:tmp` swept the state while the migration ran.
  - `Domain\Import\OdinImport`, `console.php odin:import load|run` (`OdinImportCommand`), `OdinImportController`, `OdinImportAjaxController` (`odin_import_upload`, `_load`, `_run`, `_status`), `Views/admin/odin_import.php`. MAIN only (left out of the LB build).
- **Migration fixes** (found importing a real Odin backup):
  - The restore (`tools migration`, and the import's load) stopped at Odin's triggers: they name `DEFINER=root@localhost`, which the panel's database user may not create (ERROR 1227). The copy for the restore now leaves out the DEFINER of triggers, views and routines (rows are copied as they are), and a failed restore says what MariaDB answered (`XC_VM::$lastRestoreError`) instead of only "Restore failed".
  - The migration of an Xtream Codes / Odin backup stopped right after the accounts: its table list also names other panels' tables (`members`, `groups`, `servers`, `stream_servers`, `categories`), each step read its table without asking, and a missing table failed the query, which `MigrationGuard` turns into a stop. Only the tables the backup has are migrated now (`MigrateCommand::presentTables()`).
  - `odin_blocker` (Odin's blocked-request log, millions of rows) is legacy junk: dropped, not saved for modules (saving it a page of 1,000 rows at a time took hours).
- Tests: `OdinImportTest`, `MigratePresentTablesTest`, `ToolsMigrationDumpTest` (owners left out, rows kept), `NavbarProfileMenuTest` (the new menu entry).

## v093 (2026-12-31)

- **Installer: MariaDB's data and message directories are taken from the system, not hard-coded.** Ubuntu 26.04's MariaDB 11.8 (11.8.6-5 on) keeps its data in `/var/lib/mariadb` and its messages in `/usr/share/mariadb`; the installer's `50-server.cnf` named `/var/lib/mysql` and `/usr/share/mysql`, which do not exist there, so MariaDB stopped at the restart with the panel's settings ("Can't create test file /var/lib/mysql/…") and the database could not be imported. `mariadb_datadir()` picks the directory that holds MariaDB's data (`ibdata1` or the `mysql` schema), and the messages directory is `/usr/share/mariadb` only where `/usr/share/mysql/english` does not exist. Ubuntu 24.04 keeps `/var/lib/mysql` and `/usr/share/mysql` (checked on MAIN).

## v092 (2026-12-31)

- **Ubuntu 26.04 support, alongside 24.04** (MAIN installer and load balancers). Nothing changes on 24.04: same binaries, same package lists, same steps.
  - The bundled PHP 8.3.37 is built a second time on 26.04 (`binaries_ubuntu_26.tar.gz`): the 24.04 build links ICU 74, `libxml2.so.2` and `libzip.so.4`, which 26.04 replaced (ICU 78, `libxml2.so.16`, `libzip.so.5`), and does not start there. Same version, same configure and extensions (igbinary, redis, ssh2, opcache); same `php -m` as the 24.04 build. nginx 1.24.0, nginx_rtmp, KeyDB and the three ffmpeg builds run on 26.04 unchanged and are shared. Built with `build_binaries_ubuntu26.sh` (a 26.04 chroot from Ubuntu's archive; `build_php83.sh` inside it).
  - `runtime_packages_26.txt`: the 26.04 apt runtime list (from what the bundled binaries load there). The 24.04 package list is used as is on 26.04, where every package has the same name.
  - Installer: accepts Ubuntu 24.04 and 26.04 and picks the binaries and runtime list by release (`OS_BUNDLES`); anything else still needs `--force` (24.04 binaries).
  - Load balancers: `LbInstallFlow::legacyBundle()` picks the archive and runtime list by the node's release; `installLegacyLb` accepts 24.04 and 26.04 and says so when MAIN lacks the 26.04 files; `getPackages('ubuntu', '26.x')` gives the 24.04 list.
  - sudo-rs (26.04's default sudo) refuses `Defaults:xc_vm !requiretty`: the serve-only node grant drops that line there before `visudo -cf` (classic sudo unchanged).
  - Checked on 26.04: MariaDB 11.8 starts with the installer's server config (deprecation notices only: `innodb_flush_method`, `innodb_file_per_table`, `innodb_buffer_pool_instances`); `database.sql` and all 121 migrations load; the full PHPUnit suite run with the 26.04 PHP against MariaDB 11.8 shows no 26.04-only failure; PHP-FPM starts as `xc_vm`; the installer compiles under Python 3.14; `sudo -u xc_vm`, `sudo -n` and `visudo` work with sudo-rs.
- Tests: `LegacyLbOsBundleTest` (24.04 and 26.04 bundles, nothing for other systems, 26.04 package list).

## v091 (2026-12-30)

- **The line username and password of a MAG or Enigma2 device may be chosen when it is made.** Admin Add MAG and Add Enigma2 forms: optional Username and Password (empty: generated, as before). Reseller forms: the same, for a reseller allowed to change a line's username or password (`allow_change_username`, `allow_change_password`), with the reseller's minimum lengths. They still do not play in apps (the app line does); a customer can use them to pay.
  - `MagService`/`EnigmaService::process`: a username that another line has is refused (`STATUS_EXISTS_USERNAME`) when it is new or changed; a device saved again with its own username is not checked. The app line and the device's line cannot share a username.
  - `ResellerAPI::deviceCredentials` also runs for a new device (it replaces the generated pair, with the same rules).
  - The admin device forms' "username taken" message now covers the device's line and the app line.
- **The Lines, MAG and Enigma2 lists also search WhatsApp and Telegram** (`lines.contact`, `lines.telegram`; admin `TableController`, reseller `ResellerTableController`).
- **The Orders table on the Payments page has a search box** (username, order number, Viva transaction, status), filtering the listed orders as you type.
- Tests: `AuditFormRulesDeviceCredentialsTest` (a chosen pair is kept; a taken username is refused on add and on edit); `AuditAdminMisc2FormAnswersTest` follows the message.

## v090 (2026-12-30)

- **The MAG and Enigma2 forms have the card price and WhatsApp, as the line form does.** Admin `mag` and `enigma` forms: the card price (amount per month or per year, empty for the default) and the WhatsApp number of the device's line. Reseller `mag` and `enigma` forms: WhatsApp (a reseller never sets the card price, as on lines).
  - `MagService::process` and `EnigmaService::process` read the card price with `LinePlan::fromForm` as `LineService` does (never taken raw; refused with `STATUS_INVALID_CARD_PLAN`, which the forms now explain; an edit that does not send it keeps the stored plan). WhatsApp is the line's `contact` column.
  - `ResellerAPI::saveMAG`/`saveEnigma` accept `contact` (allow-listed), kept when not sent.
  - A device that follows a paired line still takes both from that line, as before; an app line made with a device (v087) starts with the device's.
- Tests: `AuditAdminMisc2FormAnswersTest` expects the card price message on the device forms.

## v089 (2026-12-30)

- **Lines, MAG and Enigma2 lists on a phone keep the Username column.** The notes under a username were cut at 14rem on one line, and usernames never wrapped, so a long note or username made the column wider than a phone screen; DataTables responsive then hid it and only the Details (+) column was left. The username column now has the class `dt-user` and its notes `dt-note` (admin and reseller `lines`, `mags`, `enigmas`). In `xcvm/custom.css`, below 576px the username may wrap anywhere and the note is cut at 8rem; above that nothing changes (note still cut at 14rem).

## v088 (2026-12-30) — BIG CHANGE (connection limits)

> ⚠️ **BIG CHANGE: connection limits.** This version changes how the connection limit is enforced for every line that has a paired MAG or Enigma2 device, on the path that runs when a stream starts. Tested on MAIN before release (paired MAG and app line at 1 connection: the older stream cut in both directions; zap first byte 0.23–0.27 s, as before), but if viewers report streams stopping, being cut, or a line refusing a connection it should allow, **revert this version first**.
>
> **Revert v088** (files back to v087; nothing in the database changed):
> 1. MAIN: `cp -a /root/backup-v088/home/xc_vm/. /home/xc_vm/`, then reload php-fpm (USR2 to each `php-fpm: master`).
> 2. MAIN: restart the signals service, which holds the code in memory: stop the `XC_VM[Signals]` process (its own `sudo … console.php signals` wrapper), then `cd /home/xc_vm && nohup sudo -u xc_vm /home/xc_vm/bin/php/bin/php /home/xc_vm/console.php signals >/dev/null 2>&1 &` (`cron:servers` also starts it within a minute).
> 3. Each load balancer (DE, DE 2, server 9): `cp -a /root/backup-v088/home/xc_vm/. /home/xc_vm/`, then reload php-fpm.
> 4. Check: `grep -o "selfhosted-v0[0-9]*" /home/xc_vm/Core/Config/ConstantsInitializer.php` reads v087 everywhere.

- **A line and its paired devices share one connection limit.** A MAG or Enigma2 device paired to a line (the Paired Line, or the app line made with it in v087) used its own limit: with 1 connection each, the box and an app played at the same time. Now the line, its paired devices and the line they follow are counted as one group (`ConnectionLimiter::pairGroup()`, one indexed query on `lines.pair_id`, on the server that enforces the limit): when any of them starts a stream over the limit, the oldest stream of the group is closed, whichever device it is on. Both enforcement paths use it: the stream check (`StreamAuth::validateConnections`) and MAIN's cluster admission (`ConnectionAdmission::enforce`, the queued cut). `ConnectionLimiter::closeConnections()` takes the group's line ids (MySQL `lines_live`, or each line's Redis set).
- A line in no pair is enforced as before, by itself.
- Tests: `ConnectionPairGroupTest` (alone, the app line and its devices, a device and its line, no database); `ConnectionAdmissionTest` follows the group cut.

## v087 (2026-12-30)

- **An app line made with a MAG or Enigma2 device** (`Domain/Device/PairedLine`). The Add/Edit MAG and Enigma2 windows, for the admin and for resellers, have **"Also create an app line"**: an app username and password (each made for you when left empty: a 10-character username no line has, a password that meets the strong-password rule). On save the panel stores an ordinary line, a copy of the device's line as the window saves it (package, bouquets, expiry, owner, countries, card price, connections), and pairs the device to it, so the device follows the line from then on and renewing the line renews both. A reseller pays the package once, with the device; the line and the device are stored in one transaction, or neither. The window then opens the new line, with its username and password. Shown only while the device has no paired line and is no trial; a paired line picked in the admin window replaces it.
- The app line's username and password get the checks a line's have: the reseller group's minimum lengths, the characters playback addresses can carry, a username no other line has (a new message in the admin device windows), the strong-password rule.
- Nothing here runs when a channel starts.
- Tests: `PairedLineTest` (asked for or not, credentials made or checked, the copy of the device's line as an ordinary unpaired line, undone when the device is not saved).

## v086 (2026-12-30)

- **Each line has its own card price** (`Domain/Payment/LinePlan`). On the line's edit page (Details tab, "Card price") the admin enters an amount and picks **per month** or **per year**; empty means the default card price, which the Payments page sets (10.00 per month). A monthly line can pay 1, 2, 3, 6 or 12 months, its amount times the months; a yearly line pays 12 months, its amount. Mass edit sets the card price of many lines at once, and the lines list shows each line's own price (or "default").
- **MAIN prices every renewal from the line.** The payment node only names the months the customer picked (`pay_order` `months`); MAIN refuses months the line's plan does not offer (a single month on a yearly line, 4 months), works the amount out itself, keeps the months on the order (`payment_orders.months`) and adds exactly those months to the line's expiry once Viva confirms the payment. `pay_login` answers with the line's plan and the months it may pay.
- **Renewal products by package are gone**; the Payments page keeps the **reseller credit packs**. Orders show the months a renewal bought.
- Only the admin sets a line's card price: the reseller forms and API drop it.
- Migrations `118_line_card_plan.sql` (`lines.card_amount_cents`, `card_period`), `119_payment_order_months.sql`, `120_payment_default_plan.sql` (default card price). New status `STATUS_INVALID_CARD_PLAN` (54) for a card price that does not read.
- Tests: `PaymentsTest` (now 18: the plans and their months, an order priced from the line whatever the node sends, a yearly renewal, the line's plan on login).

## v085 (2026-12-30)

- **Card payments, step 2: Viva Wallet on MAIN.** The payment node opens the Smart Checkout with its own keys (its customers, redirects and Viva's notices all stay on its own domain), and tells MAIN the Viva order code of the checkout it opened (new op `pay_checkout`, recorded once while the order is pending; no payment is taken before it). When the node reports a payment, MAIN asks Viva itself, with its own Smart Checkout client (OAuth, `GET /checkout/v2/transactions/{id}`): the transaction must be finished (`statusId` F), for this order's Viva code and reference, its amount and currency, before the line is renewed or the credits added (`Domain/Payment/VivaProvider`).
- **Refunds** from Payments → Orders: a full refund through Viva (Cancel transaction, Basic Auth with the merchant ID and API key, which stay on MAIN only). A renewal is taken back while the line still has the expiry the order set; a credit pack while the reseller still holds the credits; otherwise the order says why not. A refund Viva refuses changes nothing.
- **Viva keys on the Payments page**: environment (demo or live), the Smart Checkout client ID and secret, the merchant ID and API key, the payment source code, and a Test connection button. They are kept in a table of their own (`payment_config`, migration `117_payment_config.sql`), never in the settings row, so no export, replica or API carries them; a secret is never shown back.
- Tests: `PaymentsTest` (now 17: the checkout code recorded once, Viva's own answer for a payment, a transaction not finished, in another currency or naming another order refused, a refund that takes the renewal back, a refused refund changing nothing, secrets kept).

## v084 (2026-12-30)

- **Card payments, step 1: MAIN's side** (off until switched on in Payments). Payments are taken on a **payment node**: a separate server installed and enrolled as a load balancer is, made a payment node on the new Payments page (profile menu), which streams nothing and holds no database password. It reaches MAIN only through the cluster API, with five ops that only a payment node may use (others get 403 NOT_PAYMENT_NODE, audited): `pay_catalogue` (what is for sale), `pay_login` (a line by username and password, or a reseller account, answered with what the shop shows and never a password), `pay_order` (open an order and its checkout), `pay_confirm` (a payment reported for an order) and `pay_status` (`Domain/Payment/PaymentApi`).
- **MAIN decides everything** (`Domain/Payment/Payments`). Products are a line renewal by a package (its official duration, at your price) or a pack of reseller credits. A line renews only with its own package's product, and only its expiry changes (from its current expiry, or from now when it has run out). An order's amount is the product's price when it opens, never a number the node sends. MAIN opens the checkout with the provider's keys, which only MAIN holds, and applies a reported payment only after the provider confirms it to MAIN for this order, amount and currency. An order is applied once (guarded `paid → applying → applied`), and one provider transaction pays one order (unique). Wrong logins through the node are limited per customer address (10 in 15 minutes) and per node (60 a minute).
- **Payments page**: switch, currency, the products (add, edit, delete; one renewal per package), the payment nodes (only load balancers with no streams can become one; a payment node is left out of the stream forms' server lists), the latest orders with their state, and totals for today and 30 days. The card provider (Viva Wallet) comes in the next step; until then no checkout opens (`NoProvider`).
- Migrations `115_payment_node.sql` (`servers.payment_node`) and `116_payments.sql` (three settings, `payment_products`, `payment_orders`). `Domain/Payment` is MAIN-only (not in the load balancer build).
- Tests: `PaymentsTest` (products and prices, only a payment node answered, line and reseller logins, the login limits, a renewal paid and applied once, an expired line, a wrong amount or another order's payment refused, one transaction for one order, credits applied once, no provider, a server with streams kept from becoming a payment node).

## v083 (2026-12-30)

- **Found lines stay hidden from guessers** (Settings → Security, "Hide found lines from guessers", off by default). An address that tries several different wrong line logins (5 by default) within a time (60 minutes by default) becomes a guesser for that time: every login it makes to player_api, get.php, xmltv, Enigma2 and the web players is answered "wrong login", the right one too, so a botnet never learns that it found a working line. The same wrong pair again counts once; an address a line logged in from before is never refused for that line; streams are not touched. Counts and marks are files in `FLOOD_TMP_PATH/guard/` on the server that answered, purged by the tmp cron (`Domain/Security/LoginGuard`).
- **Strong passwords** (Settings → Security, "Strong passwords", off by default). New and changed passwords of lines (admin and reseller forms, MAG and Enigma2 devices, the APIs) and of admin and reseller accounts must have the minimum length (10 by default, 8–32), mix letters and digits, not contain the username and not be a common or sequential password. Passwords that are not changed keep working. Passwords the panel generates always meet the rule. The Security tab lists the app lines with a weak password and why, each with a link to change it; the forms say what the rule asks (`Domain/Security/PasswordPolicy`).
- **Admin login alerts**, two new rules on the Alerts page (both on, sent at once on the alert channels): an administrator's password accepted from a network (IPv4 /24, IPv6 /48) the account has not used in 90 days, with its provider and country; and 5 or more wrong admin logins in 15 minutes, grouped by address, told at most once in that time. The message goes after the login answer is sent, so a slow channel never holds a login up (`Domain/Security/AdminLoginAlert`).
- Migration `114_login_guard_strong_passwords.sql` (five settings).
- Tests: `LoginGuardAndPasswordPolicyTest` (the guard off and on, a known address, the window, the settings' bounds, the rule's reasons, generated passwords, weak lines, new networks and grouped failures).

## v082 (2026-12-29)

- **A load balancer can be reinstalled from the panel.** MAIN's database allow-list left out every LB whose cluster node row says mode 2, also one being reinstalled or rebuilt, whose old row keeps saying so until the install enrols it again; the install's read-back then could not reach the database and the install stopped before the enrolment. A server being installed (`status` 3) is now let in whatever its row says, and left out again once it is installed and back in mode 2 (`DbAllowlist::wanted`; a `servers` table without `status` keeps the older rule).
- **The install waits for the database instead of failing.** The read-back of the node asks again, 6 times 30 seconds apart, while the node cannot reach MAIN's database or Redis yet (the allow-list is applied by the root cron each minute). A node that cannot open the database stops before it reads its configuration and prints the core's error; that is now read as "cannot reach the database", with the allow-list and firewall to check, instead of "does not read its configuration ()" (`ServerInstallCommand::probeVerdict`).
- **MAIN logs in to servers with its own key.** MAIN keeps an Ed25519 install key of its own (`CONFIG_PATH/ssh/install_ed25519`, 0600, made on first use, `Domain/Server/InstallKey`). Install, reinstall, enrol and pin try it first and the root password after it, so a server with password logins switched off can be installed and enrolled from the panel. The install form shows the line that puts MAIN's key on a server (run once, as root) and no longer needs the password; the Reinstall action and the admin API's install_server take an empty password when MAIN has its key. A failed login says which of the key and the password the server refused.
- Tests: `InstallKeyAndProbeTest` (the key made once and kept private, only a plain key line offered, the paste line, the login errors, the probe's verdicts including the database error DE printed), `DbAllowlistTest` (a server being installed is let in, then left out again).

## v081 (2026-12-29)

- **Resellers can check whether an address is blocked.** The IP popup of the reseller pages (Live Connections, Line Activity, Users, Enigmas) says whether the address is in Blocked IPs, since when and why, and the reseller dashboard has a Check IP card for an address a customer gives. One address at a time (`ip_check`, and `ip_whois` now answers `blocked` too); the list is never shown. An automatic block shows its kind (too many wrong line logins, wrong MAG logins, a blacklisted MAG, too many requests); a block the admin added shows only "Blocked by the administrator", so the admin's notes stay with the admin (`Domain/Security/IpBlockStatus`).
- **A reseller can ask the admin to unblock a blocked address,** with an optional note (`ip_unblock_request`, POST). It goes at once to the alert channels as the new alert type "A reseller asks to unblock an address" (`unblock_request`, on by default, its channels chosen on the Alerts page like the others), with the reseller, the address, when and why it was blocked. An address is asked about once an hour, a reseller asks 20 times a day; a request that does not go out is not counted. Unblocking stays the admin's.
- **Alerts:** `Alerts::notify` sends an event rule's message at once (`EVENTS`, which have no minutes on the Alerts page) and logs it. The catch-up rule of v080 had no name on the Alerts page (it showed `alert_rule_archive`); it is named now.
- Tests: `ResellerIpBlockStatusTest` (status, reasons and hidden notes, the request's text, the limits, off and undelivered requests not counted, the rule).

## v080 (2026-12-29)

- **The dashboard shows who watches live and who watches VOD.** Under Active Lines: lines watching live TV (live channels, created channels, radio) and lines watching movies or series, for the whole panel or the server picked; a line watching both counts in both (`DashboardController::viewerSplit`, in the `stats` answer as `live_users`, `live_connections`, `vod_users`, `vod_connections`). From `lines_live`, or from Redis when it holds the connections (then cached 20 s). It never stops the stats: an error leaves it at 0.
- **New alert: catch-up is not recording** (`archive`, on by default, after 10 minutes). The streams cron already starts a stopped recorder again each pass, but a recorder that runs without writing, or keeps dying, left a hole in the catch-up that showed only when a viewer rewound into it. Each minute MAIN asks each archive server, in one call, how long ago each running catch-up channel's recording last grew (node action `archive_status`, `ArchiveStatus::ages`: the last three minutes' files and the channel's folder, no listing); older than 3 minutes, or no recording at all, is flagged (`ArchiveStatus::stopped`, `Alerts::archiveTroubles`). A channel down is left to "A stream is down", one started under 5 minutes ago and a server that does not answer are not judged. It goes to the alert channels like the others and shows on the Alerts page.
- Tests: `ViewerSplitAndArchiveAlertTest` (the split by kind, per server, ended sessions left out; a recording's age from its files and folder; stopped, still recording and not answered; the rule and the node action).

## v079 (2026-12-28)

- **The VOD lists' dates show the day only.** Manage Movies' and Manage Episodes' **Added** and Manage Series' **Added** and **Last Updated** are in the panel's date format (`date_format`) instead of date and time. Last Updated was the browser's local date and time (`toLocaleString`); the server now sends it formatted (`last_updated`), like Release date. Sorting is unchanged (by the stored time).

## v078 (2026-12-28)

- **Added dates in the VOD lists.** Manage Movies and Manage Episodes have an **Added** column (`streams.added`), and Manage Series one taken from its first episode (`first_added`, the earliest `added` of its episodes; no schema change). All three sort both ways on the server (`TableController` order maps moved by the new column). Manage Series' "Last Modified" column is labelled **Last Updated**.
- **The Odin sync keeps Odin's added dates** (`selfhosted/ops/odin_sync.php`). A new movie gets the `added` of Odin's `get_vod_info`, a new episode that of Odin's `get_series_info` (one call per series with new episodes), matched by the Odin ID at the end of the play URL (`odinId`); either keeps the sync time when Odin does not give it, or when the day has more than `added_lookups` (default 300) to look up. A series' last update is its newest episode's date (`GREATEST(last_modified, added)`); a new series starts at 0 instead of the sync time.
- **`selfhosted/ops/odin_added.php`**: sets movies' and episodes' `added` to Odin's, by Odin ID, from a TSV exported read-only from Odin's `streams`, and series' last update to their newest episode's. Dry run unless `--apply`.

## v077 (2026-12-28)

- **Resellers can change a MAG or Enigma device's line username and password.** The reseller's MAG and Enigma forms showed them read-only and the save dropped them (`processData` did not pass `username`/`password` for `mag` and `enigma`, and `processMAG`/`processEnigma` only generated them for a new device), whatever the group allowed. On edit they are now taken under the group's "Change usernames" / "Change passwords" (`allow_change_username` / `allow_change_password`), with the checks a line has: the group's minimum length, a character the playback addresses can carry (`LineService::credentialAllowed`) and a username no other line holds (`ResellerAPI::deviceCredentials`). Without the permission the fields stay read-only and the line keeps its own; an empty field keeps it too. A new device still gets generated credentials. The device logs in by its MAC address.
- Tests: `AuditResellerDeviceCredentialsTest` (MAG and Enigma changed with the permissions, kept without them or with empty fields, a held username and a too short or slashed value refused).

## v076 (2026-12-27)

Cluster agent `open-0.2.9`: a node can no longer be left without a token.
- **A re-keyed token is kept whatever its number.** The agent kept its two highest-numbered epochs (`keep()`); a re-key answered with an epoch lower than those held (from a MAIN whose count was behind: on 26 Dec the old MAIN, still listed as a fallback, answered DE 2's re-key with epoch 308 while it held 419 and 418) was dropped while it became current. The agent then held no token, sent nothing to MAIN, so no `TOKEN_EXPIRED` came back to start another re-key, and a restart did not help (the state is on disk): DE 2 stayed offline for 10 hours. A re-key's token now replaces every epoch held, as MAIN drops all the node's other epochs on a re-key (`State.takeEpoch`); a refresh still keeps the two newest.
- **No token starts a re-key.** `session()` returns `errNoToken`, which `needsRekey()` treats as `TOKEN_EXPIRED`: the agent re-keys at once instead of retrying forever.
- **The plain-HTTP fallback follows the policy.** The agent only ever added MAIN's plain-HTTP URLs to `plain_urls`, which the re-key dials after `main_urls`, so a MAIN address dropped from the policy (`cluster:endpoint drop`) stayed reachable from it for good. It is now the policy's plain URLs; a policy with none (`https_required`) keeps those known.
- **Refusals carry their reason.** The agent logs MAIN's `detail` with a denial, and MAIN's `TOKEN_EXPIRED` for an epoch it holds no live row of says `NO_EPOCH` (`ClusterApi`), so a refused token is no longer a refusal without a recorded cause.
- Tests: a re-keyed lower epoch is kept and current; a refresh keeps the two newest; no token starts a re-key and a transport error does not; a denial shows MAIN's detail; the policy replaces the plain fallback and an HTTPS-only policy keeps it.

## v075 (2026-12-26)

- **MAG / Smart STB portal: channel numbers from the full list.** The portal numbered live channels by their position in the list shown (`getItems`), so every category, the favourites and a search started again at 1, a channel's number changed with the list it was opened from, and the number shown in a category did not match the number typed on the remote to zap to it (`channelNumber()`, which counts in the full list). A live channel now carries its number in the line's full live list (the list "All" shows, the same one `channelNumber()` uses, category template included) in every list; the order of a list is unchanged. The full list's ids are read once per request. VOD, series and radio lists are unchanged.

## v074 (2026-12-26)

Two admin and catch-up fixes.
- **Server page, Online Streams: sorting.** The table (`admin/server_view.php`) shares the streams table endpoint with Manage Streams but has its own columns (id, name, clients, uptime, actions, stream info); the endpoint mapped the sort column by Manage Streams' order, so Clients sorted by id, Uptime by the logo, and ID and Name did not sort. The server page's request (`single` without `stream_id`) now has its own map: ID, Name, Clients (viewer count), Uptime (most recently started first when ascending) and Stream info (bitrate). Manage Streams and the stream page are unchanged.
- **Catch-up recorder: minute files start on a segment boundary.** `ArchiveCommand` rotated to a new archive minute file inside its 64 KB copy loop, so a minute that changed while a source segment was being copied began the next file in the middle of a TS packet and a GOP. Rotation now happens only between source segments, which begin on a keyframe and a packet. Recording, retention and serving are otherwise unchanged.

## v073 (2026-12-25)

Open fanout `open-1.2.2`: two supervisor fixes for RAM that kept growing on the load balancers.
- **Old segments left after every supervised restart.** The panel's launcher deletes a stream's `<id>_*.ts` before it starts an encoder (`StreamProcess::clearStreamPidSegments`); the fanout supervisor's own restarts (a failure, a source switch) did not. A new run numbers its segments from 0 again, so each restart left the previous run's segments in the RAM disk for good (found 25 Dec: ~6.6 GB on server 9, 0.75 GB on DE 2; channel 536 held four runs). The supervisor now clears them before each start it makes. Adopting an encoder that is already running touches nothing.
- **Frozen HLS output went unnoticed.** The supervisor only watched the data reaching the daemon. When a source's timestamps jump back (with `-copyts`), the segmenter holds one segment that grows to 2 GB while the encoder buffers 1.8-3 GB in memory and its playlist stops; TS viewers still get data, so nothing restarted it (found 24-25 Dec on 9875, 9884, 291, 3776, 9872 on server 9 and 55 on DE 2, frozen up to 20 h). An encoder that has written its playlist this run, whose playlist then stays unchanged for 120 s while data still flows, is now restarted ("HLS output frozen"). Config `supervise_hls_stall_sec` (0 = 120 s, -1 = off).
- No change to the ring buffer, joining or on-demand starts. Tests: `hlswatch_test.go`.

## v072 (2026-12-24)

Searchable category filter on the admin list pages.
- Streams, Movies, Series, Radios, Created Channels and On-demand: the Category filter is a Select2 box with a search field, so a category is found by typing part of its name instead of scrolling the full list.
- The list reloads on the box's jQuery `change` event (Select2 does not fire a native `change`); the other filters are unchanged.
- Test: `AdminCategoryFilterSearchTest`.

## v071 (2026-12-23)

Open agent `open-0.2.8`: the 5-minute stream resync no longer blocks new and edited channels on a node with many records.
- **Found on server 9 (23 Dec):** new archive channels (9870, 3907, 3908) never reached the node, so every start failed. After the VOD import the node holds ~183k stream records, and the resync walk re-read every record file from disk for each 2,000-id range (~92 times per walk, ~17M file reads). The walk ran almost nonstop and held the sync lock, so deltas from MAIN did not apply and `streams_sync` requests timed out.
- `Replica.walk` now reads the held records once per walk. Each call only covers ids from the current range upwards and stores records of the range just asked, so one read stays correct for the whole walk.
- No change to starting, zapping, on-demand or fanout: only the agent's bookkeeping of stream records.

## v070 (2026-12-23)

New load balancers come up with the fanout supervisor working.
- **Found on server 9 (new LB, 23 Dec):** its ~80 channels ran under PHP monitors (about 45 MB each, ~4.5 GB), and switching the supervisor on did not help. MAIN's own `Streaming/Fanout/FanoutClient.php` was older than the LBs' (v046 shipped the adoption code, `ingestSocketPath`, to the LBs only), and the LB package is built from MAIN's tree, so a new LB got the old file: every hand-over died on the missing method. It was the only file in the package that differed from what DE runs.
- MAIN now has the current `FanoutClient.php`, so the LB package is complete again.
- The LB package (installer `build_lb_package` and `rebuild_lb_package.py`) carries the switch `bin/xc_fanout/supervise`: a new LB has the supervisor on. Delete the file on a node to turn it off there; a reinstall keeps a node off where it was off (`LbInstallFlow` stash/restore).
- Tests: `ServeOnlyInstallPreserveConfigTest` (off stays off, on stays on, first install gets it, both builders add it).

## v069 (2026-12-23)

MAG series list paging: "next page" showed page 1 again. `getSeries()` in the portal read the requested page from `$rRequest` without declaring it global, so the page was always empty and the list always answered page 1. It now reads the page as the movie and channel lists do. It was the only portal function with that mistake.

- Test: `MagSeriesPagingTest` (fails on the old code).

## v068 (2026-12-23)

Fixes v067's reseller "Countries" box: it showed a plain list (one pick unless Ctrl-click) because its script ran before the page's jQuery and Select2 (loaded in the footer). It now starts once the page is ready, as the admin line form does, and shows the chosen countries as tags in one row. Checked in a browser with the panel's own jQuery and Select2: Italy, Malta and United Kingdom picked as tags.

## v067 (2026-12-23)

Resellers choose several countries for a line, MAG or Enigma. The reseller form's single "Forced Country" becomes a multi-select "Countries" (search, several picks) that saves `lines.allowed_countries`: the line plays only from those countries (the check every login and play already makes; an undetermined country is allowed). Resellers pick only from the global Allowed Countries (Settings > Streaming; every country when that is ALL), checked on the server too (`ForcedCountryPolicy::choosable/resolveAllowed`). Same permission as before ("Can set forced country" on the reseller). A package with a forced country still decides alone (the list is cleared). Saving a list clears a single forced country the reseller had set. Panel only: no change to streaming.

- Tests: `ForcedCountryPolicyTest` (several countries, outside the global list refused, no permission refused, package wins, ALL).

## v066 (2026-12-23)

Panel sidebar: the brand showed "XC_DM" twice (the small logo image and the name). It now shows one brand mark in the admin and reseller sidebars: an orange bolt badge and the name in a warm gradient with a light sweep every few seconds (still under reduced-motion), and in the admin sidebar the installed XC_DM version next to it (from `XC_VM_BUILD`, e.g. `v066`). The setup top bar shows the name without the old logo. `XC_VM_VERSION` (2.7.4, used for node compatibility and updates) is unchanged. Panel UI only.

## v065 (2026-12-23)

MAG events arrive quickly and only the latest "Play channel" counts.
- The box collects one event per watchdog call; the portal now gives it a 20-30 s watchdog (was 80-120 s, `watchdog_timeout` in get_profile). Applies when a box next loads its profile (power-on or portal reload).
- On `get_events`, older undelivered `play_channel` events of the device are marked delivered when a newer one is queued, so the box no longer switches through stale choices. Messages and other events are unchanged.
- Checked on MAIN with v064 (device 58): the events delivered open the chosen channel (ITV 2 HD, Canale 5 FHD).
- Test: `MagPlayChannelNumberTest::testANewerPlayChannelSupersedesOlderOnesAndTheBoxChecksOften`; the UPDATE checked on MariaDB (keeps the newest play_channel and the message, other devices untouched).

## v064 (2026-12-23)

Fixes v063: a "Play channel" event was not delivered at all. The box collects events with the watchdog request, which (unlike the list requests) does not load the categories; `channelNumber` → `getItems` → `CategoryService::getAdultIDs(null)` threw a TypeError, so `get_events` failed and the event stayed queued. `channelNumber` now loads the categories itself, and the conversion is wrapped so a failed lookup sends the event as queued instead of losing it. Checked on MAIN with device 58: stream 367 → channel number 232.

- Test: `MagPlayChannelNumberTest::testChannelNumberLoadsTheCategoriesTheWatchdogRequestLacks`.

## v063 (2026-12-23)

MAG "Play channel" event opened another channel than the one chosen. The panel queues the stream id, but the STB plays the channel with that **number** in its list (`watchdog.js`: `getIdxByNumber(msg)`), so stream id 9422 meant "channel number 9422". The portal now sends, when it delivers the event, the number this device's full channel list gives the stream (`channelNumber`, the same list and order as `get_all_channels`, with the line's bouquets and category template). A stream the device's list does not hold is sent as before. Covers the one-device event and the mass MAG event. Panel/portal only: no change to streaming, zapping or on-demand.

- Test: `MagPlayChannelNumberTest`.

## v062 (2026-12-23)

MAG "Send event → Play channel" (one device, admin and reseller MAG lists) had only a number box for the stream id, so there was no channel to pick. It is now a channel search by name (Select2 over `action=streamlist`, the reseller's own channels for a reseller), as the mass MAG page already had. Sending with no channel chosen shows an error instead of sending channel 0. Panel UI only: no change to streaming, zapping or on-demand.

## v061 (2026-12-23)

Completes v060: the start of a stream moved to another server now really reaches it. Includes v060 (agent `open-0.2.7`).

- **Found on the live install of v060** (DE, a test stream assigned and started at once, as an edit does): the node's agent had `streams_sync`, yet the monitor stopped the stream (`STREAM_STOP`). The monitor reads the stream with `StreamSource::nodeRow` (`joined`), and only `streamRow` called `ReplicaStreamCache::syncMissing` on a miss, so the start never asked the agent to sync.
- `StreamSource::startRow` (new): `nodeRow`, and on a miss on a node that runs from its replica, one `syncMissing` (once per stream a minute, only for a stream the node holds no entry for) and a second read. `MonitorCommand` uses it. Zapping and on-demand are unchanged: viewers' paths (`live.php`, `rtmp.php`, `timeshift.php`) and the stream cron still use `nodeRow`/`joined`, and a stream the node already holds never syncs.
- Test: `ReplicaStreamCacheTest::testTheMonitorsStartRowSyncsAStreamAssignedAMomentAgo` (fails without the fix).

## v060 (2026-12-23)

"Restart on edit" (and v058's start) when an edit moves a stream to another server. Agent `open-0.2.7`; installing it restarts the agent on each node (cluster bookkeeping only: the fanout and viewers are not touched). Zapping and the start path of a stream a node already holds are unchanged.

- **The bug** (23 Dec, stream 195 moved MAIN → DE with "Restart on edit"): the old server stopped it, the new one stopped too and never started it; a manual Start 30 s later worked. Two causes:
  - **Order** (`StreamService::process`, single edit): the start was sent before `StreamsChangedEvent` stamped the change, and the push to the nodes (`StreamPush`) only goes at the end of the request; the new server got the start before it held the stream. The start (Restart on edit, and v058's always-on start) now goes after the event, as the mass edit already did.
  - **Our open agent had no on-demand sync.** A start that finds no record for its stream asks the agent for a streams sync now (`ReplicaStreamCache::syncMissing`, `POST /v1/streams_sync`), but only if the agent advertises `streams_sync`; Vateron's closed agent does, ours (open-0.2.6) did not, so the start just failed. Agent open-0.2.7 implements `POST /v1/streams_sync` on its local socket (runs the streams sync and waits for it; one sync at a time with the loop) and advertises `streams_sync` in flows.json.
- Tests: agent `streamssync_test.go`; `StreamServerChangeTest::testASingleEditStartsOnlyAfterTheChangeIsStamped`.

## v059 (2026-12-23)

Fanout daemon `open-1.2.1`. Installing it restarts the fanout on each node (viewers there reconnect after a few seconds). The join path, buffers of live channels and zapping are unchanged.

- **Buffers of stopped channels are freed** (`selfhosted/xc_fanout_open/main.go`, reaper). The daemon freed the buffers of idle *pulled* channels only (`!s.ingest`); a channel fed by an encoder (all of ours) kept its whole ring and HLS segments after its encoder stopped, until the daemon restarted. A channel stopped or moved away therefore kept up to ~80 MB (60 s FHD ring) for good: on 23 Dec 22 such channels held 901 MB of DE's 3.8 GB. Now an ingest channel whose encoder has sent nothing for 60 s, with nobody watching, drops its buffers; its registration and ingest socket stay, so a restarted encoder feeds it again from an empty ring (as after a fresh register). A channel with viewers, or fed in the last 60 s, is untouched.
  - The reaper's per-second pass is now `reapOnce(now, cfg)` (same logic, testable).
- Tests `reaper_test.go` (`TestDeadFeedIsFreed`, `TestFreeDeadFeedIsIdempotent`). Two older timing-sensitive watchdog tests (`TestOnDemandFailureExitGivesUp`, `TestAdoptedEncoderThatDiesIsRestartedAtOnce`) fail now and then on the previous code too.

## v058 (2026-12-23)

Panel only (stream edits): the start path, zapping, on-demand and the fanout are unchanged.

- **Edits that move a stream between servers** (`StreamService` single and mass edit, new `StreamServerChange`):
  - A server removed from a stream is told to **stop** it before its `streams_servers` row is deleted (the stop needs the row: `StreamControlDispatcher` only targets assigned servers). Upstream only deleted the row; the encoder kept running on the old server until the node noticed, minutes later, using its RAM twice (23 Dec: 19 channels kept running on DE for ~8 minutes after a mass move to DE 2).
  - A server where a stream **became always-on** (newly added always-on, or on-demand → always-on) is told to **start** it there, as "Restart on edit" does but only on those servers. Upstream left them stopped unless "Restart on edit" was ticked, so the 23 Dec mass move left 19 channels off air on DE 2 (Canale 5 FHD among them) until started by hand. A server whose always-on assignment did not change is not touched, so an edit never restarts a channel it does not move.
  - Both are best effort: a failed stop/start is logged (`stream_control`) and never blocks the save.
- Known, not in this version: the fanout daemon keeps the buffers of a channel whose encoder stopped (up to ~80 MB each) until it restarts; a fix needs a fanout restart and is scheduled separately.
- Test `StreamServerChangeTest`.

## v057 (2026-12-22)

On-demand start: a small speed-up, no change to zapping, fanout, ffmpeg or stream options.

- **ffmpeg capabilities cache kept** (`TmpCronJob.php`). Before ffmpeg starts, a stream start asks `FfmpegBinaries` whether its build takes `-nofix_dts`; the answer comes from `TMP_PATH/ffmpeg_capabilities.json` (0.2 ms). The minute temp cleanup deleted that file once it was 10 minutes old (it is written once and never touched), so it was missing on every load balancer and the next start rescanned all three builds before its ffmpeg launched: measured 148 ms on DE and 407 ms on DE 2. The cleanup now skips that one file in `TMP_PATH`. The cache still validates itself against the installed builds (fingerprint of the ffmpeg binaries), and a reboot or ffmpeg update rebuilds it.
  - Contributed as "speed patch 3" from a v052 test install; its own 7-case retention test passes on this file.
- Test `TmpCronKeepsFfmpegCapabilitiesTest`.

## v056 (2026-12-22)

MAG portal only: zapping, on-demand, fanout and the cluster are untouched. A line without a category template gets exactly the portal it had.

- **Category templates on MAG boxes.** A line's category template (`lines.custom_data`) shaped what the apps get from the Xtream API, but the MAG/Stalker portal ignored it (upstream 2.8.0 too), so a template picked on a MAG device changed nothing on the box. The portal now applies it with the same `CategoryTemplateService` rules the API uses:
  - live genres, movie and series categories (and their genre lists) are hidden, renamed and put in the template's order;
  - a channel, movie or series whose categories are all hidden is left out of every list (one with any visible category stays); asking for a hidden category lists nothing;
  - channels are not reordered, so channel numbers stay as they are (as in the apps).
  - New `src/Ministra/PortalCategoryTemplate.php`; used by `PortalHandler` (category lists) and `portal.php` (`getItems`, `getSeriesItems`).
  - A device's portal data is cached for up to 10 minutes, so a template change reaches the box within 10 minutes (or after a reboot once the cache has refreshed).
- Test `PortalCategoryTemplateTest` (including the SQL filter against MariaDB).

## v055 (2026-12-22)

Panel only: zapping, on-demand, fanout and the cluster are untouched.

- **Reseller MAG save warnings** (`ResellerAPI.php`). Saving a MAG device from the reseller panel without the optional device fields (serial number, STB type, image/hardware version, device IDs, version) logged one "Undefined array key" warning per missing field in the panel log. They are now read with `?? null`: the saved values are the same as before (NULL when not sent), without the warnings.
- Test `ResellerMagOptionalFieldsTest`.

## v054 (2026-12-22)

On-demand start speed. Zapping between running channels, fanout and the cluster are untouched; ffmpeg and its settings are unchanged.

- **Faster PHP monitor startup** (`console.php`). Every on-demand start (and every zap to a channel that is not running) launches `console.php monitor <id>`. For that command only, the console now registers `MonitorCommand` directly instead of scanning every command folder, and turns OPcache off for that CLI process (it cannot reuse a previous launch's opcodes anyway). Module commands and listeners still load as before; every other command keeps normal discovery.
  - Measured on DE: monitor startup 156–169 ms → 70–85 ms. Cold starts to first picture, same 11 channels in 4 alternating rounds: 0.58 s → 0.45 s typical (~0.13 s saved), 10 of 11 channels faster.
  - Contributed as "speed patch 2" from a v052 test install. Its "patch 1" (rewriting the rogue-ffmpeg kill with /proc scans) is not included: it saved ~0.02 s on our servers and changes the kill logic.
- Test `ConsoleMonitorFastPathTest`.

## v053 (2026-12-22)

Panel display only: zapping, on-demand, fanout and the cluster are untouched.

- **Manage Streams "server offline" triangles.** The stream tables (streams, created channels, radios, the per-server view) read `servers.last_status`, a copy the servers cron writes once a minute. That write bound `server_online` as a PHP bool, and `Database::query()` takes a first bind of `true` as its legacy unbuffered flag and drops it, so the UPDATE back to 1 failed (HY093). A server that was ever offline, e.g. a new load balancer before its first heartbeat on a fresh install, stayed at 0 for good, and its streams showed red warning triangles.
  - `ServersCronJob`: `last_status` is written as 1/0, the same fix as upstream 2.8.0 (and as v049's `remote_status`).
  - `TableController`: the four checks now use the live health `server_online` (heartbeat + cluster health from `ServerRepository`) instead of the cron copy. Fix reported from a fresh v052 install.
- Test `ServerOfflineFlagTest`.

## v052 (2026-12-21)
**Fix to v046: a stream the watchdog gave up on is retried again, as in v042. Nothing here changes zapping, on-demand starts or working streams.**

- **Seen:** TSN 4 (always-on, one source) on DE 2, 21 Dec. Its encoder exited at 07:57 UTC, and the v046 watchdog restarted it three times. Each start died after 4–5 s, so it gave up at 07:58 (`stop_failures`). The channel stayed down until released by hand at 14:08 UTC.
- **Why:** the streams cron skips every stream the watchdog reports. A given-up stream stayed in that report, so no PHP monitor was ever started for it again. In v042 the PHP monitor also stops after `stop_failures`, but the next cron pass starts a new one, so the stream is retried every minute and comes back by itself when its source does.
- **Now (`StreamProcess::reconcileSupervised`):** a stream the watchdog reports as given up has its row marked down (`stream_status` 1, no pid). The watchdog is told to let go of it (`DELETE /monitor/<id>`; its encoder is already gone), and it is left out of the watched list. The next cron pass starts the PHP monitor, exactly as in v042. Once the PHP monitor has the encoder running again, the watchdog takes it over as before. On-demand streams the watchdog gave up on (`on_demand_failure_exit`) are released the same way, so the next viewer gets a clean start.
- **Not changed:** streams that are running, restarting or failing over stay with the watchdog. The fanout daemon is unchanged.

Tests: `StreamRuntimeReadersTest` (a given-up stream is not kept and its row says down; a running stream with restarts is still kept); supervision tests pass; source gates pass.

---

## v051 (2026-12-21)
**One MAG portal fix. Nothing here touches stream starts, zapping, on-demand or delivery.**

- **MAG language list** (the language hunk of XC_VM 2.8.0 895d5725): the portal's locale list overwrote its own variable inside the loop. From the second language on, it read an array offset on an int ("Trying to access array offset on int", panel log on MAIN 21 Dec 05:40 UTC), and only the first language could ever show as selected. Each language is now compared with the device's own setting. The same commit's guard for a missing EPG `size` is also taken.
- Left out of that commit on purpose: its `create_link` changes (MAG play links) and removal of the firmware `update_url`. They change MAG playback and box behaviour, so they wait for a separate, tested version.

Tests: `MinistraLocaleListTest`; 212 portal/Ministra/active-code tests pass; source gates pass.

---

## v050 (2026-12-20)
**VOD metadata and subtitles from XC_VM 2.8.0. Off by default. Panel and VOD import only; nothing here touches stream starts, zapping, on-demand or delivery.**

- **IMDb/OMDb matching** (2.8.0 31e565d1; its migration → ours `113_vod_import_enrichment.sql`): the VOD importer and Watchfolder can match titles through IMDb as well as TMDB, with an optional OMDb key and per-title overrides. Off unless "IMDb lookups" is turned on in Settings.
- **Subtitles:** imported movies and episodes can get subtitle files from OpenSubtitles, SubDL, Podnapisi, YIFY, Titlovi, SubSource or Subdivx, in the languages you choose. Off unless turned on in Settings (or per folder) with at least one provider set up; some providers need your own key or login.
- These are third-party services that only you choose to use: nothing is contacted while the settings are off, and nothing goes to Vateron. Code matches 2.8.0's final files; XC_DM's best-effort VOD history (v048) is kept.

Tests: 357 VOD/settings tests pass; fresh-install schema loads; the upgrade migration runs and is safe to repeat; source gates pass.

---

## v049 (2026-12-20)
**One fix, MAIN's once-a-minute status cron only. Nothing here touches stream starts, zapping, on-demand or delivery.**

- **MAIN's server row refreshes again.** `Database::query()` reads a first value of `true` as an old "unbuffered" flag and drops it. The servers UPDATE in `ServersCronJob` opened with the reachability result (a bool), so on a reachable MAIN it ran one value short and failed with `HY093` every minute. MAIN's hardware, ping, version and own IP list then stayed stale. The value now goes as 1/0. XC_VM 2.8.0 has the same line. Load balancers in mode 2 never run that UPDATE.

Test: `ServersCronRemoteStatusBindTest`.

---

## v048 (2026-12-20)
**Reseller features from XC_VM 2.8.0, panel side only. Nothing here touches stream starts, zapping, on-demand or delivery.**

- **Keep bouquets on renewal** (2.8.0 a23b964b, its migration → ours `111_preserve_package_bouquets.sql`): a per-package switch, off by default, so a reseller renewal keeps the customer's current bouquets instead of resetting them to the package's. A renewal that would leave a line with no bouquets is refused (status 53).
- **Reseller sets the customer's country** (2.8.0 merge e07c7d89, XCVM-521; its migration → ours `112_add_reseller_forced_country.sql`): the admin allows it per reseller (`can_set_forced_country`, off by default) and a package can inherit, allow or fix the country. XC_DM's own `lines.allowed_countries` is unchanged.
- **Reseller category order** (2.8.0 merge 7c06bcc2, XCVM-523, plus abc6cd5f, d70f47da and the template part of 20d18035): resellers order a customer's categories with reusable or private templates. Template actions are authorised per owner.
- **Fix:** the VOD import history added in v047 is best effort. A history row that cannot be written no longer fails the import.

Tests: 671 related tests pass; fresh-install schema loads; source gates pass.

---

## v047 (2026-12-20)
**Low-risk features from XC_VM 2.8.0, panel side only. Nothing here touches stream starts, zapping, on-demand or delivery.**

Ported from the 2.8.0 tag (commit 876afbd2fe) and read against this tree first.
- **Emoji / four-byte UTF-8 in names** (2.8.0 eb9c36b6, its migration 113 → ours `108_stream_names_utf8mb4.sql`):
  - stream name/source/notes/channel id, category name, series title/plot/cast/director and provider stream names become utf8mb4;
  - all columns of each FULLTEXT index change together, and the ASCII import hash is unchanged;
  - there is no down migration (it would corrupt names saved after the upgrade);
  - tested on MariaDB 10.11: before, an emoji was stored as `?`; after, it is kept, existing names are unchanged and full-text search works;
  - on MAIN the tables are 1.0 MB (streams) and 15 MB (provider streams): a second or two.
- **Clear stream-save and EPG errors** (2.8.0 cc19f06e): the stream form says what failed (no source, duplicate source, bad M3U file, invalid EPG entry with its channel and source, session expired, network) instead of "an error occurred". The two `diagnostics_panel_logs_*` strings in that commit are left out (the upload feature is not taken).
- **Module database backups** (2.8.0 27a1b229, 4cb09007, c6cf68f0 + its final `ModuleBackup.php`):
  - uninstalling a module first saves its tables to a checksummed backup listed under the admin menu, from where they can be restored, downloaded or deleted;
  - **fix to 2.8.0:** PHP's stat cache still held the empty file's size when the backup was checked, so `filesize()` read 0 and every backup failed, and with it every uninstall of a module that has tables. `clearstatcache()` comes before the check;
  - restore and delete stay cross-site safe through `requireXhr()`, as 2.8.0's site-wide `RequestSecurity` is not taken;
  - `Database::query($sql, true, …)` now skips the unbuffered flag when collecting bind values. No existing caller uses that form.
- **VOD import history** (2.8.0 98cd2d7a, 9f1556cd, and the two related files of da6898bc):
  - an admin page lists each movie/series import with its result and why a match failed;
  - a failed match can be retried with a corrected title (migrations 109/110, table `vod_import_logs`);
  - metadata imports are guarded against TMDb answers without the expected fields;
  - the history page escapes quotes in its table cells.
- **Not taken from the low-risk list:** source track details in movie/episode forms (2.8.0 de16f4fa). They work only for VOD files stored on a server, need a new load-balancer API action, and widen the default scan roots to `/home`. Left for later.
- **Tests:** new and upstream unit tests for these parts pass against a local MariaDB (92 + 174). Gates: procedural-use, LB archive, vendor and core-cluster pass; `check-lb-settings-keys` was already stale before v047.
- **Install:**
  1. MAIN hotfix, then `console.php db:migrate` (migrations 108-110);
  2. rebuild MAIN's LB package;
  3. LB hotfix on each node (core files only, no restart).

---

## v046 (2026-12-20) — trial on DE only
**Open, adopt-only encoder supervision in the fanout daemon (open-1.2.0). Off by default, switched on per node.**
- **Why:** every running stream has its own PHP watchdog (`XC_VM[<id>]`, about 22 MB private memory). At the operator's normal load (Odin: about 410 channels watched at once) that's about 9 GB across the load balancers.
- **Why not 2.8.0's:** XC_VM 2.8.0 moved watching into its closed `xc_fanout`, which XC_DM can't use. Tested on the 2.8.0 test server (20 Dec): after an encoder kill, viewers froze for 13.4 s, against 9.3 s with the PHP watchdog. That's no faster, only less memory.
- **Switch:** the file `bin/xc_fanout/supervise` on the node.
  - Present: `GET /monitors/state` answers `accepting: true, features: ["adopt_only"]`.
  - Absent: nothing changes (`accepting: false`, as in every earlier version).
  - Removing it stops new hand-overs; streams already supervised stay so until they stop.
- **Adopt only:**
  - the daemon takes a stream only while its encoder is running (pid file + playlist in its command line, else 409);
  - it never starts one, so every start, restart and zap stays on the PHP path, unchanged;
  - `cron:streams` hands over running streams each minute (`superviseStream` → new `adoptIntoSupervisor`);
  - the PHP watchdog is ended only after the daemon answered 204, and an adoption keeps the stream's HLS key and does not re-register its ingest (no buffer reset);
  - specs with fps or audio-loss checks or scheduled restarts are refused (422) and keep their PHP watchdog.
- **The daemon (`supervise.go`):**
  - notices its own encoder exiting at once, and an adopted one within 250 ms;
  - notices no data for `supervise_stall_sec` (default 20 s);
  - restarts at once, re-opening the ingest as a PHP restart does;
  - treats a start without data within the policy's start timeout as a failure: next source after `stream_fail_sleep`, `on_demand_failure_exit` / `stop_failures` give up;
  - goes back to the first source when its probe answers (`priority_backup_sec`);
  - reports the state the panel's reconcile writes;
  - handles `DELETE /monitor/<id>` (release) by killing the encoder;
  - keeps specs in `monitors.json`, and a restarted daemon re-adopts what still runs.
- **Known gap:** restarts by the daemon are not written to the panel's stream logs (`streams_logs`); they go to `xc_fanout.log` (`[sup]`).
- **Tests:**
  - 8 Go tests (refusals, adoption, restart within 2 s, failover, give-up, release, re-adoption after a daemon restart), clean with `-race`;
  - PHP `AdoptOnlySupervisionTest`.
- **Changed files:**
  - `bin/xc_fanout/xc_fanout` (open-1.2.0);
  - `Domain/Stream/StreamProcess.php`;
  - `Streaming/Fanout/FanoutClient.php`;
  - `Core/Config/ConstantsInitializer.php`.
- **Install (trial):** LB hotfix on DE only, which restarts DE's fanout daemon (DE viewers reconnect once). Then `touch /home/xc_vm/bin/xc_fanout/supervise`.
- **Rollback:** remove the file, then roll back to v045 from `/root/backup-v046`.

---

## v045 (2026-12-20)
**Automatic Ubuntu updates no longer restart XC_DM. Updated libraries are picked up by a weekly restart in the quiet hour.**
- **Seen:** `xc_vm.service` stopped and started a few seconds after an unattended upgrade, which dropped every viewer on that server for 2-5 s:
  - DE 2 on 19 Dec 06:22 UTC;
  - DE on 20 Dec 06:32 UTC (curl and perl updates; fanout log: all streams removed 06:32:31, back 06:32:34);
  - MAIN on 20 Dec 06:40 UTC.
- **Cause:** Ubuntu's `needrestart`, which unattended-upgrades runs, restarts every service using an updated library.
- **New `bin/install/host_maintenance.sh`** (runs once as root, idempotent, leaves a file already present alone):
  - writes `/etc/needrestart/conf.d/xc_dm.conf` with `$nrconf{override_rc}{qr(^xc_vm\.service$)} = 0;`, so updates still install but xc_vm is never restarted by them;
  - installs `/usr/local/sbin/xc_dm-weekly-restart.sh` and `/etc/cron.d/xc_dm-weekly-restart`.
- **The weekly restart:**
  - runs on Tuesday at 02:xx UTC, the quietest hour by 5 days of activity;
  - restarts xc_vm only when an XC_DM process still uses a replaced (deleted) library (`XC_DM_RESTART_ALWAYS=1` forces it);
  - is staggered: load balancers at minute `(server_id × 5) mod 45`, MAIN at :50;
  - logs to `/var/log/xc_dm-restart.log`, and notes when a reboot is required.
- **Where it runs:**
  - the MAIN installer runs it after installing the systemd unit;
  - the panel's LB install (`ServerInstallCommand::installSystemdService` → `LbInstallFlow::installHostMaintenance`) sends both scripts from MAIN to a private directory on the node and runs it there with the node's server id. It's best effort and never stops an install.
  - Nothing runs from the tree at boot: a root-run script must not be writable by `xc_vm`.
- **Existing servers:** MAIN, DE, DE 2 and Poland got the same files by hand on 20 Dec (cron minutes 00/05/10/15), so the hotfix only updates the tree.
- **Changed files:**
  - `bin/install/host_maintenance.sh` (new);
  - `bin/install/xc_dm-weekly-restart.sh` (new);
  - `Cli/Commands/LbInstallFlow.php`, `Cli/Commands/ServerInstallCommand.php`;
  - `Core/Config/ConstantsInitializer.php`;
  - the installer;
  - test `LbInstallHostMaintenanceTest`.
- **Not in v045:**
  - **Fanout supervision.** Each running stream already has a PHP watchdog (`XC_VM[<id>]`, about 22 MB private memory) that restarts it, so the gain is memory, not robustness. Moving it into the open fanout means rebuilding the watchdog's source failover, health checks and state writes in Go. That's its own version.
  - **2.8.0's network hardening** (XCSEC-7). It makes PHP ignore `X-Forwarded-For`, which would make every client of a restream proxy line look like the proxy's IP.
- **Install:** MAIN hotfix (no restart needed), then rebuild MAIN's LB package. The LB hotfix carries only the two scripts.

---

## v042 marked STABLE (2026-12-20)
v042 has run on all four servers (MAIN and load balancers DE, DE 2, Poland; cluster mode 2, agent open-0.2.6, fanout open-1.1.5) since 2026-12-19 06:05 UTC with no faults:
- **Agents:** flat at 11-12 open fds and 13-18 MB RSS on every load balancer (the v039 socket leak has not come back); no agent errors or crashes. Fanout fds tracked viewers.
- **Load:** evening peak 207 viewers at once (188 on DE 2, ~51% of its 1 Gbit port), load ~3 on 6 cores.
- **Playback:** hourly checks of random on-demand channels, about 190 cold starts on working sources. Most start in 0.5-1 s (median 0.79 s, 90th percentile 2.0 s); occasional 5-13 s starts come from the provider's own channel start.
- **Known, accepted:** about 4% of starts gave sound without picture, all on channels whose encoder sends many recovery-point I-frames without SPS/PPS (UK: ITV 2 FHD, IT: SKY UNO FHD / +1, UK: AMC UK, UK: E! ENTERTAINMENT B). A fix exists (v043/v044, withdrawn) but would change zapping time, so it is left for later. UK: E! ENTERTAINMENT B also fails at its source.
- **Only alert:** a provider source (Quest) down 15:19-22:11 UTC on 19 Dec.

Next versions build on v042 (next number v045).

---

## v043 and v044 — withdrawn (2026-12-19)
Built but never installed. They changed where the fanout starts a viewer (only on keyframes carrying SPS/PPS) to stop an occasional "sound, no picture" start on UK: ITV 2 FHD; v044 could delay a cold start that lands on a recovery-point frame by up to one GOP. The operator chose to keep zapping time untouched and stay on v042 (19 Dec): both were reverted, and the next version builds on v042. The analysis and the fix stay in git history (commits 53a41fd7, f60d0969) if needed later.

---

## v042 (2026-12-19)
**On-demand starts no longer run ffprobe each time.**
- After v041 (19 Dec), MT: NET TV cold starts were 0.8-1.0 s in 4 of 9 runs and 3-5.8 s in the others. Traced on DE 2: the stream's PHP monitor ran ffprobe on the source before launching ffmpeg, 0.06-6.2 s; by hand the same probe took 3.2 s and 6.2 s on NET TV HD and 0.2 s / 5.1 s on UK: ITV 2 HD (it often reads its whole 5 s analyze window). The open fanout daemon does not supervise encoders (`accepting: false`), so every on-demand start goes through the PHP monitor, and its probe cache was used only within 300 s.
  - **`Domain/Stream/StreamProcess.php`:** an on-demand start reuses its source's cached probe for 24 h (always-on restarts keep 300 s). A start that fails three times probes again, and editing a source clears its cache.
  - **Fix:** a first probe was never cached: with no cache file, `$rFromCache` stayed true, so the write below was skipped and every later start probed again. A start that probes now always writes its result.
- **Changed files:** `Domain/Stream/StreamProcess.php`, `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix, rebuild MAIN's LB package; LB hotfix on each node (`php -l`; no restart: each monitor is a new PHP process).

---

## v041 (2026-12-19)
**On-demand TS starts no longer wait for the first HLS segment.**
- Seen on MT: NET TV HD / NET TV B (DE 2, 19 Dec): cold starts took 4-10 s where UK: ITV 2 HD took ~1.3 s. Measured on a cold start: the fanout daemon had the stream's data 0.32 s after the monitor started, but `live.php` handed the TS viewer over only when `23_0.ts` appeared, at 5.54 s (first byte 6.1 s). ffmpeg writes that file when it closes its first HLS segment, at the source's second keyframe; NET TV sends a keyframe every 10 s (ITV 2: every 1-2 s), so its viewers waited 5-10 s for a file they are not served from. Not the cause (checked): the source (first keyframe in 0.2 s), Odin's `/probe/` (404 in 0.01 s), ffprobe (0.15-0.3 s), the 1.5 MB probesize.
  - **`Public/stream/live.php`:** with fanout delivery, the wait for a starting stream also ends as soon as the daemon reports data for it (`FanoutClient::isStreamFed`, checked every 50 ms); the daemon's TS handler starts the viewer at a keyframe. Fanout off (legacy) and HLS (`.m3u8`) viewers wait as before (an HLS player needs a whole segment anyway).
- **Changed files:** `Public/stream/live.php`, `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix, rebuild MAIN's LB package; LB hotfix on each node (`php -l`; no restart needed).

---

## v040 (2026-12-19)
**Fix: an HLS viewer who left kept its on-demand stream running.**
- Seen on DE 2 (19 Dec 05:20 UTC): MT: NET TV B and NET TV HD ran for minutes with nobody watching. The agent's registry still held an HLS viewer for each (user 64), its last playlist request 381 s old; MAIN had already ended its own row (its 30 s rule), so the panel showed 0 viewers, but the Ondemand daemon counts the node's agent registry (`NodeStreams::viewers`) and kept the stream. In mode 2 nothing ended an HLS record on the node: XC_VM's design gives that to the agent (`hls_reaper`, HlsReaping), which the open agent did not do. TS viewers were not affected (the fanout reconcile closes them).
  - **xc_agent open-0.2.6:** an open HLS record whose `hls_last_read` has not changed for 30 s (the agent's clock, as the legacy reaper's STALE_AFTER) is ended: P0 `conn.close` to MAIN, and the record is kept here ended (a late playlist request is not resumed; pruned after 300 s). Timeshift HLS viewers are ended the same way, as before on MAIN. The agent does not claim `hls_reaper`, so MAIN keeps its own 30 s rule for its rows. New test `hlsreap_test.go`.
- **Changed files:** `selfhosted/xc_agent_open/internal/agent/registry.go`, `client.go`, `hlsreap_test.go`; `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix, rebuild MAIN's LB package; LB hotfix on each node, then restart `xc_agent`.

---

## v039 (2026-12-19)
**Fix: the agent leaked one socket a second, filling RAM on the load balancers.**
- Seen on DE (19 Dec 04:52 UTC): `xc_agent` at 1.1 GB with 47,014 open sockets after 13 h, about one per second of uptime; DE 2 the same and Poland in proportion. DE (3.8 GB, no swap) had 0.66 GB left. Cause: the agent's client for the fanout's control socket built a new HTTP transport on every call. Since v036 the agent asks the fanout every second, and each transport left an idle keep-alive connection open for ever (the fanout's control server had no idle timeout either). The data-plane parent relay had the same pattern, once per relayed request.
  - **xc_agent open-0.2.5:** one fanout client per agent (2 idle connections at most, closed after 30 s idle) and one shared relay client; the response is drained so the connection is reused. New test: 200 calls open at most 2 connections.
  - **xc_fanout open-1.1.5:** the control socket closes connections idle for 60 s. Takes effect when the fanout next restarts; the agent fix alone stops the leak.
- Restarting `xc_agent` on each LB frees the leaked sockets at once (done on DE, DE 2 and Poland on 19 Dec 04:55 UTC; viewers unaffected).
- **Changed files:** `selfhosted/xc_agent_open/internal/agent/registry.go`, `dataplane.go`, `client.go`, `fanoutclient_test.go`; `selfhosted/xc_fanout_open/main.go`; `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix, then rebuild MAIN's LB package; LB hotfix on each node, then restart `xc_agent` (`kill` it; `run.sh` starts it again).

---

## v038 (2026-12-18)
**On-demand: keep v036's speed, take back its risky waits.**
- After v036/v037 some channels were "super fast" but on-demand overall felt worse (operator, 18 Dec). v036 shortened the wait for a *new* viewer the fanout had not reported yet to 5 s (agent) and 8 s (MAIN's `fanout_sync`); the hand-over to the fanout only comes once the stream has started, so a slow cold start (11 s, 18–27 s seen on MAIN) could have its viewer closed while the stream was still starting.
  - **xc_agent open-0.2.4:** that wait is 20 s again. Kept from 0.2.3: the 1 s comparison, and a viewer the fanout *has* reported is closed after 2 misses (~2 s): channels still stop ~2 s after a watching viewer leaves.
  - **`fanout_sync`:** row grace 20 s again; the 3 s pass is kept.
- **Source Read Timeout default 15 s** (was 5): a source slow to send its first data is not cut; a hung one still ends after 15 s instead of never.
- Kept from v036: the 90% prebuffer and the finer polling (the faster cold starts).
- **Changed files:** `selfhosted/xc_agent_open/internal/agent/registry.go`, `client.go`; `Cli/Commands/FanoutSyncCommand.php`, `Domain/Stream/StreamProcess.php`, `Public/Views/admin/settings.php`, `Core/Localization/lang/en.ini`, `bin/install/database.sql`, `migrations/database/up/107_add_source_read_timeout.sql`, `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix (includes v037's files) then `console.php db:migrate`; LB hotfix on each node.
- **LB package:** a hotfix on MAIN does not rebuild `bin/install/loadbalancer.tar.gz`, which new load balancers get from MAIN; Poland, installed from the panel on 18 Dec, got v032 that way. The package was rebuilt from MAIN's v038 tree on 18 Dec (22:16 UTC; checked: label v038, agent open-0.2.4, changed files identical to MAIN's). From now on every MAIN install also rebuilds it (`/root/rebuild_lb_package.py`) and checks its label.

---

## v037 (2026-12-18)
**A hung source connection no longer stalls an on-demand start for 11 s.**
- Seen on BBC 1 FHD (DE, 18 Dec 15:18 UTC): ffmpeg connected to its source, got nothing, and waited until the stream monitor gave up on it 11 s later; the retry had its first segments in 0.27 s. ffmpeg had no read timeout: tested on DE against a source that accepts and never answers, it waited without end (18 s cut), and with `-rw_timeout 3000000` it ended in 3.1 s.
- **New setting "Source Read Timeout (sec)"** (Settings → on-demand, next to Instant Off Grace; `source_read_timeout`, default **5**, 0 = off, 0–60): HTTP(S) sources get `-rw_timeout` beside the existing `-reconnect` flags. A hung first connection ends after that long and the monitor retries; mid-stream a stall becomes a reconnect. Raise it for sources slow to send their first data (a source that is itself on-demand elsewhere).
- Sent to load balancers with the other settings (`lb_settings_keys`).
- **Changed files:** `Domain/Stream/StreamProcess.php`, `Public/Views/admin/settings.php`, `Core/Localization/lang/en.ini`, `Core/Cluster/lb_settings_keys.php`, `bin/install/database.sql`, new migration `migrations/database/{up,down}/107_add_source_read_timeout.sql`, `Core/Config/ConstantsInitializer.php`.
- **Install:** MAIN hotfix, then `console.php db:migrate` on MAIN (adds the column); LB hotfix on each node.

---

## v036 (2026-12-18)
**On-demand: faster starts, and "instant off" really instant.**
- **Instant off took 20–25 s** after the last viewer left (measured on DE and on MAIN): the stream stops at once when its viewer count drops, but a daemon-served (fanout) TS viewer who left was still counted. On a cluster node the agent closed a viewer only after 20 s unseen by the fanout, checked every 5 s; on MAIN/legacy nodes `fanout_sync` checked every 10 s with a 20 s grace.
  - **xc_agent open-0.2.3:** compares the fanout's viewers every 1 s; a viewer the fanout has reported is closed when missing from 2 passes in a row (~2 s), one never reported after 5 s (was 20 s from the last sighting). New `reconcile_test.go`.
  - **`fanout_sync` (MAIN, legacy nodes):** every 3 s (was 10), row grace 8 s (was 20); the drop of daemon viewers without a row keeps its 20 s.
- **Cold start served sooner (`Public/stream/live.php`):**
  - the 2 s client prebuffer counts as reached at 90%: a source cutting 1.92 s segments waited a whole second segment (~2 s) for 0.08 s of video (channel 386: 3.9 s);
  - the first segment is looked for every 25 ms (was 100) and the prebuffer every 50 ms (was 200), the same total waits.
- **Changed files:** `Public/stream/live.php`, `Cli/Commands/FanoutSyncCommand.php`, `Core/Config/ConstantsInitializer.php`, `selfhosted/xc_agent_open/internal/agent/registry.go`, `client.go`, new `reconcile_test.go`.
- **LBs need the new agent and live.php** (LB hotfix); MAIN needs the main hotfix.

---

## v035 (2026-12-18)
**Switching the cluster off no longer breaks the load balancers.**
- Switching the LB API (cluster) off while nodes were in mode 2 left them refused by MAIN (`503 DISABLED`) and still refusing MAIN's database: viewers already watching kept playing, but new plays and on-demand starts failed ("server offline"), seen on 18 Dec with Rete 4.
- **Agent stand-down (xc_agent open-0.2.2):** when MAIN answers `DISABLED` for 60 s, a node that still holds MAIN's database credentials writes `flows.json` as mode 0 (state `standby`, every flow off), so its PHP works the legacy way (database, Redis, own caches) until MAIN answers again; then it takes its mode back by itself. Both are logged. A node without credentials (stripped) does not stand down.
- **Panel guard:** the LB API cannot be switched off while any enrolled node has had its database credentials stripped (it would have no legacy path); the settings page says why.
- **Changed files:** `selfhosted/xc_agent_open/internal/agent/agent.go`, `client.go` (version), new `standdown_test.go`; `Domain/Cluster/NodeRegistry.php` (`strippedServers`), `Domain/Server/SettingsService.php`, `Core/Localization/lang/en.ini`, `Core/Config/ConstantsInitializer.php`. The agent source's `cmd/xc_agent/main.go`, missing from the repository copy, is added.
- **LBs need the new agent** (LB hotfix: `bin/xc_agent/xc_agent`, `bin/xc_agent/OPEN`); MAIN needs the main hotfix.

---

## v034 (2026-12-18)
**A new load balancer joins the cluster by itself.**
- Since the self-hosted LB install was written (before the cluster existed), it installed every LB the legacy way and never reached upstream's cluster enrolment, so a new LB stayed out of the cluster with nothing in its log (seen with server 7 on 18 Dec, enrolled by hand).
- Now, when the cluster API is on, the self-hosted LB install, before marking the node installed: enrols it (upstream's `LbInstallFlow::provisionCluster`, with the open `xc_agent` the LB package ships; nothing is downloaded), switches its eight flows on (upstream's `flowsOn`), and moves it to cluster mode 2 once the mode gate allows (root's pin, the node heard, its streams served locally; up to 5 minutes). Each step is in the install log.
- Never fatal: a node that cannot enrol stays legacy, one whose gate does not open stays in mode 1 with its flows on, and the log says why. With the cluster API off nothing changes.
- The node keeps the database credentials the install gives it (the setting's credential-free api install is not built by this route); removing them stays the separate, irreversible step after 7 days in mode 2.
- **Changed files:** `Cli/Commands/ServerInstallCommand.php`, `Core/Config/ConstantsInitializer.php`.
- **Tested** in the sandbox with a fresh node (agent from source, MAIN's cluster API on the local router): enrolled, all eight flows on, root pin ready; the last gate (streams served locally) needs a node with the panel tree, which the sandbox node lacks.

---

## v033 (2026-12-17)
**Provider Streams window: Import and Copy URL.**
- The Provider Streams window opened from the providers list (the streams count, or the list button) showed only "scan source". Each row now also has **Import** (opens Add Stream with the name, source URL and logo filled in) and **Copy URL**, as the provider's edit page already had. The URL is built the same way (scheme, host, port, the provider's login, the HLS or TS extension). Shown to admins with the add-stream permission only. Copy works on a plain-HTTP panel too (a fallback when the browser's clipboard API is unavailable).
- **Changed files:** `Public/Views/admin/providers.php`, `Core/Config/ConstantsInitializer.php`.

---

## v032 (2026-12-17)
**Cluster fixes found on STREAM VPS DE in mode 2.**
- **Ended viewers no longer pile up in the agent** (`xc_agent` open-0.2.1). A viewer's record that has ended is dropped from the agent's registry 5 minutes after it ended, matching MAIN's own rule (cron:users deletes an ended row after 300 s and tells the node nothing). Before, they stayed for good: DE held 572 records for 128 open viewers. Open records and records re-opened within the 5 minutes are kept. Test: `TestPruneDropsEndedAfterKeep`.
- **MAIN no longer sends the "pin core" command to nodes.** Pinning (`cluster_pack`) belongs to Vateron's licensed core; the open core makes no pin and says so (`cluster_info()['pin'] === false`), and `CorePins::supported()` makes MAIN skip the offer. Before, every node refused it once an hour. A node's lease is judged from its agent's file, as before. The repo's `CorePinTest` suite passes but for `testAnOldExtensionRefusesCleanly`, which fails the same way without this change.
- **Changed files:** `Domain/Cluster/CorePins.php`, `Core/Compat/OpenClusterCore.php`, `Core/Config/ConstantsInitializer.php`, `bin/xc_agent/xc_agent`, `selfhosted/xc_agent_open/*`.

---

## v031 (2026-12-17)
**Cluster stage 2, second part: the open agent `xc_agent` open-0.2.0 adds CONNECTIONS and DATAPLANE, the two flows mode 2 needs.**
- **CONNECTIONS:** the agent keeps the node's viewers (`/v1/conn/...` on its socket: register with admission, get, find, counts, oldest, touch, close, delete, seed), saves them in `config/cluster/registry.snap`, and mirrors every change to MAIN as P0 events (`conn.upsert`, `conn.remove`, `conn.close`). Admission follows the contract: a token's `adm` claim admits at once; otherwise `conn_admit` within 1.5 s; MAIN out of reach applies `lb_offline_admission` (local, allow, deny). It closes the fanout's TS viewers that left (checked against the daemon's `/connections` every 5 s, 20 s grace), sends `conn_digest` with every heartbeat and its whole registry when MAIN asks, and runs `conn.close`, `conn.drop` and `conn.drop_line`.
- **DATAPLANE:** relay and file tickets (from the stream records and the delta refresh, kept only when they verify for this node), `/v1/nonce` (180 s window), `/v1/file_digest` (node-signed), and the loopback proxy on 127.0.0.1:31290 (`/relay/<k>/<id>.ts`, `/xfile/<k>/<ref>` with per-chunk digest checks). It says `relay` at hello only while it holds the port.
- **Also:** the heartbeat carries the node's audit (settings misses, connect counters) and its lanes; `lease_state.json` anchors MAIN's clock for NodeLease and RelayGuard; an agent started before its token is installed no longer marks itself stopped.
- **Tested** against a test panel's real API: admission (MAIN refused an unknown line), registry upserts and removes reaching MAIN's `lines_live`, the digest against the panel's vector, the nonce window, the file digest, the proxy refusing a request without a ticket.
- **Changed files:** `bin/xc_agent/xc_agent`, `Core/Config/ConstantsInitializer.php`, `selfhosted/xc_agent_open/*`.

---

## v030 (2026-12-17)
**New (cluster stage 2, first part): the open cluster agent `xc_agent`. The cluster stays OFF; nothing changes for running servers until an LB is enrolled.**
- **What it is:** the load balancer's end of the cluster API, written in Go from the open panel sources and the shared test vectors (`selfhosted/xc_agent_open`, AGPL-3.0). Vateron's agent is closed and downloaded from GitHub; this one is bundled in the installer and the LB package (`bin/xc_agent/xc_agent`, marker `bin/xc_agent/OPEN`).
- **Accuracy:** the wire crypto (SEAL, BOX, canonical requests and MAC, token opening, session keys, node and panel signatures, relay and file tickets, file digests) passes `cluster_vectors.json`, `cluster_canonical_vectors.json` and `cluster_dataplane_vectors.json` byte for byte.
- **Built and tested against a test panel's real `/cluster/v1/` API:**
  - enrolment: `keygen`, `probe`, `install`, then `enrol_complete`;
  - `hello` and heartbeats with telemetry (TELEMETRY flow: the panel builds the LB's dashboard stats from them);
  - token refresh at half-life, and automatic re-key after expiry;
  - event lanes p0/p1 (TELEMETRY, LOGS, STREAMS, CONTENT events), numbered, resent byte for byte until main has them;
  - signed commands (COMMANDS flow): `cluster:exec` hand-over, token rotation, fence/unfence, quarantine, `config.changed`, resync;
  - the replica (CONFIG/STREAMS flows): every whole section, the blocklist with its deltas, the R2 streams section (full pass, deltas, 5-minute resync), then `cluster:apply`;
  - local socket `agent.sock`: `/v1/status` and `/v1/main/<op>`.
- **Not built yet:** CONNECTIONS (the agent's viewer registry), DATAPLANE (relay proxy, tickets), mode 2. Their flows must stay off.
- **Changed files:** `Core/Config/ConstantsInitializer.php` (build label), `selfhosted/xc_agent_open/*`, the package scripts.

---

## v029 (2026-12-17)
**New (cluster stage 1): the open cluster core. The cluster stays OFF; nothing changes for running servers.**
- **What it is:** XC_VM's newer cluster mode lets load balancers work without main's database password, keep admitting viewers when main is down, and stop hitting main's database on every play. It depends on Vateron's closed, licensed core extension. v029 adds an **open replacement for main's side of that core**, `Core/Compat/OpenClusterCore.php`, with no licence and no licence server. It provides:
  - the cluster root (panel signing key, cluster key, panel box key);
  - node tokens and their session keys;
  - panel signatures and command classes;
  - leases and revocation floors;
  - sealing to this machine, and opening enrolment bodies;
  - disaster-recovery export and import.
- **Accuracy:** checked **byte for byte** against the official test vectors that Vateron's Rust core generates and its agent must pass. That covers the cluster key, the token message and MAC, the token document, the sealed token, all four session keys and every panel-signature case (18 checks). A 36-check lifecycle test (root, token, the agent opening it, both sides' session keys, revocation, signatures, leases, sealing, disaster recovery) is now in the repo as `tests/Unit/OpenClusterCoreTest.php`. The repo's own cluster test suites still pass; the one failure seen is an old one, unrelated, and present without this change.
- **In the panel** (tested in a test panel):
  - `console.php xcvm_core status` reports "cluster API 1 → usable";
  - `console.php cluster:init` creates the root, and running it again leaves it unchanged;
  - `cluster:export-keys` / `cluster:import-keys` work;
  - the Cluster overview shows the panel key, "Licence gate: Open" and "Extension: xcdm-open-1".
  
  The root lives in `config/cluster/core/` (mode 0600, owned by xc_vm), sealed to the machine.
- **The licence:** this core answers its own cluster contract with no licence. `XC_VM::license_valid()` stays false, so nothing else behind Vateron's licence is switched on.
- **Not yet (stage 2):** the open **agent** for load balancers, and the pin package a new LB receives (`cluster_pack` answers "not supported" until then). Stage 2 needs two spare test servers.

## v028 (2026-12-17)
**Fix: search dropdowns were still empty when opened (v027 fixed typed searches only)**
- **Seen in Firefox's Network tab:** opening the Reseller box sends a request whose only parameter is `action=reguserlist`, with no `search` and no `page`. The panel lists names only when a `search` is present, so it answered "0 users" (a 42-byte reply), while typed searches (`search=ma`) worked. The original XC_VM behaves the same.
- **Now:** a request with no search counts as an empty one, so opening the box lists the first page (up to 100 names; typing still narrows it). Applied to all 9 dropdown searches with the same check:
  - admin: reseller/owner filter, line/MAG/Enigma search, series, streams, adaptive-profile, title-sync and EPG searches;
  - reseller panel: line search and channel search.
- Tested: a request with only `action` now lists the users; empty and typed searches are unchanged; a name that matches nothing returns nothing.

## v027 (2026-12-17)
**Fix: search dropdowns showed "No results found"**
- **Seen:** the admin MAG Devices **Reseller** filter listed nobody, even though 4 resellers exist and own the devices listed.
- **Cause:** the dropdown (Select2) sends `page=` with an empty value on its first request. The panel read that as page 0 and asked the database for `LIMIT -100, 100`, which MariaDB rejects. The count came back right but the list empty. Reproduced with the panel's own jQuery 3.7.1 and Select2 (request: `./api?search=&action=reguserlist&page=`) and in a test panel: `total_count 1, items []` before, the user listed after.
- **Fixed in all 8 places with the same code:**
  - admin: reseller/owner filter (MAG Devices, Lines and others), line/MAG/Enigma search, four stream-tool searches;
  - reseller panel: line search and channel search.
  
  An empty or missing page now means page 1.

## Known-good baseline: v026 (2026-12-17)
Confirmed by the operator on the live servers (MAIN, STREAM VPS 1, STREAM VPS DE): live channels, on-demand channels and movies all play at their best with v026, with fanout ON. Use this version as the reference to compare later versions against.

| Measured 2026-12-17 (from the operator's PC) | Result |
|---|---|
| Zapping, always-on channels on STREAM VPS 1 | first picture 0.70–0.81 s (same as fanout off) |
| Cold on-demand start (channel stopped) | first picture 1.2–2.1 s (one source with 10 s keyframes: about 9 s) |
| Fanout daemon memory (open-1.1.4) | STREAM VPS 1 about 500 MB, DE about 250 MB, MAIN about 170 MB; stable |
| Fanout run, about 3.5 h with about 80 viewers (78 on fanout) | no errors, no unexpected daemon restarts |

Settings at this baseline: `fanout_enabled` 1, `client_prebuffer` 2, `seg_time` 10, `probesize_ondemand` 256000, MariaDB `max_connections` 300. Known source problems (not panel): channels 12, 13, 24, 25 slow or off-air, with fanout on and off.

## v026 (2026-12-17)
**Fix: on-demand channels started slowly with fanout on**
- **Cause:** since v008, every channel start with fanout on used an input probe of at least 10 MB / 10 s (a workaround for sources that crashed ffmpeg's `tee` output with "dimensions not set"). Measured on MAIN with the panel's exact command: first frame after a median **0.23 s** with the normal probe, against **4.3 s, worst 11 s**, with the 10 MB / 10 s floor. On-demand channels start on every first viewer, so they paid it every time. Live tests (cold start, first byte): channel 11 took 3.96 s with fanout on, against 1.03 s with it off.
- **Now:** every channel starts with its normal probe. Only a channel whose start actually failed with that `tee` error gets the long probe, from its next start on. The panel learns this per channel: a marker `tmp/tee_probe_<id>`, plus an "FFMPEG Error" entry in the stream log, valid for 7 days. On the source tested, the normal probe started cleanly 10 times out of 10.
- **Noticed while testing (not changed):** some on-demand sources are slow or down by themselves, with fanout off too. NET TV B (24) took 17 s; NET TV HVEC (25) and TVM + B (13) went off-air after 20 s.

## v025 (2026-12-17)
**Fanout daemon open-1.1.4: about 40% less RAM per watched channel**
- **Why:** monitoring found that each watched channel held about 170 s of video in RAM: the 70 s buffer that new viewers join from, plus a full HLS window of 10 segments. The HLS segments copy the same video again. On STREAM VPS DE, one FHD channel (CANALE 5) used 167 MB. At the planned 500 watched channels per LB, that would be about 80 GB.
- **Now:** a channel that no HLS (`.m3u8`) player has used in the last 2 minutes keeps only its **3 newest HLS segments**. That is still enough for a new HLS player to start at once; as soon as one does, the channel goes back to the full window. TS viewers (most boxes) are not affected.
- **Effect:** about 100 s of video per watched TS channel instead of 170 s. In the sandbox: 24.9 MB against 39.4 MB for the same channel. Adjustable in `bin/xc_fanout/config.json`: `hls_idle_sec` (default 120; 0 = always keep the full window) and `hls_idle_keep` (default 3).

## v024 (2026-12-17)
**New: see at a glance whether fanout is on, and who it serves**
- **Top bar, every page:** a **FANOUT** (green) or **FANOUT OFF** (grey) badge. Clicking it opens Settings > Streaming, where the switch is. Shown to admins who can open Settings.
- **Dashboard, every streaming server's card:** **FANOUT · N** (green; N = viewers that server delivers through fanout right now), **FANOUT OFF** (grey), or **FANOUT DOWN** (red: fanout is on but the daemon on that server is not running or has not reported for a minute).
- **Streams list, Resources column:** next to ffmpeg / CPU / RAM:
  - **fanout · N** (blue): the channel is fed into the daemon on its server, which serves N viewers of it.
  - **legacy** (yellow): fanout is on, but this channel is not fed into the daemon (not restarted since fanout was switched on, or the daemon is down). Its viewers use the old path.
  - **No badge:** fanout is off.
- How it works: each server's per-minute streams check asks its daemon once for all its channels (new `GET /streams` in fanout daemon **open-1.1.3**), so it stays light with hundreds of channels per server. The "Resources: ffmpeg" label is unchanged: ffmpeg still produces each channel, and fanout delivers it.

## v023 (2026-12-17)
**Fanout daemon open-1.1.2: the real cause of the slow zapping with fanout on**
- **Fix:** the panel's `client_prebuffer` (yours is 2) reaches the daemon as `prebuffer=2`, and the daemon read it the opposite way from the legacy path:
  - **Legacy:** sends *at least* that many seconds, as whole segments.
  - **The daemon (up to 1.1.1):** started at the oldest keyframe *within* the last 2 s, so *at most* 2 s. On channels with long keyframe intervals that usually meant the newest keyframe, often a fraction of a second old.
  - v022's change applied only when no prebuffer was requested, so it did not help on your panel: live retest medians were still 3–4 s.
- **Now** a viewer starts with at least `max(prebuffer, join_min_sec)` seconds of video, sent at once (`join_min_sec` defaults to 4). In the sandbox with `prebuffer=2` and 9 s keyframe intervals: 0 slow starts out of 12 (worst 0.84 s), against 2 of 12 (worst 4.77 s) before.

## v022 (2026-12-17)
**Fanout daemon open-1.1.1: faster, steadier zapping with fanout on**
- **Fix: with fanout on, a channel sometimes took 2–6 s to show a picture.** Measured live on STREAM VPS 1: the median first picture was about 3 s with fanout on, against 0.75 s with fanout off.
  - **Cause:** the daemon started each new viewer at the very newest keyframe. On channels with long keyframe intervals (TSN 7: one every 9 s), that keyframe has often only just arrived. The player then got a fraction of a second of video and had to wait for real-time data before showing a picture. Starts with under 2.5 s of video in hand took 2–5 s; with 3.6 s or more, 0.06 s.
  - **Now:** a new viewer starts at the newest keyframe that gives at least **4 s** of video at once (or the oldest one held). In tests with 9 s keyframe intervals, the worst of 10 starts was 0.40 s (before: 4.42 s).
  - The cost is that a viewer can start up to one keyframe interval further behind live (here up to about 13 s, similar to the legacy path's whole segments). Adjustable as `join_min_sec` in `bin/xc_fanout/config.json`; 0 gives the old behaviour.
- **Note:** switching fanout on or off makes the panel restart every channel on a server once, so each can connect to (or leave) the daemon.

## v021 (2026-12-17)
**Fanout daemon open-1.1.0** (only used when fanout is switched on; it is off on your servers today)
- **A daemon restart or crash no longer leaves channels off fanout.** Before, when the daemon restarted, each channel's ffmpeg lost its link to it for good. Every channel then quietly fell back to the old delivery path until the channel itself was restarted, and proxy streams were forgotten. Now:
  - The daemon keeps its list of channels in `bin/xc_fanout/state.json` and reloads it on start.
  - It **takes over the running ffmpeg without restarting it**, by reading the channel's on-disk HLS in real time (one segment behind live) until the next ffmpeg connects normally. In tests after a `kill -9`, the new daemon had live data in 0.015 s, and the same ffmpeg (same process ID) kept running.
  - Viewers connected at the moment of the crash still have to reconnect once. They are then served straight away.
- **Smaller buffers for channels nobody watches.** After `idle_buffer_grace_sec` (panel default 30 s) with no viewer, a channel keeps only `idle_buffer_ratio` (default 50%) of its buffers. The newest keyframe group always stays, so tuning in is still instant. In tests a 1.5 Mbit/s channel went from 16 MB to 7 MB. The panel already sent these two settings; the daemon now uses them.
- **Tighter memory:** the Go garbage collector runs at 50% (`gc_percent` in `config.json`). Every minute, more than 256 MB of unused heap is handed back to the system, so the RAM figure drops after channels go idle.

## v020 (2026-12-16)
**Fix**
- **Saving a server no longer drops its viewers.** Before, every Save on a server's settings stopped and restarted the whole service on that server: all its viewers were cut off for about a minute (seen on STREAM VPS 1 at 22:05 with 82 viewers). Now:
  - **The PHP services count changed:** full restart, as before. The PHP worker pools are rebuilt.
  - **Only ports changed:** a graceful nginx reload. Open connections carry on.
  - **Anything else** (Max Clients, name, Network Speed, …): nothing running is touched.

**New**
- **NET bar on every server card** of the dashboard: the server's output as a percentage of its Network Speed setting. It is green, then yellow above 50% and red above 75%, like the CPU bar. Keep each server's Network Speed accurate (for example 10000 for a 10 Gbit port): the panel also uses it to share viewers between servers.

## v019 (2026-12-16)
**New feature**
- **Convert to MAG** for lines, in both the reseller and the admin line lists. It is the reverse of the existing "Convert to Line" for MAG devices.
  - The panel asks for the box's MAC address. Dashes, no separators and lower case are all accepted, and the MAC is stored as `AA:BB:CC:DD:EE:FF`.
  - The line keeps its expiry, package, bouquets, owner and notes. It becomes a MAG line: 1 connection, outputs ts and m3u8. From then on it works only on that box, not in apps by username and password.
  - The conversion is refused for an invalid MAC, a MAC already in use, a line that is already a MAG or Enigma device, and a restreamer.
  - Resellers need the "create MAG" permission (plus "create line"); admins need "add MAG". The conversion is free of credits, like "Convert to Line", and the reseller's logs record it.
- This changelog.

## v018 (2026-12-16)
**Speed**
- Faster stream start. Every server's TCP initial window is raised from 10 to 32 packets on its default routes (IPv4 and IPv6), so a viewer's first data arrives in fewer round trips. Measured on a load balancer, it brought the first picture about 0.11 s forward.
  - The setting survives reboots and network renewals: the minute root job (`cron:root_signals`) puts it back. Code: `Core/Net/TcpInitialWindow.php`.
  - To turn it off on a server, write `0` to `/home/xc_vm/config/initcwnd`. A number from 4 to 128 there sets another value.

## v017 (2026-12-16)
**Speed**
- Two fewer database round trips per play request. These matter most on load balancers, which talk to MAIN's database over the network: the LB step was 0.225 s and is now 0.16 s, at 25 ms from MAIN.
  - A web request no longer sends `SET NAMES` / `SET SESSION`. MAIN's MariaDB now applies the 60 s idle cap itself (`init_connect`), and the minute cron keeps a marker file in step, so this heals itself.
  - A connection opened or used in the last 5 seconds is no longer pinged with `SELECT 1` before use.
- The installer sets `init_connect` on new installs.

## v016 (2026-12-16)
**Fixes**
- The dashboard bandwidth (input/output Mbps) showed 0 on every server. The bandwidth sampler `bin/network` was missing, because upstream downloads it prebuilt; it now runs the bundled `network.py`.
- Bulk server delete (tick servers, then Delete) skipped servers that were offline or never installed, and still reported success. It now deletes them.
- The LB package on MAIN can be rebuilt after a hotfix (`rebuild_lb_package.py`), so newly installed load balancers get the current version.

## v015 (2026-12-16)
**Fixes**
- Fanout daemon memory leak, fixed in open fanout daemon `open-1.0.3`. When a source's timestamps jumped backwards, an HLS segment was never closed and grew by about 2 GB an hour, until the server ran out of memory and all streams restarted.
  - Segments are now cut on timestamp jumps, with a hard size limit.
  - The daemon has a memory cap (a quarter of RAM) and trims its own buffers past 1.5 times that cap, instead of being killed.
- Hotfix archives contained folder entries owned by root. Unpacking them made `bin/install` and `bin/maxmind` root's, so the panel could not start load balancer installs. Archives now hold only files, each with the owner the panel expects.

## v014 (2026-12-15)
- **Watch Folder module 1.1.5** bundled, because it matches core 2.7.4: the per-file import log works again.
- The hotfix builder makes separate MAIN and load balancer archives. An LB only gets the files its build includes.

## v013 (2026-12-15)
- **Expiry reminders:** new `{days}` placeholder (days left until the line expires), alongside the date.

## v012 (2026-12-15)
**New feature**
- **Allowed Countries per line:** several countries per line, MAG or Enigma device. It is enforced at every country check (stream auth, RTMP, API, both player logins).

## v011 (2026-12-15)
- **Blocked ASNs / ISPs** list filled offline from the bundled open-data catalog (XC_VM_GeoLite 13.12.26, 83,980 ASNs). Existing ticks are kept.

## v010 (2026-12-15)
- **Watch Folder module** bundled and installed with the panel.
- The installer creates `modules_archives`, so module uploads work.

## v009 (2026-12-15)
**Branding**
- Shown as **XC_DM** (display text, logo, default server name). Internal names are unchanged.
- The credit line keeps the Vateron Media attribution (AGPL section 7b).
- No licence row or licence checks. The AGPL `LICENSE` file stays.

## v008 (2026-12-14)
**Fix**
- With fanout on, streams whose picture size the probe missed failed to start ("dimensions not set"). The probe now has a minimum of 10 MB / 10 s on that path.

## v007 (2026-12-14)
- Open fanout daemon 1.0.1: on-demand streams start cold correctly.

## v006 (2026-12-14)
- The open fanout daemon `xc_fanout` is allowed by the fanout gate, replacing Vateron's closed daemon.
- Admin sessions are kept for 60 minutes.

## v005 (2026-12-14)
- nginx pid files moved to `logs/`, because `bin/nginx` belongs to root.

## v004 (2026-12-14)
- The dashboard shows the fanout daemon as "not included (off)" instead of "down".

## v003 (2026-12-14)
- Admin forms work with the self-hosted core class loaded in front of them (fixed "An error occurred" when saving forms).

## v002 (2026-12-14): first self-hosted build
- An **open core class** replaces Vateron's closed licensed `xcvm_core` module (database connection, licence gate).
- **Offline mode:** no update checks, binaries download or panel-log upload. Binaries are bundled. Fonts and icons are local.
- **One-file installer** for Ubuntu 24.04.
- **Legacy load balancers:** install over SSH from the panel, database grant without FLUSH, grant check, and listen ports.
- The watchdog is kept alive, and the config file is owned by `xc_vm`.

---

### Server-side settings applied on the live servers (not code)
- **MAIN's MariaDB:** `init_connect` set (from v017). New installs get it automatically.
- **Fanout:** off, by choice. The streams use the classic path, which measured as fast or faster at current size.

### Known limits and recommendations
- Load balancers register every viewer in MAIN's database: 6 round trips per channel start. Put load balancers in the same datacenter as MAIN (ping 1–5 ms) for the fastest zapping.
- MAIN's MariaDB `max_connections` is 300. Raise it (about 2,000–3,000 on a large MAIN) before passing about 1,000 viewers.
- Servers' "Max Clients" defaults to 250 per load balancer. Raise it as you add customers.
