# XC_DM operations tools (MAIN)

Tools that run on the operator's servers but are not part of the panel package.
Credentials never go in the repo: `config.json` lives on MAIN only (`/root/vod-sync/config.json`, mode 600); `config.example.json` shows its shape.

## Daily Odin sync — `odin_sync.php`

Keeps three things the same as Odin's lines, every day at **17:00 Europe/Malta**:

| Section | Odin line (config) | New on Odin | Gone from Odin |
|---|---|---|---|
| Movies | `movies` | added (category by group name, created if missing), direct-proxy on `server_id`, bouquet MOVIES / ADULT MOVIES | deleted |
| Series | `series` (+ `player_api get_series` for details) | episodes added; a new series is created with Odin's cover, plot, cast, rating; bouquet SERIES | episodes deleted; a series left with none is deleted |
| Live | `live`, only the listed `groups` | added on-demand on `server_id`, same bouquets as the category's other channels | stopped, then deleted |

- Matching: movies and episodes by `streams.import_source_hash` = md5 of the source URL; live channels by name inside the category. Channels it keeps are never changed.
- Safety: a section whose list is empty, or whose deletes would exceed `max_delete_ratio` (10%), adds but deletes nothing that day.
- Movies and series play **direct-proxy**: the server fetches from Odin and relays (range requests work); viewers never see Odin's address. Each viewer uses one connection on the Odin line.
- Run by hand on MAIN: `/home/xc_vm/bin/php/bin/php /root/vod-sync/odin_sync.php` (dry run), `--apply`, `--only=movies|series|live`.
- Log: one summary line per run in `/root/vod-sync/sync.log`.
- Install: copy `odin_sync.php` and a filled `config.json` to `/root/vod-sync/` (700/600), `xcdm-odin-sync.service` + `.timer` to `/etc/systemd/system/`, then `systemctl daemon-reload && systemctl enable --now xcdm-odin-sync.timer`.

## Imports — `import_movies.php`, `import_series.php`

Import movies or series from an Odin playlist as direct-proxy VOD on one server. `import_series.php` takes the series details and season/episode numbers from read-only JSONL exports of Odin's `series` and `series_episodes` tables. Both dry-run unless `--apply`; already-imported items are skipped (same `import_source_hash`).

## Cleanup check — `cleancheck.sh`

Read-only check run on each server by the 3-hourly monitoring: `ssh root@HOST 'bash -s' < cleancheck.sh`. Reports ffmpeg running twice for a stream, ffmpeg neither fanout-supervised nor under a PHP monitor, stream files without a process, stale stream files, PHP CLI over an hour, zombies, tmpfs and tmp use, RAM and load. Prints stream ids and counts only, never source URLs or credentials.

## TMDB fill — `tmdb_fill.php`, `tmdb-fill.conf`

Fills the TMDB information the Odin sync leaves empty, with the panel's own TMDB client and match threshold (`percentage_match`), on MAIN.
- Movies with no `tmdb_id`: plot, cast, director, genre, country, runtime, rating, backdrop and trailer. The movie's name, logo and an existing poster are kept.
- Series missing a TMDB id, plot or trailer: only empty fields are filled; title and cover are kept (the sync matches series by title + category).
- An `IT - ` tag is dropped before searching; such titles are searched and described in Italian first, then in English.
- A second check rejects a match whose title is not close to ours or lacks a number our title has (sequels), so "Terminator 2" never takes the first film's data.
- Rows with no match are listed in `nomatch-movies.txt` / `nomatch-series.txt` and skipped on later runs; matched rows carry a `tmdb_id` and are not selected again, so a run can be stopped and resumed.
- Run by hand: `/home/xc_vm/bin/php/bin/php /root/tmdb-fill/tmdb_fill.php` (dry run), `--apply`, `--only=movies|series`, `--limit=N`, `--from=ID`. Log: `/root/tmdb-fill/fill.log`.
- Install: copy `tmdb_fill.php` to `/root/tmdb-fill/` and `tmdb-fill.conf` to `/etc/systemd/system/xcdm-odin-sync.service.d/`, then `systemctl daemon-reload`: the fill then runs after each daily sync.

## MAIN helpers — `xcdm_rpc.php`, `xcdm_bump.php`, `xcdm_push.php`, `xcdm_setting.php`, `rebuild_lb_package.py`

Kept in `/root` on MAIN, run with `/home/xc_vm/bin/php/bin/php` (or `python3`):
- `xcdm_rpc.php start|stop <stream_id> <server_id>`: start or stop a stream on a node through the signed cluster transport, as the panel does.
- `xcdm_bump.php <stream_ids>`: mark streams changed so the node replicas pick up their new rows.
- `xcdm_push.php <server_ids>`: push the replica to nodes now.
- `xcdm_setting.php <key> <value>`: set one `settings` column the way a panel save does (row, settings cache, replica ETag bump).
- `rebuild_lb_package.py`: rebuild `bin/install/loadbalancer.tar.gz` from MAIN's current tree, as the installer does; run after each hotfix so new load balancers get the same version.

## Load balancer tools — `segclean.sh`, `ramwatch.sh`

Kept in `/root` on each load balancer:
- `segclean.sh`: lists segment files older than 15 minutes that their channel's current playlist no longer lists (dry run); `segclean.sh apply` deletes them.
- `ramwatch.sh`: read-only RAM recorder, one line every 5 minutes to `/root/ramwatch.log` (start with `nohup /root/ramwatch.sh &`).

## Daily sync retries

When Odin answers a playlist with nothing of the kind asked (no movie in the movie list, no series or live item in theirs), or does not answer, `odin_sync.php` fetches it again after `retry_minutes` (default 10), up to `retries` more times (default 3), both optional keys of `config.json`. Odin under its evening load answered the 17:00 movie list of 2026-12-28 without a movie; the list an hour later was whole. After the last try the section is left unchanged as before (no deletes from an empty list).

## Odin's added dates

`odin_sync.php` gives each new movie and episode the date Odin added it, not the sync time: one `get_vod_info` per new movie, one `get_series_info` per series that has new episodes, matched by the Odin ID at the end of the play URL. With more than `added_lookups` (default 300, optional key of `config.json`) to look up, or when Odin does not answer, the sync time is kept. A series' "last updated" is its newest episode's date.

`odin_added.php FILE.tsv [--apply]` sets the dates of everything already here once, from a read-only export of Odin's `streams` (`SELECT type, id, added FROM streams WHERE type IN (2,5)`, tab-separated). Without `--apply` it only reports how many it would change.
