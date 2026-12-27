package agent

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"xcdm/xc_agent/internal/cc"
)

// The node's viewers while CONNECTIONS is on (ADR 0004, Phase 6): records
// in ConnectionTracker's Redis record shape, kept in memory and in
// config/cluster/registry.snap, served on /v1/conn/... and mirrored to MAIN
// as P0 events (conn.upsert / conn.remove / conn.close), spooled before the
// registry changes.

var connUUIDRe = regexp.MustCompile(`^(?:LIVE|ENDED|CONNECTIONS)$|^[A-Za-z0-9_-]{1,64}$`)

func validConnUUID(u string) bool {
	return connUUIDRe.MatchString(u) && u != "LIVE" && u != "ENDED" && u != "CONNECTIONS"
}

const touchEvery = 10 * time.Second

// fanoutGrace: a pid-0 viewer the fanout has not reported yet is left this
// long: its X-Accel hand-over to the fanout only comes once the stream has
// started, and a slow on-demand start takes several seconds (open-0.2.4: 20 s
// again; 0.2.3's 5 s could close a viewer whose stream was still starting).
// One the fanout has reported is closed once it is missing from fanoutMisses
// passes in a row (~2 s), which is what made instant-off quick.
const fanoutGrace = 20 * time.Second

// fanoutMisses: consecutive passes (reconcileEvery apart) a reported viewer
// must be missing before it is closed.
const fanoutMisses = 2

// reconcileEvery: how often the fanout's viewers are compared (open-0.2.3:
// 1 s, was 5 s; one GET on the local control socket).
const reconcileEvery = time.Second

// hlsStale: an open HLS viewer whose hls_last_read has not moved for this long
// (by the agent's clock) is ended, as MAIN's legacy reaper does after 30 s
// (HlsReaping::STALE_AFTER). open-0.2.6: in mode 2 MAIN ends only its own row,
// so without this the record stayed open here and NodeStreams::viewers kept
// counting it: its on-demand stream never stopped.
const hlsStale = 30 * time.Second

type hlsMark struct {
	last string
	at   time.Time
}

// endedKeep: how long an ended record stays. MAIN's cron:users deletes an
// ended row after 300 s (sending the node nothing), so past that the
// registry would hold it for ever; within it, an ended HLS viewer's next
// playlist request is not resumed (ConnectionLimiter's `remove: false`).
const endedKeep = 300 * time.Second

type rec map[string]any

type Registry struct {
	a       *Agent
	mu      sync.Mutex
	recs    map[string]rec
	touched map[string]time.Time // last upsert MAIN got for a touch-only change
	seen    map[string]time.Time // when a pid-0 viewer was last seen by the fanout (or registered)
	fseen   map[string]bool      // the fanout has reported this viewer at least once
	misses  map[string]int       // consecutive passes a reported viewer was missing
	ended   map[string]time.Time // when a record was first seen ended
	dirty   bool
	offline string // lb_offline_admission: local | allow | deny
	admits  map[string]int64
	snapMu  sync.Mutex
	fcOnce  sync.Once
	fc      *http.Client
	hls     map[string]hlsMark // open HLS viewers: last hls_last_read seen, and when it changed
}

func NewRegistry(a *Agent) *Registry {
	r := &Registry{a: a, recs: map[string]rec{}, touched: map[string]time.Time{}, seen: map[string]time.Time{}, fseen: map[string]bool{}, misses: map[string]int{}, ended: map[string]time.Time{}, offline: "local", admits: map[string]int64{}}
	if b, err := os.ReadFile(a.Dir + "registry.snap"); err == nil {
		var m map[string]rec
		if json.Unmarshal(b, &m) == nil {
			r.recs = m
		}
	}
	if b, err := os.ReadFile(a.Dir + "admission.json"); err == nil {
		var x struct{ Offline string }
		if json.Unmarshal(b, &x) == nil && validPolicy(x.Offline) {
			r.offline = x.Offline
		}
	}
	now := time.Now()
	for u, x := range r.recs {
		r.seen[u] = now
		if !open(x) {
			r.ended[u] = now // a full window after a restart
		}
	}
	return r
}

func validPolicy(p string) bool { return p == "local" || p == "allow" || p == "deny" }

// Policy takes `offline_admission` from a hello or heartbeat reply.
func (r *Registry) Policy(p any) {
	s, ok := p.(string)
	if !ok || !validPolicy(s) {
		return
	}
	r.mu.Lock()
	ch := s != r.offline
	r.offline = s
	r.mu.Unlock()
	if ch {
		b, _ := json.Marshal(map[string]string{"Offline": s})
		_ = WriteAtomic(r.a.Dir+"admission.json", b, 0o600)
	}
}

func str(x any) string {
	switch v := x.(type) {
	case nil:
		return ""
	case string:
		return v
	case bool:
		if v {
			return "1"
		}
		return ""
	case json.Number:
		return v.String()
	case float64:
		return strconv.FormatFloat(v, 'f', -1, 64)
	}
	return fmt.Sprint(x)
}

func intv(x any) int64 {
	n, _ := strconv.ParseInt(strings.TrimSpace(str(x)), 10, 64)
	if n == 0 {
		if f, err := strconv.ParseFloat(str(x), 64); err == nil {
			n = int64(f)
		}
	}
	return n
}

func open(x rec) bool { return intv(x["hls_end"]) == 0 }

// owner is ConnectionDigest::owner.
func owner(x rec) string {
	if u := intv(x["user_id"]); u != 0 {
		return "u:" + strconv.FormatInt(u, 10)
	}
	return "h:" + strconv.FormatInt(intv(x["hmac_id"]), 10) + ":" + str(x["hmac_identifier"])
}

// Digest is {count, users, xor64} over the open records.
func Digest(recs []rec) map[string]any {
	var x [8]byte
	users := map[string]bool{}
	n := 0
	for _, rr := range recs {
		u, ok := rr["uuid"]
		if !ok || !open(rr) {
			continue
		}
		o := owner(rr)
		n++
		users[o] = true
		h := sha256.Sum256([]byte(str(u) + "\n" + o))
		for i := 0; i < 8; i++ {
			x[i] ^= h[i]
		}
	}
	return map[string]any{"count": n, "users": len(users), "xor64": hex.EncodeToString(x[:])}
}

func (r *Registry) all() []rec {
	out := make([]rec, 0, len(r.recs))
	for _, x := range r.recs {
		out = append(out, x)
	}
	return out
}

func (r *Registry) DigestNow() map[string]any {
	r.mu.Lock()
	defer r.mu.Unlock()
	return Digest(r.all())
}

// spool writes events to the P0 lane before the registry changes.
func (r *Registry) spool(events ...map[string]any) error {
	if len(events) == 0 {
		return nil
	}
	now := time.Now().UnixMilli()
	var b strings.Builder
	for _, e := range events {
		e["t"] = now
		j, err := json.Marshal(e)
		if err != nil {
			return err
		}
		b.Write(j)
		b.WriteByte('\n')
	}
	dir := r.a.Dir + "spool/p0/"
	_ = os.MkdirAll(dir, 0o750)
	name := fmt.Sprintf("%019d-%d-%s-agent.ndjson", time.Now().UnixNano(), os.Getpid(), hex.EncodeToString(cc.Rand(2)))
	if err := WriteAtomic(dir+name, []byte(b.String()), 0o640); err != nil {
		return err
	}
	if r.a.Out != nil {
		r.a.Out.Kick()
	}
	return nil
}

func sameBut(a, b rec, key string) bool {
	if len(a) != len(b) {
		return false
	}
	for k, v := range a {
		if k == key {
			continue
		}
		w, ok := b[k]
		if !ok || str(v) != str(w) {
			return false
		}
	}
	return true
}

// put stores a record (PUT), mirroring it as conn.upsert (a touch-only
// change at most every 10 s).
func (r *Registry) put(uuid string, x rec) error {
	x["uuid"] = uuid
	r.mu.Lock()
	defer r.mu.Unlock()
	old, had := r.recs[uuid]
	send := true
	if had && sameBut(old, x, "hls_last_read") {
		if str(old["hls_last_read"]) == str(x["hls_last_read"]) {
			send = false
		} else if time.Since(r.touched[uuid]) < touchEvery {
			send = false
		}
	}
	if send {
		if err := r.spool(map[string]any{"type": "conn.upsert", "d": map[string]any{"record": x}}); err != nil {
			return err
		}
		r.touched[uuid] = time.Now()
	}
	r.recs[uuid] = x
	if open(x) {
		delete(r.ended, uuid)
	} else if _, ok := r.ended[uuid]; !ok {
		r.ended[uuid] = time.Now()
	}
	if intv(x["pid"]) == 0 {
		r.seen[uuid] = time.Now()
	}
	r.dirty = true
	return nil
}

func (r *Registry) remove(uuid string, event string) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	if _, ok := r.recs[uuid]; !ok {
		return nil
	}
	if event != "" {
		if err := r.spool(map[string]any{"type": event, "d": map[string]any{"uuid": uuid}}); err != nil {
			return err
		}
	}
	delete(r.recs, uuid)
	delete(r.touched, uuid)
	delete(r.seen, uuid)
	delete(r.ended, uuid)
	r.dirty = true
	return nil
}

// Close applies a close MAIN decided (conn.close) or PHP made: no event.
func (r *Registry) Close(uuid string, removeIt bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	x, ok := r.recs[uuid]
	if !ok {
		return
	}
	if removeIt {
		delete(r.recs, uuid)
		delete(r.touched, uuid)
		delete(r.seen, uuid)
		delete(r.ended, uuid)
	} else {
		x["hls_end"] = 1
		if _, ok := r.ended[uuid]; !ok {
			r.ended[uuid] = time.Now()
		}
	}
	r.dirty = true
}

// saver keeps registry.snap current.
func (r *Registry) saver() {
	for {
		time.Sleep(2 * time.Second)
		r.mu.Lock()
		if !r.dirty {
			r.mu.Unlock()
			continue
		}
		b, err := json.Marshal(r.recs)
		r.dirty = false
		r.mu.Unlock()
		if err == nil {
			_ = WriteAtomic(r.a.Dir+"registry.snap", b, 0o600)
		}
	}
}

// ── admission ──────────────────────────────────────────────────────────

type admissionHdr struct {
	Adm *struct {
		Exp *int64 `json:"exp"`
		Sid *int64 `json:"sid"`
	} `json:"adm"`
	LineID     *int64  `json:"line_id"`
	HmacID     *int64  `json:"hmac_id"`
	Identifier *string `json:"identifier"`
	StreamID   int64   `json:"stream_id"`
	MaxConns   *int64  `json:"max_connections"`
	IP         string  `json:"ip"`
	UA         string  `json:"ua"`
}

// admit answers "" (admit) or a refusal reason.
func (r *Registry) admit(uuid string, hdr string, x rec, arrived time.Time) string {
	if hdr == "" {
		return ""
	}
	var h admissionHdr
	if json.Unmarshal([]byte(hdr), &h) != nil || h.MaxConns == nil || *h.MaxConns < 1 {
		return ""
	}
	line := h.LineID != nil && *h.LineID > 0
	hmac := h.HmacID != nil && *h.HmacID > 0 && h.Identifier != nil
	if line == hmac {
		return ""
	}
	if h.Adm != nil && h.Adm.Exp != nil && h.Adm.Sid != nil && *h.Adm.Exp*1000 >= r.a.C.NowMs() {
		return ""
	}
	r.mu.Lock()
	if exp, ok := r.admits[uuid]; ok && exp*1000 >= r.a.C.NowMs() {
		r.mu.Unlock()
		return ""
	}
	r.mu.Unlock()
	r.a.S.mu.Lock()
	active := r.a.S.NodeState == "active" && r.a.S.Flows&FlowConnections != 0
	r.a.S.mu.Unlock()
	if !active {
		return ""
	}
	p := map[string]any{"uuid": uuid, "stream_id": h.StreamID, "ip": h.IP, "ua": h.UA}
	if line {
		p["line_id"] = *h.LineID
	} else {
		p["hmac_id"], p["identifier"] = *h.HmacID, *h.Identifier
	}
	left := 1500*time.Millisecond - time.Since(arrived)
	if left < 100*time.Millisecond {
		left = 100 * time.Millisecond
	}
	doc, err := r.a.Call("conn_admit", p, left)
	if err == nil {
		if doc["admit"] == true {
			if exp, ok := num(doc["exp"]); ok {
				r.mu.Lock()
				r.admits[uuid] = exp
				r.mu.Unlock()
			}
			return ""
		}
		reason, _ := doc["reason"].(string)
		if reason == "" {
			reason = "REFUSED"
		}
		return reason
	}
	var d *Denial
	if errors.As(err, &d) && (d.Reason == "NOT_ACTIVE" || d.Reason == "FLOW_OFF" || d.Reason == "BAD_REQUEST") {
		return ""
	}
	// MAIN out of reach: the offline policy.
	r.mu.Lock()
	defer r.mu.Unlock()
	switch r.offline {
	case "allow":
		return ""
	case "deny":
		return "OFFLINE"
	}
	var o string
	if line {
		o = "u:" + strconv.FormatInt(*h.LineID, 10)
	} else {
		o = "h:" + strconv.FormatInt(*h.HmacID, 10) + ":" + *h.Identifier
	}
	n := int64(0)
	for u, y := range r.recs {
		if u == uuid || !open(y) || owner(y) != o {
			continue
		}
		if str(y["user_ip"]) == str(x["user_ip"]) && str(y["user_agent"]) == str(x["user_agent"]) {
			continue
		}
		n++
	}
	if n >= *h.MaxConns {
		return "LIMIT"
	}
	return ""
}

// ── /v1/conn/... ──────────────────────────────────────────────────────

func readRec(req *http.Request) (rec, bool) {
	b, err := io.ReadAll(io.LimitReader(req.Body, 1<<20))
	if err != nil {
		return nil, false
	}
	var x rec
	d := json.NewDecoder(strings.NewReader(string(b)))
	d.UseNumber()
	if d.Decode(&x) != nil || x == nil {
		return nil, false
	}
	return x, true
}

func (r *Registry) copyOf(x rec) rec {
	out := rec{}
	for k, v := range x {
		out[k] = v
	}
	return out
}

func (r *Registry) Handle(w http.ResponseWriter, req *http.Request) {
	arrived := time.Now()
	p := strings.TrimPrefix(req.URL.Path, "/v1/conn/")
	switch {
	case p == "find" && req.Method == "POST":
		var body struct{ Match map[string]any }
		x, ok := readRec(req)
		if ok {
			if m, ok2 := x["match"].(map[string]any); ok2 {
				body.Match = m
			}
		}
		r.mu.Lock()
		var found rec
		for _, y := range r.sorted() {
			hit := true
			for k, v := range body.Match {
				have, ok := y[k]
				if !ok && k == "hls_end" {
					have = 0
				}
				if str(have) != str(v) && !(k == "hls_end" && intv(have) == intv(v)) {
					hit = false
					break
				}
			}
			if hit {
				found = r.copyOf(y)
				break
			}
		}
		r.mu.Unlock()
		if found == nil {
			writeJSON(w, 404, map[string]any{"error": "NOT_FOUND"})
			return
		}
		writeJSON(w, 200, found)
	case p == "counts" && req.Method == "POST":
		x, _ := readRec(req)
		ids, _ := x["stream_ids"].([]any)
		want := map[string]bool{}
		for _, i := range ids {
			want[str(i)] = true
		}
		counts := map[string]int{}
		r.mu.Lock()
		for _, y := range r.recs {
			s := str(y["stream_id"])
			if want[s] && open(y) {
				counts[s]++
			}
		}
		r.mu.Unlock()
		writeJSON(w, 200, map[string]any{"counts": counts})
	case p == "oldest" && req.Method == "POST":
		x, _ := readRec(req)
		uid := str(x["user_id"])
		r.mu.Lock()
		var best rec
		for _, y := range r.recs {
			if !open(y) || str(y["user_id"]) != uid || uid == "" {
				continue
			}
			if best == nil || intv(y["date_start"]) < intv(best["date_start"]) {
				best = y
			}
		}
		if best != nil {
			best = r.copyOf(best)
		}
		r.mu.Unlock()
		if best == nil {
			writeJSON(w, 404, map[string]any{"error": "NOT_FOUND"})
			return
		}
		writeJSON(w, 200, best)
	case p == "seed" && req.Method == "POST":
		x, ok := readRec(req)
		if !ok {
			writeJSON(w, 400, map[string]any{"error": "BAD_REQUEST"})
			return
		}
		list, _ := x["records"].([]any)
		r.mu.Lock()
		if x["reset"] == true {
			r.recs = map[string]rec{}
			r.touched = map[string]time.Time{}
			r.ended = map[string]time.Time{}
		}
		n := 0
		for _, e := range list {
			y, ok := e.(map[string]any)
			u := str(y["uuid"])
			if !ok || !validConnUUID(u) {
				continue
			}
			r.recs[u] = rec(y)
			r.seen[u] = time.Now()
			if !open(rec(y)) {
				r.ended[u] = time.Now()
			}
			n++
		}
		r.dirty = true
		r.mu.Unlock()
		writeJSON(w, 200, map[string]any{"seeded": n})
	default:
		uuid, sub, _ := strings.Cut(p, "/")
		if !validConnUUID(uuid) {
			writeJSON(w, 400, map[string]any{"error": "BAD_REQUEST"})
			return
		}
		switch {
		case sub == "" && req.Method == "GET":
			r.mu.Lock()
			y, ok := r.recs[uuid]
			if ok {
				y = r.copyOf(y)
			}
			r.mu.Unlock()
			if !ok {
				writeJSON(w, 404, map[string]any{"error": "NOT_FOUND"})
				return
			}
			writeJSON(w, 200, y)
		case sub == "" && req.Method == "PUT":
			x, ok := readRec(req)
			if !ok {
				writeJSON(w, 400, map[string]any{"error": "BAD_REQUEST"})
				return
			}
			if reason := r.admit(uuid, req.Header.Get("X-XCVM-Admission"), x, arrived); reason != "" {
				writeJSON(w, 403, map[string]any{"admit": false, "reason": reason})
				return
			}
			if err := r.put(uuid, x); err != nil {
				writeJSON(w, 503, map[string]any{"error": "SPOOL"})
				return
			}
			writeJSON(w, 200, x)
		case sub == "" && req.Method == "DELETE":
			if err := r.remove(uuid, "conn.remove"); err != nil {
				writeJSON(w, 503, map[string]any{"error": "SPOOL"})
				return
			}
			w.WriteHeader(204)
		case sub == "touch" && req.Method == "POST":
			x, _ := readRec(req)
			r.mu.Lock()
			y, ok := r.recs[uuid]
			if ok {
				y = r.copyOf(y)
			}
			r.mu.Unlock()
			if !ok {
				writeJSON(w, 404, map[string]any{"error": "NOT_FOUND"})
				return
			}
			y["hls_last_read"] = x["hls_last_read"]
			if err := r.put(uuid, y); err != nil {
				writeJSON(w, 503, map[string]any{"error": "SPOOL"})
				return
			}
			writeJSON(w, 200, y)
		case sub == "close" && req.Method == "POST":
			x, _ := readRec(req)
			r.Close(uuid, x["remove"] == true)
			w.WriteHeader(204)
		default:
			writeJSON(w, 404, map[string]any{"error": "NOT_FOUND"})
		}
	}
}

func (r *Registry) sorted() []rec {
	keys := make([]string, 0, len(r.recs))
	for k := range r.recs {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	out := make([]rec, len(keys))
	for i, k := range keys {
		out[i] = r.recs[k]
	}
	return out
}

// ── the fanout's viewers ───────────────────────────────────────────────

// fanoutClient is built once and reused. open-0.2.5: before, each call made a
// new Transport, whose idle keep-alive connection was never closed: one leaked
// unix socket per reconcile pass (1 s), ~85 MB an hour on the agent and the
// same again on the fanout.
func (r *Registry) fanoutClient() *http.Client {
	r.fcOnce.Do(func() {
		sock := r.a.Home + "bin/xc_fanout/sockets/control.sock"
		r.fc = &http.Client{Timeout: 3 * time.Second, Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				var d net.Dialer
				return d.DialContext(ctx, "unix", sock)
			},
			MaxIdleConns:        2,
			MaxIdleConnsPerHost: 2,
			IdleConnTimeout:     30 * time.Second,
		}}
	})
	return r.fc
}

func (r *Registry) fanoutViewers() (map[string]bool, error) {
	res, err := r.fanoutClient().Get("http://fanout/connections")
	if err != nil {
		return nil, err
	}
	defer res.Body.Close()
	if res.StatusCode != 200 {
		return nil, fmt.Errorf("fanout: %d", res.StatusCode)
	}
	var list []string
	err = json.NewDecoder(res.Body).Decode(&list)
	io.Copy(io.Discard, res.Body) // drain so the connection is reused
	if err != nil {
		return nil, err
	}
	out := map[string]bool{}
	for _, u := range list {
		out[u] = true
	}
	return out, nil
}

// DropFanout ends a daemon viewer (conn.drop): 204 dropped, 404 not here.
func (r *Registry) DropFanout(uuid string) (bool, error) {
	req, _ := http.NewRequest("DELETE", "http://fanout/connections/"+uuid, nil)
	res, err := r.fanoutClient().Do(req)
	if err != nil {
		return false, err
	}
	res.Body.Close()
	return res.StatusCode == 204, nil
}

// reconcile closes the open, non-HLS, pid-0 records the fanout no longer
// serves (the TS closes no PHP worker sees), as P0 conn.close.
func (r *Registry) reconcile() {
	have, err := r.fanoutViewers()
	if err != nil {
		return
	}
	now := time.Now()
	var gone []string
	r.mu.Lock()
	for u, y := range r.recs {
		if have[u] {
			r.seen[u] = now
			r.fseen[u] = true
			delete(r.misses, u)
			continue
		}
		if !open(y) || intv(y["pid"]) != 0 || str(y["container"]) == "hls" {
			continue
		}
		if r.fseen[u] {
			// Reported before, gone now: the viewer left (or the fanout restarted,
			// which ends its viewers too).
			r.misses[u]++
			if r.misses[u] >= fanoutMisses {
				gone = append(gone, u)
			}
		} else if now.Sub(r.seen[u]) > fanoutGrace {
			gone = append(gone, u)
		}
	}
	// Forget the bookkeeping of records that are gone or no longer open.
	for u := range r.fseen {
		if y, ok := r.recs[u]; !ok || !open(y) {
			delete(r.fseen, u)
			delete(r.misses, u)
		}
	}
	r.mu.Unlock()
	for _, u := range gone {
		if err := r.remove(u, "conn.close"); err != nil {
			return
		}
	}
}

// reapHLS ends the open HLS viewers whose playlist requests stopped hlsStale
// ago: P0 conn.close to MAIN, and the record is kept here, ended, so a
// late playlist request is not resumed; prune drops it after endedKeep).
func (r *Registry) reapHLS(now time.Time) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.hls == nil {
		r.hls = map[string]hlsMark{}
	}
	for u, y := range r.recs {
		if str(y["container"]) != "hls" || !open(y) {
			delete(r.hls, u)
			continue
		}
		v := str(y["hls_last_read"])
		m, ok := r.hls[u]
		if !ok || m.last != v {
			r.hls[u] = hlsMark{last: v, at: now}
			continue
		}
		if now.Sub(m.at) < hlsStale {
			continue
		}
		// conn.close, as reconcile sends for a TS viewer: MAIN closes its row if
		// it is still open and ignores a uuid it already ended (its own 30 s rule).
		if err := r.spool(map[string]any{"type": "conn.close", "d": map[string]any{"uuid": u}}); err != nil {
			return
		}
		x := rec{}
		for k, val := range y {
			x[k] = val
		}
		x["hls_end"] = 1
		r.recs[u] = x
		r.ended[u] = now
		delete(r.hls, u)
		r.dirty = true
		log.Printf("registry: HLS viewer %s ended (no playlist request for %s)", u, hlsStale)
	}
	for u := range r.hls {
		if _, ok := r.recs[u]; !ok {
			delete(r.hls, u)
		}
	}
}

// prune drops records ended for longer than endedKeep. No event: MAIN has
// already closed them, and deleted its own row after the same 300 s.
func (r *Registry) prune(now time.Time) int {
	r.mu.Lock()
	defer r.mu.Unlock()
	n := 0
	for u, at := range r.ended {
		x, ok := r.recs[u]
		if !ok || open(x) {
			delete(r.ended, u)
			continue
		}
		if now.Sub(at) >= endedKeep {
			delete(r.recs, u)
			delete(r.touched, u)
			delete(r.seen, u)
			delete(r.ended, u)
			n++
		}
	}
	if n > 0 {
		r.dirty = true
	}
	return n
}

func (r *Registry) Run() {
	go r.saver()
	for i := 0; ; i++ {
		time.Sleep(reconcileEvery)
		if r.a.ready() && r.a.flowOn(FlowConnections) {
			r.reconcile()
			r.reapHLS(time.Now())
		}
		if i%60 == 0 {
			if n := r.prune(time.Now()); n > 0 {
				log.Printf("registry: %d ended record(s) dropped", n)
			}
		}
	}
}

// ── snapshots ──────────────────────────────────────────────────────────

// Snapshot sends the whole registry (want_conn_snapshot).
func (r *Registry) Snapshot() {
	if !r.snapMu.TryLock() {
		return
	}
	defer r.snapMu.Unlock()
	r.mu.Lock()
	all := r.sorted()
	cp := make([]rec, len(all))
	for i, y := range all {
		cp[i] = r.copyOf(y)
	}
	r.mu.Unlock()
	id := hex.EncodeToString(cc.Rand(8))
	chunks := (len(cp) + 999) / 1000
	if chunks == 0 {
		chunks = 1
	}
	if chunks > 50 {
		log.Printf("registry: %d records, too many for a snapshot", len(cp))
		return
	}
	for i := 0; i < chunks; i++ {
		end := (i + 1) * 1000
		if end > len(cp) {
			end = len(cp)
		}
		part := cp[i*1000 : end]
		if part == nil {
			part = []rec{}
		}
		if _, err := r.a.Call("conn_snapshot", map[string]any{"snap_id": id, "seq": i, "last": i == chunks-1, "records": part}, 30*time.Second); err != nil {
			log.Printf("registry snapshot: %v", err)
			return
		}
	}
	log.Printf("registry snapshot sent: %d records", len(cp))
}

// DropLine ends every open viewer of a line here (conn.drop_line).
func (r *Registry) DropLine(line int64) (bool, string) {
	if line <= 0 {
		return false, "bad line"
	}
	r.mu.Lock()
	var hit []rec
	for _, y := range r.recs {
		if open(y) && intv(y["user_id"]) == line {
			hit = append(hit, r.copyOf(y))
		}
	}
	r.mu.Unlock()
	n := 0
	for _, y := range hit {
		u := str(y["uuid"])
		if pid := intv(y["pid"]); pid > 0 {
			if b, err := os.ReadFile(fmt.Sprintf("/proc/%d/cmdline", pid)); err == nil && strings.HasPrefix(string(b), "php-fpm: pool xc_vm") {
				_ = syscall.Kill(int(pid), syscall.SIGKILL)
			}
		} else {
			_, _ = r.DropFanout(u)
		}
		r.Close(u, true)
		n++
	}
	return true, fmt.Sprintf(`{"result":true,"dropped":%d}`, n)
}
