# XC_DM operations tools (MAIN)

Tools that run on the operator's servers but are not part of the panel package.
Credentials never go in the repo: `config.json` lives on MAIN only (`/root/vod-sync/config.json`, mode 600); `config.example.json` shows its shape.

## Daily Odin sync — `odin_sync.php` (since 23 Dec 2026)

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

## One-time imports — `import_movies.php`, `import_series.php`

The 23 Dec 2026 imports (24,844 movies; 4,695 series with 157,995 episodes) from Odin playlists, direct-proxy on server 9. `import_series.php` takes Odin's series details and season/episode numbers from read-only JSONL exports of Odin's `series` and `series_episodes` tables. Both dry-run unless `--apply`; already-imported items are skipped (same `import_source_hash`). The daily sync took over from them.

## Cleanup check — `cleancheck.sh`

Read-only check run on each server by the 3-hourly monitoring: `ssh root@HOST 'bash -s' < cleancheck.sh`. Reports ffmpeg running twice for a stream, ffmpeg neither fanout-supervised nor under a PHP monitor, stream files without a process, stale stream files, PHP CLI over an hour, zombies, tmpfs and tmp use, RAM and load. Prints stream ids and counts only, never source URLs or credentials.
