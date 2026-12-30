# XC_DM versions

Every released XC_DM version, newest first, with the exact code it was built from.
Click a commit to browse the code at that version, or download it with GitHub's **Code → Download ZIP** from that page.

- **Current:** v091 (installed on all servers since 2026-12-30). **v088 is a BIG CHANGE (connection limits): revert steps in CHANGELOG.md.**
- **Stable baseline:** v042, the fast-zapping, on-demand-safe reference ([docs/V042-BASELINE.md](docs/V042-BASELINE.md)).
- **Withdrawn (never installed):** v043, v044.
- Full details of each version: [CHANGELOG.md](CHANGELOG.md).

Each version ships as `xc_vm-selfhosted-vNNN.run` (fresh install), `…-hotfix-main/lb.tar.gz` (update a running server),
`xc_dm-fresh-install-vNNN.zip` (fresh install bundle, from v042, v052, v053, v054, v055, v056, v057, v060, v061, v062, v063, v064, v065, v066, v067, v068, v069, v070, v071, v072, v073, v074, v075, v076, v077, v078, v079, v080, v081, v082, v083, v084, v085, v086, v087, v088, v089, v090, v091 on) and `xc_vm-selfhosted-vNNN.zip` (build kit).

| Version | Date | Code | Summary |
|---|---|---|---|
| **v091** **(current)** | 2026-12-30 | [`cf583dea`](https://github.com/wepayit15/xc_dm/tree/cf583dea) | Choose a MAG/Enigma2 line username and password on add; WhatsApp/Telegram search; orders search. |
| **v090** | 2026-12-30 | [`76256070`](https://github.com/wepayit15/xc_dm/tree/76256070) | Card price and WhatsApp on the MAG and Enigma2 forms. |
| **v089** | 2026-12-30 | [`3118dd0c`](https://github.com/wepayit15/xc_dm/tree/3118dd0c) | Lines, MAG and Enigma2 lists keep the Username column on phones. |
| **v088** ⚠️ BIG CHANGE | 2026-12-30 | [`0c27f67c`](https://github.com/wepayit15/xc_dm/tree/0c27f67c) | A line and its paired MAG/Enigma2 devices share one connection limit (stream check and cluster admission). Revert steps in CHANGELOG.md. |
| **v087** | 2026-12-30 | [`0a6e94c0`](https://github.com/wepayit15/xc_dm/tree/0a6e94c0) | Also create an app line with a MAG or Enigma2 device, paired to it and paid once. |
| **v086** | 2026-12-30 | [`f41f1974`](https://github.com/wepayit15/xc_dm/tree/f41f1974) | Each line has its own card price (per month or per year, default 10/month); MAIN prices every renewal from the line. |
| **v085** | 2026-12-30 | [`852f3f42`](https://github.com/wepayit15/xc_dm/tree/852f3f42) | Card payments step 2: the node opens the Viva checkout, MAIN verifies every payment with Viva and refunds; Viva keys on the Payments page. |
| **v084** | 2026-12-30 | [`a60a4d57`](https://github.com/wepayit15/xc_dm/tree/a60a4d57) | Card payments step 1: payment node, MAIN's pay_* API, products, orders, Payments page (off until switched on). |
| **v083** | 2026-12-30 | [`3493b820`](https://github.com/wepayit15/xc_dm/tree/3493b820) | Hide found lines from guessers (switch); strong passwords with a weak-lines list (switch); admin login alerts. |
| **v082** | 2026-12-29 | [`f988a321`](https://github.com/wepayit15/xc_dm/tree/f988a321) | Reinstall a load balancer from the panel (allow-list lets an installing server in); install waits for the database; MAIN logs in with its own key. |
| **v081** | 2026-12-29 | [`717ec371`](https://github.com/wepayit15/xc_dm/tree/717ec371) | Resellers check whether an address is blocked and ask the admin to unblock it (Telegram); unblock_request alert. |
| **v080** | 2026-12-29 | [`25bf1895`](https://github.com/wepayit15/xc_dm/tree/25bf1895) | Live/VOD viewers on the dashboard; alert when catch-up is not recording. |
| **v079** | 2026-12-28 | [`ed687a52`](https://github.com/wepayit15/xc_dm/tree/ed687a52) | The movie, episode and series list dates show the day only. |
| **v078** | 2026-12-28 | [`539ed755`](https://github.com/wepayit15/xc_dm/tree/539ed755) | Added dates in Manage Movies, Episodes and Series (sortable), series "Last Updated"; the Odin sync keeps Odin's added dates. |
| **v077** | 2026-12-28 | [`1a55185a`](https://github.com/wepayit15/xc_dm/tree/1a55185a) | Resellers can change a MAG or Enigma device's line username and password, under the group's permissions and line checks. |
| **v076** | 2026-12-27 | [`78af8a1d`](https://github.com/wepayit15/xc_dm/tree/78af8a1d) | Cluster agent open-0.2.9: a re-keyed token is kept whatever its number, no token starts a re-key, the plain-HTTP fallback follows the policy; MAIN names NO_EPOCH refusals. |
| **v075** | 2026-12-26 | [`1f32665d`](https://github.com/wepayit15/xc_dm/tree/1f32665d) | MAG / Smart STB portal: live channels keep their full-list number in every category, favourites and search. |
| **v074** | 2026-12-26 | [`5ac422e6`](https://github.com/wepayit15/xc_dm/tree/5ac422e6) | Server page Online Streams sorts by every column (Clients by viewer count); catch-up minute files rotate only between source segments. |
| **v073** | 2026-12-25 | [`7e475776`](https://github.com/wepayit15/xc_dm/tree/7e475776) | Fanout open-1.2.2: clears old segments before supervised restarts; restarts encoders whose HLS playlist is frozen while data flows. |
| **v072** | 2026-12-24 | [`ff412b66`](https://github.com/wepayit15/xc_dm/tree/ff412b66) | Searchable category filter (Select2) on the admin list pages. |
| **v071** | 2026-12-23 | [`5ebf2f67`](https://github.com/wepayit15/xc_dm/tree/5ebf2f67) | Open agent 0.2.8: the 5-minute stream resync reads held records once per walk, so new and edited channels reach a node with ~183k VOD records again. |
| **v070** | 2026-12-23 | [`32a6aca3`](https://github.com/wepayit15/xc_dm/tree/32a6aca3) | LB package complete again (MAIN's FanoutClient) and ships the fanout supervisor switch; a reinstall keeps a node's off. |
| **v069** | 2026-12-23 | [`104de4c9`](https://github.com/wepayit15/xc_dm/tree/104de4c9) | MAG series list reads the requested page (next page no longer shows page 1). |
| **v068** | 2026-12-23 | [`4b46d899`](https://github.com/wepayit15/xc_dm/tree/4b46d899) | Reseller Countries box shows the chosen countries as tags (Select2 starts after the page loads). |
| **v067** | 2026-12-23 | [`44183730`](https://github.com/wepayit15/xc_dm/tree/44183730) | Resellers choose several countries (from the global Allowed Countries) for lines, MAGs and Enigmas. |
| **v066** | 2026-12-23 | [`0ff6fe0c`](https://github.com/wepayit15/xc_dm/tree/0ff6fe0c) | Sidebar brand mark (bolt + gradient name with shine) shown once, with the installed XC_DM version. |
| **v065** | 2026-12-23 | [`394e0802`](https://github.com/wepayit15/xc_dm/tree/394e0802) | MAG: the newest "Play channel" supersedes older pending ones; boxes check for events every 20-30 s. |
| **v064** | 2026-12-23 | [`b7735cea`](https://github.com/wepayit15/xc_dm/tree/b7735cea) | Fixes v063: the play_channel number lookup loads the categories itself; v063 left the event (and the box's queue behind it) undelivered. |
| **v063** | 2026-12-23 | [`07be4d49`](https://github.com/wepayit15/xc_dm/tree/07be4d49) | MAG "Play channel" event plays the chosen channel: the portal sends the device's channel number for the stream. |
| **v062** | 2026-12-23 | [`949047d7`](https://github.com/wepayit15/xc_dm/tree/949047d7) | MAG send event "Play channel" picks the channel by name (admin and reseller MAG lists). |
| **v061** | 2026-12-23 | [`2fc4078f`](https://github.com/wepayit15/xc_dm/tree/2fc4078f) | The monitor's start syncs a stream assigned to its server a moment ago (`StreamSource::startRow`): "Restart on edit" after moving a stream to another server now starts it there. Includes v060. |
| **v060** | 2026-12-23 | [`039d37dd`](https://github.com/wepayit15/xc_dm/tree/039d37dd) | Agent open-0.2.7 syncs streams on request (`streams_sync`); a single edit sends its start after the change is stamped. |
| **v059** | 2026-12-23 | [`4a0b3cb1`](https://github.com/wepayit15/xc_dm/tree/4a0b3cb1) | Fanout open-1.2.1 frees the buffers of an encoder-fed channel 60 s after its encoder stops, when nobody watches. |
| **v058** | 2026-12-23 | [`d64e6210`](https://github.com/wepayit15/xc_dm/tree/d64e6210) | Stream edits stop a stream on a server removed from it and start it where it became always-on. |
| **v057** | 2026-12-22 | [`f09bf62e`](https://github.com/wepayit15/xc_dm/tree/f09bf62e) | Temp cleanup keeps the ffmpeg capabilities cache: no rescan of every ffmpeg build (0.15–0.4 s) on the next stream start. |
| v056 | 2026-12-22 | [`e5d8ddc1`](https://github.com/wepayit15/xc_dm/tree/e5d8ddc1) | MAG portal applies the line's category template (categories hidden, renamed and ordered; items in hidden categories left out). |
| v055 | 2026-12-22 | [`b8c1e581`](https://github.com/wepayit15/xc_dm/tree/b8c1e581) | Reseller MAG save: optional device fields read with `?? null` (no more "Undefined array key" warnings). Panel only. |
| v054 | 2026-12-22 | [`fcd931d4`](https://github.com/wepayit15/xc_dm/tree/fcd931d4) | Faster on-demand starts: `console.php monitor` registers its command directly and runs without OPcache (~0.13 s per cold start). |
| v053 | 2026-12-22 | [`ed993798`](https://github.com/wepayit15/xc_dm/tree/ed993798) | Manage Streams "server offline" flag reads the live `server_online`; the servers cron writes `last_status` as 1/0 (a bool was dropped, so a server once offline stayed flagged). Panel display only. |
| v052 | 2026-12-21 | [`2a9748be`](https://github.com/wepayit15/xc_dm/tree/2a9748be56b8cb1c75a5128bf1c8f62fc22c7c17) | Fix to v046: a stream the watchdog gave up on is retried again, as in v042. Nothing here changes zapping, on-demand starts or working streams. |
| **v051** | 2026-12-21 | [`fff8a674`](https://github.com/wepayit15/xc_dm/tree/fff8a67410a3a1312a797af8e1c0e9dade2d61bc) | One MAG portal fix. Nothing here touches stream starts, zapping, on-demand or delivery. |
| **v050** | 2026-12-20 | [`3ec85afb`](https://github.com/wepayit15/xc_dm/tree/3ec85afb260d2734674c0371805bd2072ffc6035) | VOD metadata and subtitles from XC_VM 2.8.0. Off by default. Panel and VOD import only; nothing here touches stream starts, zapping, on-demand or deli… |
| **v049** | 2026-12-20 | [`82587f3d`](https://github.com/wepayit15/xc_dm/tree/82587f3dcfd5319db2175c230dac5064c8ae2027) | One fix, MAIN's once-a-minute status cron only. Nothing here touches stream starts, zapping, on-demand or delivery. |
| **v048** | 2026-12-20 | [`72049b30`](https://github.com/wepayit15/xc_dm/tree/72049b30e006680cb347c02da1de66a4750a71bb) | Reseller features from XC_VM 2.8.0, panel side only. Nothing here touches stream starts, zapping, on-demand or delivery. |
| **v047** | 2026-12-20 | [`56c3c1b7`](https://github.com/wepayit15/xc_dm/tree/56c3c1b742e3b9e64987211bd82bff0c11d22c00) | Low-risk features from XC_VM 2.8.0, panel side only. Nothing here touches stream starts, zapping, on-demand or delivery. |
| **v046** | 2026-12-20 | [`18ba5034`](https://github.com/wepayit15/xc_dm/tree/18ba50348cebd3ff65478f4b30567be26c0ed560) | Open, adopt-only encoder supervision in the fanout daemon (open-1.2.0). Off by default, switched on per node. |
| **v045** | 2026-12-20 | [`27c16971`](https://github.com/wepayit15/xc_dm/tree/27c16971e117cc21b627e1780e5258e0c95082d8) | Automatic Ubuntu updates no longer restart XC_DM. Updated libraries are picked up by a weekly restart in the quiet hour. |
| **v042** **(stable baseline)** | 2026-12-19 | [`7c7a7508`](https://github.com/wepayit15/xc_dm/tree/7c7a75083d7ebc6e0433884ec555ffad437bfd26) | On-demand starts reuse the cached source probe for 24 h (no ffprobe on each start). Marked stable 2026-12-20: fast zapping, on-demand safe. |
| **v041** | 2026-12-19 | [`eed7fedb`](https://github.com/wepayit15/xc_dm/tree/eed7fedbce7abdb9c0160b7b3ad063999eda9222) | On-demand TS starts no longer wait for the first HLS segment. |
| **v040** | 2026-12-19 | [`6ea7aa24`](https://github.com/wepayit15/xc_dm/tree/6ea7aa243b07d6a893ad8074f3a4ae2af8b4c533) | Fix: an HLS viewer who left kept its on-demand stream running. |
| **v039** | 2026-12-19 | [`f5b1d245`](https://github.com/wepayit15/xc_dm/tree/f5b1d2458192555342cfc6c07a332eaad193b26b) | Fix: the agent leaked one socket a second, filling RAM on the load balancers. |
| **v038** | 2026-12-18 | [`9dc195da`](https://github.com/wepayit15/xc_dm/tree/9dc195da46e21c31885aab0b99be8f628e948b61) | On-demand: keep v036's speed, take back its risky waits. |
| **v037** | 2026-12-18 | [`fa8a021a`](https://github.com/wepayit15/xc_dm/tree/fa8a021a97d41bde1e9c8b1e80880af2b1c92379) | A hung source connection no longer stalls an on-demand start for 11 s. |
| **v036** | 2026-12-18 | [`58f9dd9f`](https://github.com/wepayit15/xc_dm/tree/58f9dd9fa0545090b0537bdc3abde31a457df07b) | On-demand: faster starts, and "instant off" really instant. |
| **v035** | 2026-12-18 | [`06a18eab`](https://github.com/wepayit15/xc_dm/tree/06a18eab2caa51b675b5edf7864f6f9d78d4b4f3) | Switching the cluster off no longer breaks the load balancers. |
| **v034** | 2026-12-18 | [`5c3e9cc5`](https://github.com/wepayit15/xc_dm/tree/5c3e9cc5e2dfa1e8d4279b1c43415cbfad3f6d58) | A new load balancer joins the cluster by itself. |
| **v033** | 2026-12-17 | [`ee1e5015`](https://github.com/wepayit15/xc_dm/tree/ee1e5015248f23479a684f4b47a149572b727f82) | Provider Streams window: Import and Copy URL. |
| **v032** | 2026-12-17 | [`939ea30e`](https://github.com/wepayit15/xc_dm/tree/939ea30e8523d3b468e4296da79feb04b03ce33a) | Cluster fixes found on STREAM VPS DE in mode 2. |
| **v031** | 2026-12-17 | [`2a2d2ac1`](https://github.com/wepayit15/xc_dm/tree/2a2d2ac1da9fbd9da999c175e4c29c4219bb05e0) | Cluster stage 2, second part: the open agent `xc_agent` open-0.2.0 adds CONNECTIONS and DATAPLANE, the two flows mode 2 needs. |
| **v030** | 2026-12-17 | [`26b528f2`](https://github.com/wepayit15/xc_dm/tree/26b528f26bb87afe58e78f22e936d5ef0bf35a3e) | New (cluster stage 2, first part): the open cluster agent `xc_agent`. The cluster stays OFF; nothing changes for running servers until an LB is enroll… |
| **v029** | 2026-12-17 | [`6e7e5a3e`](https://github.com/wepayit15/xc_dm/tree/6e7e5a3efdeb57cf2ee0204c9b481dd09c086694) | New (cluster stage 1): the open cluster core. The cluster stays OFF; nothing changes for running servers. |
| **v028** | 2026-12-17 | [`80451bf8`](https://github.com/wepayit15/xc_dm/tree/80451bf8a03bab94ed2da8d522b3a6462a0e1b30) | Fix: search dropdowns were still empty when opened (v027 fixed typed searches only) |
| **v027** | 2026-12-17 | [`74c0dc13`](https://github.com/wepayit15/xc_dm/tree/74c0dc13ea2d16982397113cb31d1dd1fbfa2a90) | Fix: search dropdowns showed "No results found" |
| **v026** | 2026-12-17 | [`44df52ae`](https://github.com/wepayit15/xc_dm/tree/44df52ae1a1632ea9ec67246a8fae58e2a2c948a) | Fix: on-demand channels started slowly with fanout on |
| **v025** | 2026-12-17 | [`7e57317a`](https://github.com/wepayit15/xc_dm/tree/7e57317a12d0b49f51891e94ff00f72943195470) | Fanout daemon open-1.1.4: about 40% less RAM per watched channel |
| **v024** | 2026-12-17 | [`1431c189`](https://github.com/wepayit15/xc_dm/tree/1431c189e45ce358aaeea4ba59475613ff79c2f4) | New: see at a glance whether fanout is on, and who it serves |
| **v023** | 2026-12-17 | [`550a6b5d`](https://github.com/wepayit15/xc_dm/tree/550a6b5d8cde5a6c976bb5a1260dfc5aa7b36d9f) | Fanout daemon open-1.1.2: the real cause of the slow zapping with fanout on |
| **v022** | 2026-12-17 | [`dd466190`](https://github.com/wepayit15/xc_dm/tree/dd466190fc1f76b5463b444b073a1a8bd3de6637) | Fanout daemon open-1.1.1: faster, steadier zapping with fanout on |
| **v021** | 2026-12-17 | [`303c4afd`](https://github.com/wepayit15/xc_dm/tree/303c4afd68a8eb6ed4678e6b54f15cbb61f5022d) | Fanout daemon open-1.1.0 (only used when fanout is switched on; it is off on your servers today) |
| **v020** | 2026-12-16 | [`f7f2c011`](https://github.com/wepayit15/xc_dm/tree/f7f2c011ac4e12be268d4f5a3b3c3c0b98b1624c) | Fix |
| **v019** | 2026-12-16 | [`1464b9a7`](https://github.com/wepayit15/xc_dm/tree/1464b9a798a548f22befcf70648b24c19aa33296) | New feature |
| **v018** | 2026-12-16 | [`154331f9`](https://github.com/wepayit15/xc_dm/tree/154331f9151f79cd8cdf166e1813a704cdb58796) | Speed |
| **v017** | 2026-12-16 | [`22004c8b`](https://github.com/wepayit15/xc_dm/tree/22004c8b7161d7ca200b9882bc714e10b7cac579) | Speed |
| **v016** | 2026-12-16 | [`0a1c1592`](https://github.com/wepayit15/xc_dm/tree/0a1c15926edf3920138e4cc0ba31047467dc0006) | Fixes |
| **v015** | 2026-12-16 | [`ac2f1fe4`](https://github.com/wepayit15/xc_dm/tree/ac2f1fe4d4a5068819c2cf2843231677d586a6a2) | Fixes |
| **v014** | 2026-12-15 | [`ef562720`](https://github.com/wepayit15/xc_dm/tree/ef562720be7971b913e3f44389e7db7f83c7f7c9) | - Watch Folder module 1.1.5 bundled, because it matches core 2.7.4: the per-file import log works again. |
| **v013** | 2026-12-15 | [`3a244cd0`](https://github.com/wepayit15/xc_dm/tree/3a244cd0507757ef1df4595340d637cf3e908a17) | - Expiry reminders: new `{days}` placeholder (days left until the line expires), alongside the date. |
| **v012** | 2026-12-15 | [`8e8b9d83`](https://github.com/wepayit15/xc_dm/tree/8e8b9d830e3c16784071e74dc5d34cb5113ae99f) | New feature |
| **v011** | 2026-12-15 | [`fdc0bf6a`](https://github.com/wepayit15/xc_dm/tree/fdc0bf6ab13555e71635d4733d75c4aead24a48f) | - Blocked ASNs / ISPs list filled offline from the bundled open-data catalog (XC_VM_GeoLite 13.12.26, 83,980 ASNs). Existing ticks are kept. |
| **v010** | 2026-12-15 | [`9ff2b7e1`](https://github.com/wepayit15/xc_dm/tree/9ff2b7e1539ab66f8e4671673f98b0014f760376) | - Watch Folder module bundled and installed with the panel. |
| **v009** | 2026-12-15 | [`cff81dd2`](https://github.com/wepayit15/xc_dm/tree/cff81dd2a23b80471c5c9c96a5a3251c1d717b66) | Branding |
| **v008** | 2026-12-14 | [`cc55ea3e`](https://github.com/wepayit15/xc_dm/tree/cc55ea3e875aa934c038ef9f633f67822ed183a3) | Fix |
| **v007** | 2026-12-14 | [`9c5c71ec`](https://github.com/wepayit15/xc_dm/tree/9c5c71eca2be6eefc73b225364c9048ebd1fe5a4) | - Open fanout daemon 1.0.1: on-demand streams start cold correctly. |
| **v006** | 2026-12-14 | [`9cab76f3`](https://github.com/wepayit15/xc_dm/tree/9cab76f3e552b4b2dd87c4452019d7eef2606c02) | - The open fanout daemon `xc_fanout` is allowed by the fanout gate, replacing Vateron's closed daemon. |
| **v005** | 2026-12-14 | [`66f1f0f4`](https://github.com/wepayit15/xc_dm/tree/66f1f0f46fa5b625b634234c696d0cefdea10102) | - nginx pid files moved to `logs/`, because `bin/nginx` belongs to root. |
| **v004** | 2026-12-14 | [`13708f22`](https://github.com/wepayit15/xc_dm/tree/13708f22524c807f7a6681004e0b1215de0ae7f5) | - The dashboard shows the fanout daemon as "not included (off)" instead of "down". |
| **v003** | 2026-12-14 | [`fad39753`](https://github.com/wepayit15/xc_dm/tree/fad39753da454889e87efad3092ee91678246971) | - Admin forms work with the self-hosted core class loaded in front of them (fixed "An error occurred" when saving forms). |
| **v002** | 2026-12-14 | [`b77a7e5d`](https://github.com/wepayit15/xc_dm/tree/b77a7e5dd8a843ba3e3ce68c0ea4fb187ae76acf) | - An open core class replaces Vateron's closed licensed `xcvm_core` module (database connection, licence gate). |
