// xc_fanout (open) — a live-delivery daemon for the XC_VM self-hosted build.
//
// Written from the interface XC_VM 2.7.4's PHP uses (Streaming/Fanout/
// FanoutClient.php, the nginx X-Accel locations, bin/xc_fanout/run.sh); it is
// not Vateron's binary. One feed per stream in (pulled from the source or
// pushed by the stream's ffmpeg), many viewers out: a shared live MPEG-TS tail
// with a clean keyframe join, and in-RAM HLS (optionally AES-128).
//
// License: AGPL-3.0, like XC_VM.
package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"runtime"
	"runtime/debug"
	"sort"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"
)

const version = "open-1.2.2"

// Config mirrors the keys FanoutConfig::sync() writes to bin/xc_fanout/config.json.
type Config struct {
	PrebufferMaxSec     int     `json:"prebuffer_max_sec"`
	HlsTargetSec        int     `json:"hls_target_sec"`
	HlsWindow           int     `json:"hls_window"`
	GraceSec            int     `json:"grace_sec"`
	WriteTimeoutSec     int     `json:"write_timeout_sec"`
	ChunkBytes          int     `json:"chunk_bytes"`
	MaxGopBytes         int     `json:"max_gop_bytes"`
	SourceInsecure      bool    `json:"source_insecure"`
	DefaultPrebufferSec int     `json:"default_prebuffer_sec"`
	DebugCats           string  `json:"debug_cats"`
	IdleBufferRatio     float64 `json:"idle_buffer_ratio"`
	// IdleBufferGraceSec: seconds without a viewer before a stream's buffers
	// shrink to IdleBufferRatio of their size (0 = never shrink).
	IdleBufferGraceSec int `json:"idle_buffer_grace_sec"`
	// GCPercent: Go's GOGC (collect when the heap grows by this %). Lower keeps
	// the heap tighter for a little more CPU. 0 = 50.
	GCPercent int `json:"gc_percent"`
	// JoinMinSec: a viewer with no prebuffer asked starts at the newest keyframe
	// that leaves at least this many seconds of video to send at once (0 = the
	// newest keyframe, as before 1.1.1).
	JoinMinSec float64 `json:"join_min_sec"`
	// HlsIdleSec / HlsIdleKeep: a channel no HLS player asked for in HlsIdleSec
	// seconds keeps only HlsIdleKeep HLS segments (0 s = always the full window).
	HlsIdleSec  int `json:"hls_idle_sec"`
	HlsIdleKeep int `json:"hls_idle_keep"`
	// MemLimitMB caps the daemon's memory (0 = a quarter of the machine's RAM).
	// Go collects harder near it, and past 1.5x the guard drops buffers instead
	// of letting the kernel's OOM killer take the whole service down.
	MemLimitMB int `json:"mem_limit_mb"`
	// SuperviseStallSec: a supervised stream with no data for this long is
	// restarted (0 = 20 s). See supervise.go.
	SuperviseStallSec int `json:"supervise_stall_sec"`
	// SuperviseHlsStallSec: a supervised encoder whose HLS playlist has not
	// changed for this long while its data still reaches the daemon is
	// restarted (0 = 120 s, -1 = off). See supervise.go hlsFrozen.
	SuperviseHlsStallSec int `json:"supervise_hls_stall_sec"`
}

func defaults() Config {
	return Config{PrebufferMaxSec: 12, HlsTargetSec: 6, HlsWindow: 6, GraceSec: 10, WriteTimeoutSec: 15, ChunkBytes: 12032, MaxGopBytes: 10528000, SourceInsecure: true, IdleBufferRatio: 0.5, IdleBufferGraceSec: 30, GCPercent: 50, JoinMinSec: 4, HlsIdleSec: 120, HlsIdleKeep: 3}
}

func clamp(v, lo, hi int) int {
	if v < lo {
		return lo
	}
	if v > hi {
		return hi
	}
	return v
}

func (c Config) sane() Config {
	d := defaults()
	if c.HlsTargetSec <= 0 {
		c.HlsTargetSec = d.HlsTargetSec
	}
	if c.HlsWindow <= 0 {
		c.HlsWindow = d.HlsWindow
	}
	if c.PrebufferMaxSec <= 0 {
		c.PrebufferMaxSec = maxInt(2*c.HlsTargetSec, c.HlsWindow*c.HlsTargetSec)
	}
	if c.GraceSec <= 0 {
		c.GraceSec = d.GraceSec
	}
	if c.WriteTimeoutSec <= 0 {
		c.WriteTimeoutSec = d.WriteTimeoutSec
	}
	if c.MaxGopBytes <= 0 {
		c.MaxGopBytes = d.MaxGopBytes
	}
	if c.IdleBufferRatio <= 0 {
		c.IdleBufferRatio = d.IdleBufferRatio
	}
	if c.IdleBufferRatio < 0.1 {
		c.IdleBufferRatio = 0.1
	}
	if c.IdleBufferRatio > 1 {
		c.IdleBufferRatio = 1
	}
	c.IdleBufferGraceSec = clamp(c.IdleBufferGraceSec, 0, 3600)
	if c.GCPercent <= 0 {
		c.GCPercent = d.GCPercent
	}
	c.GCPercent = clamp(c.GCPercent, 10, 400)
	if c.JoinMinSec < 0 {
		c.JoinMinSec = 0
	}
	if c.JoinMinSec > 30 {
		c.JoinMinSec = 30
	}
	c.HlsIdleSec = clamp(c.HlsIdleSec, 0, 3600)
	if c.HlsIdleKeep <= 0 {
		c.HlsIdleKeep = d.HlsIdleKeep
	}
	c.HlsIdleKeep = clamp(c.HlsIdleKeep, 2, 20)
	c.HlsTargetSec = clamp(c.HlsTargetSec, 1, 30)
	c.HlsWindow = clamp(c.HlsWindow, 1, 20)
	c.PrebufferMaxSec = clamp(maxInt(c.PrebufferMaxSec, c.HlsWindow*c.HlsTargetSec+c.HlsTargetSec), 2, 180)
	c.ChunkBytes = clamp(c.ChunkBytes/tsPacket*tsPacket, tsPacket*8, 4194304)
	return c
}

var debugCats atomic.Value

func debugOn(cat string) bool {
	v, _ := debugCats.Load().(string)
	if v == "" {
		return cat == "stream" || cat == "ingest" || cat == "boot" || cat == "sup"
	}
	return v == "all" || strings.Contains(","+v+",", ","+cat+",")
}

type Daemon struct {
	mu       sync.Mutex
	streams  map[int]*Stream
	ingests  map[int]*ingestListener
	conf     atomic.Value
	confPath string
	confMod  time.Time
	ffmpeg   string
	sockDir  string

	statePath  string // registrations kept across a restart (adopt.go)
	stateMu    sync.Mutex
	streamsDir string // the panel's STREAMS_PATH: where encoders write their HLS

	// Adopt-only supervision (supervise.go).
	monMu         sync.Mutex
	monitors      map[int]*monitor
	monitorsPath  string
	superviseFlag string
}

func (d *Daemon) cfg() Config { return d.conf.Load().(Config) }

func (d *Daemon) loadConfig() {
	st, err := os.Stat(d.confPath)
	if err != nil || st.ModTime().Equal(d.confMod) {
		if d.conf.Load() == nil {
			d.conf.Store(defaults().sane())
			applyMemLimit(defaults().sane())
		}
		return
	}
	c := defaults()
	if b, err := os.ReadFile(d.confPath); err == nil {
		_ = json.Unmarshal(b, &c)
	}
	d.confMod = st.ModTime()
	c = c.sane()
	d.conf.Store(c)
	applyMemLimit(c)
	debugCats.Store(c.DebugCats)
	logf("boot", "config: %+v", c)
}

func (d *Daemon) get(id int, create bool) *Stream {
	d.mu.Lock()
	defer d.mu.Unlock()
	s := d.streams[id]
	if s == nil && create {
		s = newStream(d, id)
		d.streams[id] = s
	}
	return s
}

func (d *Daemon) setIngest(id int, il *ingestListener) {
	d.mu.Lock()
	if old := d.ingests[id]; old != nil && old != il {
		old.close()
	}
	d.ingests[id] = il
	d.mu.Unlock()
}

func (d *Daemon) remove(id int) bool {
	d.mu.Lock()
	s := d.streams[id]
	delete(d.streams, id)
	il := d.ingests[id]
	delete(d.ingests, id)
	d.mu.Unlock()
	if il != nil {
		il.close()
	}
	if s == nil {
		return false
	}
	s.stopPuller()
	s.mu.Lock()
	s.stopAdoptLocked()
	vs := make([]*viewer, 0, len(s.viewers))
	for _, v := range s.viewers {
		vs = append(vs, v)
	}
	if s.ingConn != nil {
		s.ingConn.Close()
	}
	s.mu.Unlock()
	for _, v := range vs {
		v.kick()
	}
	logf("stream", "stream %d: removed", id)
	return true
}

func (d *Daemon) all() []*Stream {
	d.mu.Lock()
	defer d.mu.Unlock()
	out := make([]*Stream, 0, len(d.streams))
	for _, s := range d.streams {
		out = append(out, s)
	}
	return out
}

// deadFeedAfter: an encoder-fed (ingest) stream whose producer has sent nothing
// for this long, with nobody watching, has stopped: its buffers are freed.
const deadFeedAfter = 60 * time.Second

// reaper stops idle pullers and frees their buffers.
func (d *Daemon) reaper() {
	for range time.Tick(time.Second) {
		d.loadConfig()
		d.reapOnce(time.Now(), d.cfg())
	}
}

// freeDeadFeedLocked drops the buffers of an ingest stream whose encoder
// stopped (XC_DM v059). Before, only pulled streams were freed when idle
// (`!s.ingest` below): a channel stopped on a node, or moved to another
// one, kept its whole ring (up to ~80 MB at 60 s FHD) until the daemon
// restarted (23 Dec: 22 such channels held 901 MB on DE). Nothing is served
// from it anyway (hasDataLocked is false once its data is this old); the
// registration and the ingest socket stay, so a restarted encoder feeds it
// again from an empty ring, as after a fresh register. Caller holds s.mu.
func (s *Stream) freeDeadFeedLocked(now time.Time) bool {
	if !s.ingest || len(s.viewers) != 0 || s.lastData.IsZero() || now.Sub(s.lastData) <= deadFeedAfter {
		return false
	}
	if len(s.chunks) == 0 && len(s.segs) == 0 && s.cur == nil && len(s.segBuf) == 0 {
		return false
	}
	s.chunks, s.cur, s.segs, s.segBuf = nil, nil, nil, nil
	return true
}

func (d *Daemon) reapOnce(now time.Time, cfg Config) {
	grace := time.Duration(cfg.GraceSec) * time.Second
	idleGrace := time.Duration(cfg.IdleBufferGraceSec) * time.Second
	for _, s := range d.all() {
		s.mu.Lock()
		if s.freeDeadFeedLocked(now) {
			logf("reaper", "stream %d: encoder gone for %ds and nobody watching, buffers freed", s.id, int(deadFeedAfter/time.Second))
		}
		idle := !s.ingest && s.running && len(s.viewers) == 0 && now.Sub(s.lastActive) > grace
		// A fed stream nobody watches keeps smaller buffers (idle_buffer_*).
		small := cfg.IdleBufferGraceSec > 0 && len(s.viewers) == 0 && now.Sub(s.lastActive) > idleGrace
		if small != s.idle {
			s.idle = small
			if small {
				s.trimRing(now, cfg)
				if keep := s.hlsKeep(cfg); len(s.segs) > keep {
					s.segs = append([]*segment(nil), s.segs[len(s.segs)-keep:]...)
				}
				logf("buffer", "stream %d: no viewers for %ds, buffers reduced to %.0f%%", s.id, cfg.IdleBufferGraceSec, cfg.IdleBufferRatio*100)
			} else {
				logf("buffer", "stream %d: watched again, full buffers", s.id)
			}
		}
		s.mu.Unlock()
		if idle {
			logf("reaper", "stream %d: idle, stopping puller", s.id)
			s.stopPuller()
			s.mu.Lock()
			s.chunks, s.cur, s.segs, s.segBuf, s.lastData = nil, nil, nil, nil, time.Time{}
			s.mu.Unlock()
		}
	}
}

func itoa(i int) string { return strconv.Itoa(i) }

func idFrom(p, prefix string) (int, string, bool) {
	rest := strings.TrimPrefix(p, prefix)
	part := rest
	tail := ""
	if i := strings.IndexByte(rest, '/'); i >= 0 {
		part, tail = rest[:i], rest[i+1:]
	}
	id, err := strconv.Atoi(part)
	return id, tail, err == nil && id > 0
}

func writeJSON(w http.ResponseWriter, code int, v any) {
	b, _ := json.Marshal(v)
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	w.Write(b)
}

// ── client surface (nginx → daemon) ─────────────────────────────────────

func (d *Daemon) client(w http.ResponseWriter, r *http.Request) {
	switch {
	case strings.HasPrefix(r.URL.Path, "/live/"):
		d.serveLive(w, r)
	case strings.HasPrefix(r.URL.Path, "/hls/"):
		d.serveHLS(w, r)
	default:
		http.NotFound(w, r)
	}
}

func (d *Daemon) serveLive(w http.ResponseWriter, r *http.Request) {
	id, _, ok := idFrom(r.URL.Path, "/live/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	s := d.get(id, false)
	if s == nil {
		http.NotFound(w, r)
		return
	}
	uuid := r.URL.Query().Get("c")
	if uuid == "" {
		uuid = fmt.Sprintf("anon-%d", time.Now().UnixNano())
	}
	pre := d.cfg().DefaultPrebufferSec
	if v, err := strconv.Atoi(r.URL.Query().Get("prebuffer")); err == nil && v > 0 {
		pre = v
	}
	if pre > d.cfg().PrebufferMaxSec {
		pre = d.cfg().PrebufferMaxSec
	}
	s.ensureRunning()

	// wait for a join point (a cold pull stream needs its first keyframe)
	deadline := time.Now().Add(startingWindow + 5*time.Second)
	var start int64
	for {
		s.mu.Lock()
		seq, found := s.joinPoint(pre)
		wake := s.wake
		pat, pmt := append([]byte(nil), s.ts.pat...), append([]byte(nil), s.ts.pmt...)
		s.mu.Unlock()
		if found {
			start = seq
			w.Header().Set("Content-Type", "video/mp2t")
			w.Header().Set("Cache-Control", "no-store")
			w.WriteHeader(200)
			if len(pat) == tsPacket {
				w.Write(pat)
			}
			if len(pmt) == tsPacket {
				w.Write(pmt)
			}
			break
		}
		if time.Now().After(deadline) {
			http.Error(w, "no data", http.StatusServiceUnavailable)
			return
		}
		select {
		case <-wake:
		case <-time.After(time.Second):
		case <-r.Context().Done():
			return
		}
	}

	v := &viewer{uuid: uuid, stream: s, start: time.Now(), drop: make(chan struct{})}
	d.trackViewer(v)
	s.addViewer(v)
	defer func() {
		s.removeViewer(v)
		d.untrackViewer(v)
	}()
	rc := http.NewResponseController(w)
	wt := time.Duration(d.cfg().WriteTimeoutSec) * time.Second
	next := start
	idle := time.Now()
	for {
		chunks, first, wake := s.chunksFrom(next)
		if first >= 0 && next < first {
			logf("viewer", "stream %d: viewer %s fell behind the ring, dropped", id, uuid)
			return
		}
		for _, c := range chunks {
			rc.SetWriteDeadline(time.Now().Add(wt))
			if _, err := w.Write(c.data); err != nil {
				return
			}
			atomic.AddInt64(&v.bytes, int64(len(c.data)))
			next = c.seq + 1
		}
		if len(chunks) > 0 {
			rc.Flush()
			idle = time.Now()
		} else if time.Since(idle) > 30*time.Second {
			return // the feed is gone
		}
		select {
		case <-wake:
		case <-time.After(time.Second):
		case <-v.drop:
			return
		case <-r.Context().Done():
			return
		}
	}
}

func (d *Daemon) serveHLS(w http.ResponseWriter, r *http.Request) {
	id, tail, ok := idFrom(r.URL.Path, "/hls/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	s := d.get(id, false)
	if s == nil {
		http.NotFound(w, r)
		return
	}
	s.ensureRunning()
	if tail == "index.m3u8" {
		var pl string
		var have bool
		// A cold stream: wait for its first segment, within the panel's 2 s timeout.
		for i := 0; i < 18; i++ {
			if pl, have = s.playlist(); have {
				break
			}
			time.Sleep(100 * time.Millisecond)
		}
		if !have {
			http.NotFound(w, r)
			return
		}
		w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
		w.Header().Set("Cache-Control", "no-store")
		w.Write([]byte(pl))
		return
	}
	seq, err := strconv.ParseInt(strings.TrimSuffix(tail, ".ts"), 10, 64)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	data := s.segment(seq)
	if data == nil {
		http.NotFound(w, r)
		return
	}
	w.Header().Set("Content-Type", "video/mp2t")
	w.Header().Set("Content-Length", strconv.Itoa(len(data)))
	w.Write(data)
}

// ── viewer registry (for /connections, /rates, DELETE /connections) ──────

var viewers sync.Map // uuid -> *viewer

func (d *Daemon) trackViewer(v *viewer) {
	if old, ok := viewers.Load(v.uuid); ok {
		old.(*viewer).kick() // the same uuid reconnecting replaces its old connection
	}
	viewers.Store(v.uuid, v)
}

func (d *Daemon) untrackViewer(v *viewer) {
	viewers.CompareAndDelete(v.uuid, v)
}

// ── control surface (PHP only) ──────────────────────────────────────────

func (d *Daemon) control(w http.ResponseWriter, r *http.Request) {
	p := r.URL.Path
	switch {
	case p == "/connections" && r.Method == "GET":
		list := []string{}
		viewers.Range(func(k, _ any) bool { list = append(list, k.(string)); return true })
		sort.Strings(list)
		writeJSON(w, 200, list)
	case strings.HasPrefix(p, "/connections/") && r.Method == "DELETE":
		uuid := strings.TrimPrefix(p, "/connections/")
		if v, ok := viewers.Load(uuid); ok {
			v.(*viewer).kick()
			w.WriteHeader(204)
			return
		}
		http.NotFound(w, r)
	case p == "/rates" && r.Method == "GET":
		out := map[string]int64{}
		viewers.Range(func(k, val any) bool {
			v := val.(*viewer)
			sec := time.Since(v.start).Seconds()
			if sec < 1 {
				sec = 1
			}
			out[k.(string)] = int64(float64(atomic.LoadInt64(&v.bytes)) / 1024 / sec)
			return true
		})
		writeJSON(w, 200, out)
	case p == "/memory" && r.Method == "GET":
		d.memory(w)
	case p == "/streams" && r.Method == "GET":
		// Every registered stream in one answer, for the panel's per-minute
		// streams cron (one request per node instead of one per channel):
		// fed = the daemon has live data for it, viewers = its TS viewers.
		out := map[string]map[string]any{}
		for _, s := range d.all() {
			s.mu.Lock()
			out[itoa(s.id)] = map[string]any{"fed": s.hasDataLocked() && len(s.chunks) > 0, "viewers": len(s.viewers)}
			s.mu.Unlock()
		}
		writeJSON(w, 200, out)
	case p == "/streams" && r.Method == "DELETE":
		n := 0
		for _, s := range d.all() {
			if d.remove(s.id) {
				n++
			}
		}
		d.saveState()
		writeJSON(w, 200, map[string]int{"unregistered": n})
	case strings.HasPrefix(p, "/streams/"):
		d.ctlStream(w, r)
	case strings.HasPrefix(p, "/ingest/") && r.Method == "PUT":
		d.ctlIngest(w, r)
	case strings.HasPrefix(p, "/probe/") && r.Method == "POST":
		d.ctlProbe(w, r)
	case p == "/monitors/state" && r.Method == "GET":
		// Adopt-only supervision when the node's switch file is present
		// (supervise.go); no other optional feature (files, remux) is offered.
		writeJSON(w, 200, d.monitorStates())
	case strings.HasPrefix(p, "/monitor/"):
		d.ctlMonitor(w, r)
	case strings.HasPrefix(p, "/signal/"):
		http.Error(w, "not implemented", http.StatusNotImplemented)
	case p == "/version":
		writeJSON(w, 200, map[string]string{"version": version})
	default:
		http.NotFound(w, r)
	}
}

func (d *Daemon) ctlStream(w http.ResponseWriter, r *http.Request) {
	id, _, ok := idFrom(r.URL.Path, "/streams/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	switch r.Method {
	case "PUT":
		var src pullSource
		if err := json.NewDecoder(r.Body).Decode(&src); err != nil || len(src.URLs) == 0 {
			http.Error(w, "bad source", 400)
			return
		}
		s := d.get(id, true)
		s.mu.Lock()
		changed := s.src == nil || strings.Join(s.src.URLs, "\n") != strings.Join(src.URLs, "\n") || s.src.UA != src.UA || s.src.Proxy != src.Proxy || s.src.Cookie != src.Cookie
		wasIngest := s.ingest
		s.mu.Unlock()
		if wasIngest {
			d.mu.Lock()
			il := d.ingests[id]
			delete(d.ingests, id)
			d.mu.Unlock()
			if il != nil {
				il.close()
			}
		}
		if changed || wasIngest {
			s.stopPuller()
			s.mu.Lock()
			s.ingest, s.sockPath = false, ""
			s.src = &src
			s.mu.Unlock()
		}
		if err := s.setKeyLocked(src.Key, src.IV); err != nil {
			http.Error(w, err.Error(), 400)
			return
		}
		d.saveState()
		w.WriteHeader(204)
	case "DELETE":
		d.remove(id)
		d.saveState()
		w.WriteHeader(204)
	case "GET":
		s := d.get(id, false)
		if s == nil {
			http.NotFound(w, r)
			return
		}
		s.mu.Lock()
		since := int64(-1)
		if !s.lastData.IsZero() {
			since = time.Since(s.lastData).Milliseconds()
		}
		out := map[string]any{"id": id, "running": s.running || (s.ingest && s.hasDataLocked()), "has_data": s.hasDataLocked(), "since_data_ms": since, "viewers": len(s.viewers), "ingest": s.ingest, "segments": len(s.segs), "encrypted": s.block != nil}
		s.mu.Unlock()
		writeJSON(w, 200, out)
	default:
		w.WriteHeader(405)
	}
}

func (s *Stream) setKeyLocked(k, iv string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.setKey(k, iv)
}

func (d *Daemon) ctlIngest(w http.ResponseWriter, r *http.Request) {
	id, _, ok := idFrom(r.URL.Path, "/ingest/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	var body struct {
		Key string `json:"key"`
		IV  string `json:"iv"`
	}
	_ = json.NewDecoder(r.Body).Decode(&body)
	s := d.get(id, true)
	if err := s.setKeyLocked(body.Key, body.IV); err != nil {
		http.Error(w, err.Error(), 400)
		return
	}
	path, err := s.startIngest(d.sockDir)
	if err != nil {
		http.Error(w, err.Error(), 500)
		return
	}
	d.saveState()
	writeJSON(w, 200, map[string]string{"socket": path})
}

func (d *Daemon) ctlProbe(w http.ResponseWriter, r *http.Request) {
	id, _, ok := idFrom(r.URL.Path, "/probe/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	s := d.get(id, false)
	if s == nil {
		http.NotFound(w, r)
		return
	}
	wait, _ := strconv.Atoi(r.URL.Query().Get("wait"))
	wait = clamp(wait, 100, 60000)
	s.ensureRunning()
	deadline := time.Now().Add(time.Duration(wait) * time.Millisecond)
	for {
		s.mu.Lock()
		_, joinable := s.joinPoint(0)
		has := s.hasDataLocked() && joinable
		wake := s.wake
		s.mu.Unlock()
		if has || time.Now().After(deadline) {
			writeJSON(w, 200, map[string]bool{"has_data": has})
			return
		}
		select {
		case <-wake:
		case <-time.After(200 * time.Millisecond):
		case <-r.Context().Done():
			return
		}
	}
}

func (d *Daemon) memory(w http.ResponseWriter) {
	var ms runtime.MemStats
	runtime.ReadMemStats(&ms)
	type big struct {
		ID    int `json:"id"`
		Bytes int `json:"ring_bytes"`
	}
	var largest []big
	total := 0
	streams := d.all()
	for _, s := range streams {
		s.mu.Lock()
		n := s.ringBytes()
		for _, g := range s.segs {
			n += len(g.data)
		}
		n += cap(s.segBuf)
		s.mu.Unlock()
		total += n
		largest = append(largest, big{s.id, n})
	}
	sort.Slice(largest, func(i, j int) bool { return largest[i].Bytes > largest[j].Bytes })
	if len(largest) > 5 {
		largest = largest[:5]
	}
	writeJSON(w, 200, map[string]any{"streams": len(streams), "ring_bytes": total, "heap_in_use_bytes": ms.HeapInuse, "mapped_bytes": ms.Sys, "released_bytes": ms.HeapReleased, "limit_bytes": atomic.LoadInt64(&appliedLimit), "largest": largest})
}

// ── memory cap ──────────────────────────────────────────────────────────

// memTotal: the machine's RAM in bytes, from /proc/meminfo (0 when unknown).
func memTotal() int64 {
	b, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return 0
	}
	for _, l := range strings.Split(string(b), "\n") {
		if f := strings.Fields(l); len(f) >= 2 && f[0] == "MemTotal:" {
			kb, _ := strconv.ParseInt(f[1], 10, 64)
			return kb * 1024
		}
	}
	return 0
}

// memLimit: the configured cap in bytes, or a quarter of RAM (at least 512 MB).
func memLimit(c Config) int64 {
	if c.MemLimitMB > 0 {
		return int64(c.MemLimitMB) << 20
	}
	l := memTotal() / 4
	if l < 512<<20 {
		l = 512 << 20
	}
	return l
}

var appliedLimit int64
var appliedGC int64

// applyMemLimit hands the cap to the Go runtime when it changes.
func applyMemLimit(c Config) {
	if l := memLimit(c); l != atomic.LoadInt64(&appliedLimit) {
		debug.SetMemoryLimit(l)
		atomic.StoreInt64(&appliedLimit, l)
		log.Printf("[mem] memory limit %d MB", l>>20)
	}
	if g := int64(c.GCPercent); g > 0 && g != atomic.LoadInt64(&appliedGC) {
		debug.SetGCPercent(int(g))
		atomic.StoreInt64(&appliedGC, g)
		log.Printf("[mem] GC target %d%%", g)
	}
}

// memGuard: every 5 s, past 1.5x the cap, trim every stream to its newest join
// point and its playable HLS window, then return the memory to the OS. Viewers
// keep playing; only the history a new viewer could start from is lost.
//
// Every 60 s it also hands back to the OS heap that has sat unused (buffers of
// streams that went idle), when that is more than 256 MB: Go would return it
// on its own only slowly, and the RSS the panel shows would stay high.
func (d *Daemon) memGuard() {
	lastScavenge := time.Now()
	for range time.Tick(5 * time.Second) {
		var ms runtime.MemStats
		runtime.ReadMemStats(&ms)
		if time.Since(lastScavenge) >= time.Minute {
			lastScavenge = time.Now()
			if idle := int64(ms.HeapIdle) - int64(ms.HeapReleased); idle > 256<<20 {
				debug.FreeOSMemory()
				logf("mem", "returned %d MB of unused heap to the OS", idle>>20)
			}
		}
		lim := atomic.LoadInt64(&appliedLimit)
		if lim <= 0 || int64(ms.HeapInuse) < lim*3/2 {
			continue
		}
		w := d.cfg().HlsWindow
		for _, s := range d.all() {
			s.mu.Lock()
			for i := len(s.chunks) - 1; i > 0; i-- {
				if s.chunks[i].key {
					s.chunks = append([]*chunk(nil), s.chunks[i:]...)
					break
				}
			}
			if len(s.segs) > w {
				s.segs = append([]*segment(nil), s.segs[len(s.segs)-w:]...)
			}
			s.mu.Unlock()
		}
		debug.FreeOSMemory()
		log.Printf("[mem] heap %d MB over 1.5x the %d MB limit: buffers trimmed", ms.HeapInuse>>20, lim>>20)
	}
}

// ── main ────────────────────────────────────────────────────────────────

func listenUnix(path string) net.Listener {
	os.Remove(path)
	ln, err := net.Listen("unix", path)
	if err != nil {
		log.Fatalf("listen %s: %v", path, err)
	}
	os.Chmod(path, 0660)
	return ln
}

func main() {
	sock := flag.String("sock", "", "client socket nginx proxies viewers to")
	ctl := flag.String("ctl", "", "control socket (PHP only)")
	ff := flag.String("ffmpeg", "ffmpeg", "ffmpeg used to remux non-TS sources")
	_ = flag.String("font", "", "accepted for run.sh; the message overlay is not implemented")
	conf := flag.String("config", "", "config.json written by the panel (default: next to the binary)")
	streams := flag.String("streams", "", "the panel's STREAMS_PATH, where encoders write their HLS (default: ../../content/streams from the binary)")
	state := flag.String("state", "", "where registrations are kept across restarts (default: state.json next to the binary)")
	ver := flag.Bool("version", false, "print the version")
	flag.Parse()
	if *ver {
		fmt.Println("xc_fanout " + version)
		return
	}
	if *sock == "" || *ctl == "" {
		flag.Usage()
		os.Exit(2)
	}
	log.SetFlags(log.LstdFlags)
	d := &Daemon{streams: map[int]*Stream{}, ingests: map[int]*ingestListener{}, monitors: map[int]*monitor{}, ffmpeg: *ff, sockDir: filepath.Dir(*ctl) + "/"}
	d.confPath = *conf
	if d.confPath == "" {
		exe, _ := os.Executable()
		d.confPath = filepath.Join(filepath.Dir(exe), "config.json")
	}
	d.loadConfig()
	exe, _ := os.Executable()
	exeDir := filepath.Dir(exe)
	d.streamsDir = *streams
	if d.streamsDir == "" {
		d.streamsDir = filepath.Join(exeDir, "..", "..", "content", "streams")
	}
	d.statePath = *state
	if d.statePath == "" {
		d.statePath = filepath.Join(exeDir, "state.json")
	}
	// stale ingest sockets from a previous daemon
	if old, _ := filepath.Glob(d.sockDir + "ingest_*.sock"); old != nil {
		for _, f := range old {
			os.Remove(f)
		}
	}
	d.restoreState()
	d.superviseFlag = superviseFlagPath(exeDir)
	d.monitorsPath = filepath.Join(filepath.Dir(d.statePath), "monitors.json")
	d.restoreMonitors()
	go d.reaper()
	go d.memGuard()

	cl := listenUnix(*sock)
	cs := listenUnix(*ctl)
	go func() {
		srv := &http.Server{Handler: http.HandlerFunc(d.client), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 60 * time.Second}
		log.Fatal(srv.Serve(cl))
	}()
	go func() {
		srv := &http.Server{Handler: http.HandlerFunc(d.control), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 60 * time.Second}
		log.Fatal(srv.Serve(cs))
	}()
	log.Printf("xc_fanout %s ready: client %s, control %s", version, *sock, *ctl)

	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGTERM, syscall.SIGINT)
	<-sig
	// The registrations stay in state.json for the next daemon to restore.
	for _, s := range d.all() {
		d.remove(s.id)
	}
	os.Remove(*sock)
	os.Remove(*ctl)
}
