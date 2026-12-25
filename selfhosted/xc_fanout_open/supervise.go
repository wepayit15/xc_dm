package main

// Adopt-only encoder supervision (open-1.2.0, XC_DM v046).
//
// The panel's PHP watchdog (`console.php monitor`, one ~22 MB process per
// running stream) starts every encoder and, until now, watched it for its whole
// life. With the switch file <binary dir>/supervise present, this daemon takes
// over the WATCHING of a stream that is already running: the panel hands it the
// stream's spec (PUT /monitor/<id>, built by StreamProcess::buildSupervisorSpec)
// and then ends the PHP watchdog. Starting stays exactly as it is — a spec for a
// stream whose encoder is not running is refused (409), so every start, and
// every zap, still goes through the PHP path. That is "adopt only", announced as
// the feature `adopt_only` in GET /monitors/state.
//
// What the daemon does for a supervised stream:
//   - notices the encoder exiting (its own child: at once; an adopted one: within
//     half a second) or its data stopping (no bytes for supervise_stall_sec);
//   - restarts it at once with the spec's command, re-opening the stream's
//     ingest as a PHP restart does; a start that brings no data within the
//     policy's start timeout is a failure: the next source is tried after
//     stream_fail_sleep, and the policy's on_demand_failure_exit / stop_failures
//     end it (gave_up);
//   - on a backup source with priority_backup_sec set, probes the first source
//     with its probe_cmd and goes back to it when it answers;
//   - reports state (GET /monitors/state, /monitor/<id>) that the panel's
//     reconcile writes to streams_servers, as it does for any supervisor;
//   - on DELETE /monitor/<id> stops watching and kills the encoder.
//
// Specs the daemon cannot honour are refused (422), and those streams keep their
// PHP watchdog: fps or audio health checks and scheduled restarts. Specs are
// kept in monitors.json; a restarted daemon re-adopts the encoders still running.
// Removing the switch file stops new hand-overs; streams already supervised stay
// so until they stop.

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

type supSource struct {
	Label       string `json:"label"`
	Cmd         string `json:"cmd"`
	FallbackCmd string `json:"fallback_cmd,omitempty"`
	ProbeCmd    string `json:"probe_cmd,omitempty"`
}

type supPolicy struct {
	StopFailures        int  `json:"stop_failures"`
	StreamFailSleep     int  `json:"stream_fail_sleep"`
	OnDemand            bool `json:"on_demand"`
	OnDemandFailureExit bool `json:"on_demand_failure_exit"`
	StartTimeoutSec     int  `json:"start_timeout_sec"`
	PriorityBackupSec   int  `json:"priority_backup_sec"`
}

type supHealth struct {
	StallSec     int             `json:"stall_sec"`
	AudioLossSec int             `json:"audio_loss_sec"`
	FpsThreshold float64         `json:"fps_threshold"`
	FpsGraceSec  int             `json:"fps_grace_sec"`
	AutoRestart  json.RawMessage `json:"auto_restart,omitempty"`
}

type supSpec struct {
	Sources    []supSource     `json:"sources"`
	Policy     supPolicy       `json:"policy"`
	Health     supHealth       `json:"health"`
	PidPath    string          `json:"pid_path"`
	ErrorsPath string          `json:"errors_path"`
	LogPath    string          `json:"log_path"`
	ServerID   json.RawMessage `json:"server_id,omitempty"`
	AdoptMatch string          `json:"adopt_match"`
}

// refusal: why this daemon will not take the spec ("" = it will).
func (sp *supSpec) refusal() string {
	switch {
	case len(sp.Sources) == 0:
		return "no sources"
	case sp.AdoptMatch == "" || sp.PidPath == "":
		return "no pid_path/adopt_match"
	case sp.Health.FpsThreshold > 0:
		return "fps health check is kept by the PHP watchdog"
	case sp.Health.AudioLossSec > 0:
		return "audio-loss health check is kept by the PHP watchdog"
	case len(sp.Health.AutoRestart) > 0 && string(sp.Health.AutoRestart) != "null":
		return "scheduled restarts are kept by the PHP watchdog"
	}
	for _, s := range sp.Sources {
		if strings.TrimSpace(s.Cmd) == "" {
			return "a source has no command"
		}
	}
	return ""
}

type monitor struct {
	d    *Daemon
	id   int
	mu   sync.Mutex
	spec supSpec

	pid       int
	child     *exec.Cmd
	exited    chan struct{} // closed when the daemon's own child exits
	adopted   bool
	running   bool
	confirmed bool
	gaveUp    bool
	srcIdx    int
	restarts  int
	failures  int
	startedAt time.Time
	lastErr   string
	lastPrio  time.Time

	// HLS output watch (open-1.2.2): the playlist's last change, whether this
	// encoder run has written it at all, and when it was last looked at.
	hlsSeen  bool
	hlsMtime time.Time
	hlsCheck time.Time

	stop chan struct{}
	done chan struct{}
}

// supervisionOn: the switch is a file next to the binary (per node).
func (d *Daemon) supervisionOn() bool {
	if d.superviseFlag == "" {
		return false
	}
	_, err := os.Stat(d.superviseFlag)
	return err == nil
}

func procCmdline(pid int) string {
	b, err := os.ReadFile("/proc/" + strconv.Itoa(pid) + "/cmdline")
	if err != nil {
		return ""
	}
	return strings.ReplaceAll(string(b), "\x00", " ")
}

// procAlive: the process exists and is not a zombie.
func procAlive(pid int) bool {
	if pid <= 0 {
		return false
	}
	b, err := os.ReadFile("/proc/" + strconv.Itoa(pid) + "/stat")
	if err != nil {
		return false
	}
	s := string(b)
	if i := strings.LastIndexByte(s, ')'); i >= 0 && i+2 < len(s) {
		return s[i+2] != 'Z' && s[i+2] != 'X'
	}
	return true
}

func readPid(path string) int {
	b, err := os.ReadFile(path)
	if err != nil {
		return 0
	}
	n, _ := strconv.Atoi(strings.TrimSpace(string(b)))
	return n
}

// adoptablePid: the running encoder named by the spec's pid file, when its
// command line names the stream's playlist (the same test as the panel's).
func (sp *supSpec) adoptablePid() int {
	pid := readPid(sp.PidPath)
	if pid > 0 && procAlive(pid) && strings.Contains(procCmdline(pid), sp.AdoptMatch) {
		return pid
	}
	return 0
}

func (d *Daemon) monitorGet(id int) *monitor {
	d.monMu.Lock()
	defer d.monMu.Unlock()
	return d.monitors[id]
}

// supervise: PUT /monitor/<id>.
func (d *Daemon) supervise(id int, sp supSpec) (int, string) {
	if !d.supervisionOn() {
		return http.StatusNotImplemented, "supervision is off on this node"
	}
	if why := sp.refusal(); why != "" {
		return http.StatusUnprocessableEntity, why
	}
	if m := d.monitorGet(id); m != nil {
		// Re-handed: the new spec is used from the next start; the running
		// encoder is kept (adopt only never restarts what runs).
		m.mu.Lock()
		m.spec = sp
		m.mu.Unlock()
		d.saveMonitors()
		return http.StatusNoContent, ""
	}
	m, why := d.adopt(id, sp)
	if m == nil {
		return http.StatusConflict, why
	}
	logf("sup", "stream %d: watching the running encoder (pid %d, source #%d)", id, m.pid, m.srcIdx)
	d.saveMonitors()
	return http.StatusNoContent, ""
}

// adopt starts watching the running encoder of a fed stream.
func (d *Daemon) adopt(id int, sp supSpec) (*monitor, string) {
	pid := sp.adoptablePid()
	if pid == 0 {
		return nil, "no running encoder to adopt (adopt only: starts stay with the panel)"
	}
	s := d.get(id, false)
	if s == nil {
		return nil, "the stream is not registered with this daemon"
	}
	s.mu.Lock()
	fed, recent := s.ingest, !s.lastData.IsZero() && time.Since(s.lastData) < 10*time.Second
	s.mu.Unlock()
	if !fed {
		return nil, "the stream is not fed through an ingest socket"
	}
	cmdline := procCmdline(pid)
	idx := 0
	for i, src := range sp.Sources {
		if src.Label != "" && strings.Contains(cmdline, src.Label) {
			idx = i
			break
		}
	}
	m := &monitor{d: d, id: id, spec: sp, pid: pid, adopted: true, running: true, confirmed: recent,
		srcIdx: idx, startedAt: time.Now(), stop: make(chan struct{}), done: make(chan struct{})}
	d.monMu.Lock()
	if old := d.monitors[id]; old != nil {
		d.monMu.Unlock()
		return old, ""
	}
	d.monitors[id] = m
	d.monMu.Unlock()
	go m.run()
	return m, ""
}

// release: DELETE /monitor/<id> — stop watching and kill the encoder.
func (d *Daemon) release(id int) {
	d.monMu.Lock()
	m := d.monitors[id]
	delete(d.monitors, id)
	d.monMu.Unlock()
	if m == nil {
		return
	}
	close(m.stop)
	<-m.done
	m.mu.Lock()
	m.killLocked()
	m.mu.Unlock()
	logf("sup", "stream %d: released", id)
	d.saveMonitors()
}

func (m *monitor) killLocked() {
	if m.pid <= 0 {
		return
	}
	if m.child != nil {
		syscall.Kill(-m.pid, syscall.SIGKILL) // its process group
	}
	syscall.Kill(m.pid, syscall.SIGKILL)
	m.running = false
}

func (m *monitor) aliveLocked() bool {
	if m.child != nil {
		select {
		case <-m.exited:
			return false
		default:
			return true
		}
	}
	return procAlive(m.pid) && strings.Contains(procCmdline(m.pid), m.spec.AdoptMatch)
}

// lastData of the stream's feed (zero when the stream is gone).
func (m *monitor) lastData() time.Time {
	s := m.d.get(m.id, false)
	if s == nil {
		return time.Time{}
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.lastData
}

func (m *monitor) stallDur() time.Duration {
	sec := m.d.cfg().SuperviseStallSec
	if sec <= 0 {
		sec = 20
	}
	return time.Duration(sec) * time.Second
}

// hlsStallDur: how long an unchanged playlist may sit while data flows (0 = off).
func (m *monitor) hlsStallDur() time.Duration {
	sec := m.d.cfg().SuperviseHlsStallSec
	if sec < 0 {
		return 0
	}
	if sec == 0 {
		sec = 120
	}
	return time.Duration(sec) * time.Second
}

// segPaths: the stream's playlist and its segment glob, next to its pid file
// (content/streams/<id>_.pid -> <id>_.m3u8, <id>_*.ts).
func (m *monitor) segPaths() (string, string) {
	dir := filepath.Dir(m.spec.PidPath)
	return filepath.Join(dir, fmt.Sprintf("%d_.m3u8", m.id)), filepath.Join(dir, fmt.Sprintf("%d_*.ts", m.id))
}

// clearSegments removes the stream's segment files before an encoder run, as
// the panel's own launcher does (StreamProcess::clearStreamPidSegments). A new
// run numbers its segments from 0 again: without this, every supervised
// restart left the previous run's segments in the RAM disk for good.
func (m *monitor) clearSegments() int {
	_, glob := m.segPaths()
	files, _ := filepath.Glob(glob)
	n := 0
	for _, f := range files {
		if os.Remove(f) == nil {
			n++
		}
	}
	return n
}

// hlsFrozen: the encoder has written its playlist during this run, the
// playlist has not changed for stall, yet data still reaches the daemon (so
// the source is live and only the HLS output is stuck: a source whose
// timestamps jumped back holds the segmenter, which grows one segment to
// 2 GB while the encoder buffers in memory).
func hlsFrozen(seen bool, mtime, lastData, now time.Time, stall, dataStall time.Duration) bool {
	return stall > 0 && seen && !mtime.IsZero() && now.Sub(mtime) > stall && !lastData.IsZero() && now.Sub(lastData) <= dataStall
}

// hlsFrozenLocked looks at the playlist every 5 s (m.mu held).
func (m *monitor) hlsFrozenLocked(last time.Time) bool {
	stall := m.hlsStallDur()
	if stall == 0 || time.Since(m.hlsCheck) < 5*time.Second {
		return false
	}
	m.hlsCheck = time.Now()
	pl, _ := m.segPaths()
	st, err := os.Stat(pl)
	if err != nil {
		return false
	}
	if mt := st.ModTime(); mt.After(m.startedAt) {
		m.hlsSeen, m.hlsMtime = true, mt
	}
	return hlsFrozen(m.hlsSeen, m.hlsMtime, last, time.Now(), stall, m.stallDur())
}

func (m *monitor) startTimeout() time.Duration {
	sec := m.spec.Policy.StartTimeoutSec
	if sec <= 0 {
		sec = 30
	}
	return time.Duration(sec) * time.Second
}

// sleep waits d, or returns false when the monitor is being released.
func (m *monitor) sleep(d time.Duration) bool {
	select {
	case <-m.stop:
		return false
	case <-time.After(d):
		return true
	}
}

// startLocked launches source #idx as the stream's encoder.
func (m *monitor) startLocked(idx int) error {
	if idx < 0 || idx >= len(m.spec.Sources) {
		idx = 0
	}
	src := m.spec.Sources[idx]
	s := m.d.get(m.id, true)
	// As a PHP restart re-registers the ingest: buffers of the old encoder go,
	// viewers stay connected and continue from the new one's first keyframe.
	if _, err := s.startIngest(m.d.sockDir); err != nil {
		return fmt.Errorf("ingest: %v", err)
	}
	if n := m.clearSegments(); n > 0 {
		logf("sup", "stream %d: removed %d segment(s) of the previous run", m.id, n)
	}
	m.hlsSeen, m.hlsMtime, m.hlsCheck = false, time.Time{}, time.Time{}
	cmd := exec.Command("/bin/sh", "-c", "exec "+src.Cmd)
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	if m.spec.ErrorsPath != "" {
		if f, err := os.OpenFile(m.spec.ErrorsPath, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0644); err == nil {
			cmd.Stderr = f
			defer f.Close()
		}
	}
	if err := cmd.Start(); err != nil {
		return err
	}
	m.child, m.pid, m.adopted = cmd, cmd.Process.Pid, false
	m.exited = make(chan struct{})
	ex := m.exited
	go func() { cmd.Wait(); close(ex) }()
	os.WriteFile(m.spec.PidPath, []byte(strconv.Itoa(m.pid)), 0644)
	m.srcIdx, m.running, m.confirmed, m.startedAt = idx, true, false, time.Now()
	logf("sup", "stream %d: encoder started on source #%d (pid %d)", m.id, idx, m.pid)
	return nil
}

// run is the watch loop of one supervised stream.
func (m *monitor) run() {
	defer close(m.done)
	tick := time.NewTicker(250 * time.Millisecond)
	defer tick.Stop()
	for {
		select {
		case <-m.stop:
			return
		case <-tick.C:
		}
		m.mu.Lock()
		if m.gaveUp {
			m.mu.Unlock()
			continue
		}
		alive := m.aliveLocked()
		last := m.lastData()
		reason := ""
		switch {
		case !alive:
			reason = "encoder exited"
		case !m.confirmed && last.After(m.startedAt):
			m.confirmed, m.failures = true, 0
			if m.restarts > 0 || !m.adopted {
				logf("sup", "stream %d: source #%d live", m.id, m.srcIdx)
			}
		case !m.confirmed && time.Since(m.startedAt) > m.startTimeout():
			reason = "no data within the start timeout"
		case m.confirmed && !last.IsZero() && time.Since(last) > m.stallDur():
			reason = fmt.Sprintf("no data for %s", time.Since(last).Round(time.Second))
		case m.confirmed && m.hlsFrozenLocked(last):
			reason = fmt.Sprintf("HLS output frozen for %s", time.Since(m.hlsMtime).Round(time.Second))
		}
		if reason == "" {
			m.priorityLocked()
			m.mu.Unlock()
			continue
		}
		wasLive := m.confirmed
		m.killLocked()
		m.lastErr = reason
		next := m.srcIdx
		wait := time.Duration(0)
		if wasLive {
			m.restarts++
			logf("sup", "stream %d: %s, restarting source #%d", m.id, reason, next)
		} else {
			m.failures++
			if m.spec.Policy.OnDemand && m.spec.Policy.OnDemandFailureExit {
				m.gaveUp = true
			} else if m.spec.Policy.StopFailures > 0 && m.failures >= m.spec.Policy.StopFailures {
				m.gaveUp = true
			}
			if m.gaveUp {
				logf("sup", "stream %d: %s, giving up after %d failure(s)", m.id, reason, m.failures)
				m.mu.Unlock()
				continue
			}
			if n := len(m.spec.Sources); n > 1 {
				next = (m.srcIdx + 1) % n
			}
			wait = time.Duration(maxInt(1, m.spec.Policy.StreamFailSleep)) * time.Second
			logf("sup", "stream %d: %s (failure %d), source #%d in %s", m.id, reason, m.failures, next, wait)
		}
		m.mu.Unlock()
		if wait > 0 && !m.sleep(wait) {
			return
		}
		select {
		case <-m.stop:
			return
		default:
		}
		m.mu.Lock()
		if err := m.startLocked(next); err != nil {
			m.lastErr = err.Error()
			m.failures++
			m.startedAt = time.Now()
			logf("sup", "stream %d: start failed: %v", m.id, err)
		}
		m.mu.Unlock()
	}
}

// priorityLocked: on a backup source, go back to the first one when its probe
// answers (every priority_backup_sec).
func (m *monitor) priorityLocked() {
	p := m.spec.Policy.PriorityBackupSec
	if p <= 0 || m.srcIdx == 0 || !m.confirmed || len(m.spec.Sources) < 2 || m.spec.Sources[0].ProbeCmd == "" {
		return
	}
	if time.Since(m.startedAt) < time.Duration(p)*time.Second || time.Since(m.lastPrio) < time.Duration(p)*time.Second {
		return
	}
	m.lastPrio = time.Now()
	probe := m.spec.Sources[0].ProbeCmd
	id := m.id
	go func() {
		out, err := exec.Command("/bin/sh", "-c", probe).Output()
		if err != nil || !strings.Contains(string(out), "codec_type") {
			return
		}
		m.mu.Lock()
		defer m.mu.Unlock()
		if m.srcIdx == 0 || m.gaveUp {
			return
		}
		select {
		case <-m.stop:
			return
		default:
		}
		logf("sup", "stream %d: first source answers again, switching back", id)
		m.killLocked()
		if m.exited != nil {
			select {
			case <-m.exited:
			case <-time.After(2 * time.Second):
			}
		}
		if err := m.startLocked(0); err != nil {
			m.lastErr = err.Error()
		}
	}()
}

func (m *monitor) state(daemonPid int) map[string]any {
	m.mu.Lock()
	defer m.mu.Unlock()
	label := ""
	if m.srcIdx >= 0 && m.srcIdx < len(m.spec.Sources) {
		label = m.spec.Sources[m.srcIdx].Label
	}
	running := m.running && !m.gaveUp
	return map[string]any{
		"supervised": true, "running": running, "confirmed": running && m.confirmed,
		"pid": m.pid, "source": label, "source_idx": m.srcIdx,
		"restarts": m.restarts, "failures": m.failures,
		"uptime_ms": time.Since(m.startedAt).Milliseconds(),
		"gave_up":   m.gaveUp, "adopted": m.adopted, "fallback": false,
		"last_error": m.lastErr, "daemon_pid": daemonPid, "meta": map[string]any{},
	}
}

func (d *Daemon) monitorStates() map[string]any {
	streams := map[string]any{}
	pid := os.Getpid()
	d.monMu.Lock()
	ms := make([]*monitor, 0, len(d.monitors))
	for _, m := range d.monitors {
		ms = append(ms, m)
	}
	d.monMu.Unlock()
	for _, m := range ms {
		streams[itoa(m.id)] = m.state(pid)
	}
	features := []string{}
	if d.supervisionOn() {
		features = append(features, "adopt_only")
	}
	return map[string]any{"accepting": d.supervisionOn(), "daemon_pid": pid, "features": features, "streams": streams}
}

// ctlMonitor serves /monitor/<id> (GET, PUT, DELETE).
func (d *Daemon) ctlMonitor(w http.ResponseWriter, r *http.Request) {
	id, _, ok := idFrom(r.URL.Path, "/monitor/")
	if !ok {
		http.NotFound(w, r)
		return
	}
	switch r.Method {
	case "GET":
		m := d.monitorGet(id)
		if m == nil {
			http.NotFound(w, r)
			return
		}
		writeJSON(w, 200, m.state(os.Getpid()))
	case "PUT":
		var sp supSpec
		if err := json.NewDecoder(r.Body).Decode(&sp); err != nil {
			http.Error(w, "bad spec: "+err.Error(), 400)
			return
		}
		code, why := d.supervise(id, sp)
		if code == http.StatusNoContent {
			w.WriteHeader(code)
			return
		}
		logf("sup", "stream %d: hand-over refused (%d): %s", id, code, why)
		http.Error(w, why, code)
	case "DELETE":
		d.release(id)
		w.WriteHeader(204)
	default:
		w.WriteHeader(405)
	}
}

// ── persistence ─────────────────────────────────────────────────────────

func (d *Daemon) saveMonitors() {
	if d.monitorsPath == "" {
		return
	}
	out := map[string]supSpec{}
	d.monMu.Lock()
	for id, m := range d.monitors {
		m.mu.Lock()
		out[itoa(id)] = m.spec
		m.mu.Unlock()
	}
	d.monMu.Unlock()
	b, _ := json.Marshal(out)
	d.stateMu.Lock()
	defer d.stateMu.Unlock()
	tmp := d.monitorsPath + ".tmp"
	if err := os.WriteFile(tmp, b, 0600); err == nil {
		os.Rename(tmp, d.monitorsPath)
	}
}

// restoreMonitors: a restarted daemon re-adopts the encoders it watched.
func (d *Daemon) restoreMonitors() {
	b, err := os.ReadFile(d.monitorsPath)
	if err != nil {
		return
	}
	var in map[string]supSpec
	if json.Unmarshal(b, &in) != nil {
		return
	}
	n := 0
	for k, sp := range in {
		id, err := strconv.Atoi(k)
		if err != nil || id <= 0 {
			continue
		}
		if m, why := d.adopt(id, sp); m == nil {
			logf("sup", "stream %d: not re-adopted (%s); the panel takes it back", id, why)
			continue
		}
		n++
	}
	d.saveMonitors()
	logf("boot", "re-adopted %d supervised encoder(s)", n)
}

func superviseFlagPath(exeDir string) string { return filepath.Join(exeDir, "supervise") }
