package agent

import (
	"bytes"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"math/rand"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"xcdm/xc_agent/internal/cc"
)

// The node replica (ADR 0004, Phase 7): whole sections and the blocklist
// through `config`, the R2 streams section through `streams`, stored under
// config/cluster/replica/ as the panel's ReplicaRecords and ReplicaApply
// read them, then `console.php cluster:apply`.

var wholeSections = []string{"settings", "servers", "node", "crontab", "cluster", "secrets", "bouquets", "categories"}

const maxStreamID = 2147483647

type replicaState struct {
	BlocklistSince  int64             `json:"blocklist_since"`
	BlocklistEtag   string            `json:"blocklist_etag"`
	BlocklistDeltas int               `json:"blocklist_deltas"`
	BlocklistFullAt int64             `json:"blocklist_full_at"`
	WholeEtags      map[string]string `json:"whole_etags"`
	StreamsSince    int64             `json:"streams_since"`
	StreamsPass     *streamsPass      `json:"streams_pass,omitempty"`
	StreamsResyncAt int64             `json:"streams_resync_at"`
}

type streamsPass struct {
	Head int64 `json:"head"`
	From int64 `json:"from"`
	// Withheld: a reply of the pass withheld records (the cursor stays).
	Withheld bool `json:"withheld"`
}

type Replica struct {
	a       *Agent
	dir     string
	mu      sync.Mutex
	st      replicaState
	wake    chan struct{}
	applyCh chan struct{}
	// syncMu: one streams sync at a time (the loop, and /v1/streams_sync).
	syncMu  sync.Mutex
	lastErr string
	applied time.Time
}

func NewReplica(a *Agent) *Replica {
	r := &Replica{a: a, dir: a.Dir + "replica/", wake: make(chan struct{}, 1), applyCh: make(chan struct{}, 1)}
	_ = os.MkdirAll(r.dir, 0o700)
	_ = os.MkdirAll(r.dir+"blocklist.d", 0o700)
	if b, err := os.ReadFile(r.dir + "state.json"); err == nil {
		_ = json.Unmarshal(b, &r.st)
	}
	if r.st.WholeEtags == nil {
		r.st.WholeEtags = map[string]string{}
	}
	return r
}

func (r *Replica) save() {
	b, _ := json.Marshal(r.st)
	_ = WriteAtomic(r.dir+"state.json", b, 0o600)
}

// Wake asks for a `config` sync now (config.changed).
func (r *Replica) Wake() {
	select {
	case r.wake <- struct{}{}:
	default:
	}
}

func (r *Replica) Resync() {
	r.mu.Lock()
	r.st.BlocklistSince = 0
	r.st.StreamsResyncAt = 0
	r.save()
	r.mu.Unlock()
	r.Wake()
}

// openRecord opens a sealed replica record and verifies the panel's tag.
func (r *Replica) openRecord(sealed []byte, tag string) ([]byte, error) {
	r.a.S.mu.Lock()
	sk, err1 := unb64(r.a.S.NodeBoxSk, 32)
	panel, err2 := unb64(r.a.S.PanelSignPub, 32)
	node := r.a.S.NodeUUID
	r.a.S.mu.Unlock()
	if err1 != nil || err2 != nil {
		return nil, errors.New("keys")
	}
	body, ok := cc.SealOpen(sk, "replica", []byte(node), sealed)
	if !ok || len(body) < 4 {
		return nil, errors.New("record does not open")
	}
	n := int(binary.BigEndian.Uint32(body))
	if 4+n > len(body) {
		return nil, errors.New("record length")
	}
	if !cc.PanelVerify(panel, tag, body[4:4+n], body[4+n:]) {
		return nil, errors.New("record signature")
	}
	return body[4 : 4+n], nil
}

type repDoc struct {
	V        int             `json:"v"`
	Section  string          `json:"section"`
	Node     string          `json:"node"`
	Gen      int64           `json:"gen"`
	Etag     string          `json:"etag"`
	Seq      *int64          `json:"seq"`
	StreamID int64           `json:"stream_id"`
	Ver      *int64          `json:"ver"`
	Data     json.RawMessage `json:"data"`
}

func (r *Replica) rep(sealed []byte, section string) (*repDoc, error) {
	p, err := r.openRecord(sealed, "rep")
	if err != nil {
		return nil, err
	}
	var d repDoc
	if err := json.Unmarshal(p, &d); err != nil {
		return nil, err
	}
	if d.Section != section || d.Node != r.a.S.NodeUUID || len(d.Etag) != 64 || len(d.Data) == 0 || d.Data[0] != '{' && d.Data[0] != '[' {
		return nil, fmt.Errorf("record is not this node's %s", section)
	}
	return &d, nil
}

// Run polls `config` every minute, and the streams section after it.
func (r *Replica) Run() {
	go r.applier()
	r.verifyStored()
	t := time.NewTimer(2 * time.Second)
	for {
		select {
		case <-t.C:
		case <-r.wake:
		}
		if !r.a.ready() {
			t.Reset(2 * time.Second)
			continue
		}
		{
			if err := r.syncConfig(); err != nil {
				r.lastErr = err.Error()
				log.Printf("replica: %v", err)
			}
			r.syncMu.Lock()
			if err := r.syncStreams(); err != nil {
				log.Printf("replica streams: %v", err)
			}
			r.syncMu.Unlock()
		}
		if !t.Stop() {
			select {
			case <-t.C:
			default:
			}
		}
		t.Reset(time.Duration(55+rand.Intn(10)) * time.Second)
	}
}

// SyncStreamsNow is POST /v1/streams_sync (XC_DM, agent open-0.2.7): a start
// on this node found no record for a stream MAIN assigned a moment ago (the
// start's command raced the streams sync), and the node's PHP asks for the
// streams section now (ReplicaStreamCache::syncMissing), waiting for it. The
// records are written by takeStreams before this returns, so the PHP reads
// them at once; cluster:apply follows as after any sync (kick).
func (r *Replica) SyncStreamsNow() error {
	if !r.a.ready() {
		return errors.New("not ready")
	}
	r.syncMu.Lock()
	defer r.syncMu.Unlock()
	return r.syncStreams()
}

func (r *Replica) kick() {
	select {
	case r.applyCh <- struct{}{}:
	default:
	}
}

// applier runs cluster:apply, debounced 1 s.
func (r *Replica) applier() {
	for range r.applyCh {
		time.Sleep(time.Second)
		select {
		case <-r.applyCh:
		default:
		}
		if err := r.a.apply(); err != nil {
			log.Printf("cluster:apply: %v", err)
		} else {
			r.applied = time.Now()
		}
	}
}

func b64std(s string) ([]byte, error) { return base64.StdEncoding.DecodeString(s) }

// ── whole sections and the blocklist ───────────────────────────────────

func (r *Replica) syncConfig() error {
	for round := 0; round < 20; round++ {
		r.mu.Lock()
		have := map[string]string{"blocklist": r.st.BlocklistEtag}
		for _, s := range wholeSections {
			have[s] = r.st.WholeEtags[s]
		}
		since := r.st.BlocklistSince
		// The daily safety net, or past 1000 deltas: from 0 with the ETag held.
		if r.st.BlocklistDeltas > 1000 || time.Now().Unix()-r.st.BlocklistFullAt > 86400 {
			since = 0
		}
		if _, err := os.Stat(r.dir + "blocklist.rep"); err != nil {
			since = 0
			have["blocklist"] = ""
		}
		r.mu.Unlock()
		doc, err := r.a.Call("config", map[string]any{"blocklist_since": since, "have": have, "parts": true, "blocklist_parts": true}, 60*time.Second)
		if err != nil {
			return err
		}
		changed := false
		more := false
		if bl, ok := doc["blocklist"].(map[string]any); ok {
			c, m, err := r.takeBlocklist(bl, since)
			if err != nil {
				return fmt.Errorf("blocklist: %w", err)
			}
			changed = changed || c
			more = m
		}
		for _, s := range wholeSections {
			part, ok := doc[s].(map[string]any)
			if !ok {
				continue // not served (licence, room): keep what is held
			}
			c, err := r.takeWhole(s, part)
			if err != nil {
				log.Printf("replica %s: %v", s, err)
				continue
			}
			changed = changed || c
		}
		r.mu.Lock()
		r.save()
		r.mu.Unlock()
		if changed {
			r.kick()
		}
		if !more {
			return nil
		}
	}
	return nil
}

// fetchParts joins a staged section's parts into its sealed record.
func (r *Replica) fetchParts(section, etag string, parts int64) ([]byte, error) {
	var b strings.Builder
	for n := int64(0); n < parts; n++ {
		doc, err := r.a.Call("config", map[string]any{"part": map[string]any{"section": section, "etag": etag, "n": n}}, 60*time.Second)
		if err != nil {
			return nil, err
		}
		p, _ := doc["part"].(map[string]any)
		if p == nil || p["gone"] == true {
			return nil, errors.New("staged section gone")
		}
		d, _ := p["data"].(string)
		b.WriteString(d)
	}
	return b64std(b.String())
}

func (r *Replica) takeWhole(name string, part map[string]any) (bool, error) {
	if part["unchanged"] == true {
		return false, nil
	}
	etag, _ := part["etag"].(string)
	var sealed []byte
	switch {
	case part["too_large"] == true:
		parts, ok := num(part["parts"])
		if !ok {
			// Not sent: drop the copy held, keep the ETag (contract).
			_ = removeIfExists(r.dir + name + ".rep")
			_ = removeIfExists(r.dir + name + ".json")
			r.mu.Lock()
			r.st.WholeEtags[name] = etag
			r.mu.Unlock()
			return true, nil
		}
		s, err := r.fetchParts(name, etag, parts)
		if err != nil {
			return false, err
		}
		sealed = s
	default:
		s, ok := part["sealed"].(string)
		if !ok {
			return false, nil
		}
		b, err := b64std(s)
		if err != nil {
			return false, err
		}
		sealed = b
	}
	d, err := r.rep(sealed, name)
	if err != nil {
		return false, err
	}
	if etag != "" && d.Etag != etag {
		return false, errors.New("record's ETag is not the reply's")
	}
	if err := WriteAtomic(r.dir+name+".rep", sealed, 0o600); err != nil {
		return false, err
	}
	js, _ := json.Marshal(map[string]any{"etag": d.Etag, "data": d.Data})
	if err := WriteAtomic(r.dir+name+".json", js, 0o600); err != nil {
		return false, err
	}
	r.mu.Lock()
	r.st.WholeEtags[name] = d.Etag
	r.mu.Unlock()
	log.Printf("replica: %s stored (%s)", name, d.Etag[:12])
	return true, nil
}

type blkDoc struct {
	V      int      `json:"v"`
	Seq    int64    `json:"seq"`
	Add    []string `json:"add"`
	Remove []string `json:"remove"`
}

func (r *Replica) takeBlocklist(bl map[string]any, since int64) (changed bool, more bool, err error) {
	seq, _ := num(bl["seq"])
	more = bl["more"] == true
	if sec, ok := bl["section"].(map[string]any); ok {
		etag, _ := sec["etag"].(string)
		var sealed []byte
		if sec["too_large"] == true {
			parts, ok := num(sec["parts"])
			if !ok {
				return false, false, errors.New("too large, no parts")
			}
			if sealed, err = r.fetchParts("blocklist", etag, parts); err != nil {
				return false, false, err
			}
		} else {
			s, _ := sec["sealed"].(string)
			if sealed, err = b64std(s); err != nil {
				return false, false, err
			}
		}
		d, err := r.rep(sealed, "blocklist")
		if err != nil {
			return false, false, err
		}
		if d.Seq == nil || *d.Seq != seq || d.Etag != etag {
			return false, false, errors.New("section is not the reply's")
		}
		if err := WriteAtomic(r.dir+"blocklist.rep", sealed, 0o600); err != nil {
			return false, false, err
		}
		ents, _ := os.ReadDir(r.dir + "blocklist.d")
		for _, e := range ents {
			_ = os.Remove(r.dir + "blocklist.d/" + e.Name())
		}
		r.mu.Lock()
		r.st.BlocklistSince, r.st.BlocklistEtag, r.st.BlocklistDeltas, r.st.BlocklistFullAt = seq, etag, 0, time.Now().Unix()
		r.mu.Unlock()
		return true, more, r.materialise()
	}
	if s, ok := bl["delta"].(string); ok {
		sealed, err := b64std(s)
		if err != nil {
			return false, false, err
		}
		p, err := r.openRecord(sealed, "blk")
		if err != nil {
			return false, false, err
		}
		var d blkDoc
		if json.Unmarshal(p, &d) != nil || d.Seq != seq || d.Seq <= since {
			return false, false, errors.New("delta is not the reply's")
		}
		if err := WriteAtomic(fmt.Sprintf("%sblocklist.d/%020d.blk", r.dir, d.Seq), sealed, 0o600); err != nil {
			return false, false, err
		}
		r.mu.Lock()
		r.st.BlocklistSince = seq
		r.st.BlocklistDeltas++
		r.mu.Unlock()
		return true, more, r.materialise()
	}
	if bl["unchanged"] == true {
		r.mu.Lock()
		r.st.BlocklistSince, r.st.BlocklistFullAt = seq, time.Now().Unix()
		r.mu.Unlock()
		return false, more, nil
	}
	if seq > since {
		r.mu.Lock()
		r.st.BlocklistSince = seq
		r.mu.Unlock()
	}
	return false, more, nil
}

// materialise writes blocklist.json: the section with its deltas applied.
func (r *Replica) materialise() error {
	sealed, err := os.ReadFile(r.dir + "blocklist.rep")
	if err != nil {
		return err
	}
	d, err := r.rep(sealed, "blocklist")
	if err != nil || d.Seq == nil {
		return errors.New("stored blocklist does not verify")
	}
	var data map[string]json.RawMessage
	if err := json.Unmarshal(d.Data, &data); err != nil {
		return err
	}
	var ips []string
	if raw, ok := data["ip"]; ok {
		_ = json.Unmarshal(raw, &ips)
	}
	set := map[string]bool{}
	for _, ip := range ips {
		set[ip] = true
	}
	seq := *d.Seq
	files, _ := filepath.Glob(r.dir + "blocklist.d/*.blk")
	sort.Strings(files)
	for _, f := range files {
		raw, err := os.ReadFile(f)
		if err != nil {
			return err
		}
		p, err := r.openRecord(raw, "blk")
		if err != nil {
			return err
		}
		var bd blkDoc
		if json.Unmarshal(p, &bd) != nil || bd.Seq <= seq {
			return errors.New("delta out of order")
		}
		for _, ip := range bd.Remove {
			delete(set, ip)
		}
		for _, ip := range bd.Add {
			set[ip] = true
		}
		seq = bd.Seq
	}
	ips = ips[:0]
	for ip := range set {
		ips = append(ips, ip)
	}
	sort.Strings(ips)
	if ips == nil {
		ips = []string{}
	}
	data["ip"], _ = json.Marshal(ips)
	js, _ := json.Marshal(map[string]any{"seq": seq, "etag": d.Etag, "data": data})
	return WriteAtomic(r.dir+"blocklist.json", js, 0o600)
}

// verifyStored drops what no longer verifies with the current keys
// (seventh increment): its ETag is forgotten, so MAIN sends it again.
func (r *Replica) verifyStored() {
	r.mu.Lock()
	defer r.mu.Unlock()
	for _, s := range wholeSections {
		raw, err := os.ReadFile(r.dir + s + ".rep")
		if err != nil {
			continue
		}
		if _, err := r.rep(raw, s); err != nil {
			log.Printf("replica: stored %s does not verify: dropped", s)
			_ = removeIfExists(r.dir + s + ".rep")
			_ = removeIfExists(r.dir + s + ".json")
			delete(r.st.WholeEtags, s)
		}
	}
	if raw, err := os.ReadFile(r.dir + "blocklist.rep"); err == nil {
		if _, err := r.rep(raw, "blocklist"); err != nil {
			_ = removeIfExists(r.dir + "blocklist.rep")
			r.st.BlocklistSince, r.st.BlocklistEtag = 0, ""
		}
	}
	r.save()
}

// ── the R2 streams section ─────────────────────────────────────────────

func (r *Replica) streamsDir() string { return r.dir + "streams/" }

func (r *Replica) writeCursor(since int64) {
	b, _ := json.Marshal(map[string]int64{"since": since})
	_ = WriteAtomic(r.dir+"streams.json", b, 0o600)
}

// FlowsChanged: with STREAMS off the cursor goes to 0 (contract); a change
// of the bit is applied either way.
func (r *Replica) FlowsChanged(old, now int64) {
	if old&FlowStreams == now&FlowStreams {
		return
	}
	if now&FlowStreams == 0 {
		r.mu.Lock()
		r.st.StreamsSince, r.st.StreamsPass = 0, nil
		r.save()
		r.mu.Unlock()
		if _, err := os.Stat(r.dir + "streams.json"); err == nil {
			r.writeCursor(0)
		}
	}
	r.kick()
	r.Wake()
}

type streamEntry struct {
	ID     int64  `json:"id"`
	Ver    int64  `json:"ver"`
	Etag   string `json:"etag"`
	Sealed string `json:"sealed"`
}

// storedEtag reads the etag of streams/<id>.json as stored.
func (r *Replica) heldStreams() map[int64]string {
	out := map[int64]string{}
	ents, _ := os.ReadDir(r.streamsDir())
	for _, e := range ents {
		n := e.Name()
		if strings.HasPrefix(n, ".") || !strings.HasSuffix(n, ".json") {
			continue
		}
		id, err := strconv.ParseInt(strings.TrimSuffix(n, ".json"), 10, 64)
		if err != nil {
			continue
		}
		var d struct {
			Etag string `json:"etag"`
		}
		b, err := os.ReadFile(r.streamsDir() + n)
		if err == nil && json.Unmarshal(b, &d) == nil && len(d.Etag) == 64 {
			out[id] = d.Etag
		}
	}
	return out
}

// takeStreams checks every record of a reply first, then stores them all.
func (r *Replica) takeStreams(doc map[string]any) (int, error) {
	list, _ := doc["streams"].([]any)
	type ready struct {
		e   streamEntry
		raw []byte
		d   *repDoc
	}
	var all []ready
	for _, x := range list {
		b, _ := json.Marshal(x)
		var e streamEntry
		if json.Unmarshal(b, &e) != nil || e.ID < 1 {
			return 0, errors.New("bad entry")
		}
		sealed, err := b64std(e.Sealed)
		if err != nil {
			return 0, err
		}
		d, err := r.rep(sealed, "stream")
		if err != nil || d.StreamID != e.ID || d.Etag != e.Etag || d.Ver == nil {
			return 0, fmt.Errorf("record of stream %d does not verify", e.ID)
		}
		all = append(all, ready{e, sealed, d})
	}
	if err := os.MkdirAll(r.streamsDir(), 0o700); err != nil {
		return 0, err
	}
	n := 0
	for _, x := range all {
		base := r.streamsDir() + strconv.FormatInt(x.e.ID, 10)
		if err := WriteAtomic(base+".rep", x.raw, 0o600); err != nil {
			return n, err
		}
		js, _ := json.Marshal(map[string]any{"etag": x.d.Etag, "ver": *x.d.Ver, "data": x.d.Data})
		if err := WriteAtomic(base+".json", js, 0o600); err != nil {
			return n, err
		}
		if r.a.DP != nil {
			r.a.DP.FromRecord(strconv.FormatInt(x.e.ID, 10), x.d.Data)
		}
		n++
	}
	if rm, ok := doc["removed"].([]any); ok {
		for _, x := range rm {
			if id, ok := num(x); ok && id > 0 {
				base := r.streamsDir() + strconv.FormatInt(id, 10)
				_ = removeIfExists(base + ".json")
				_ = removeIfExists(base + ".rep")
				if r.a.DP != nil {
					r.a.DP.Removed(strconv.FormatInt(id, 10))
				}
				n++
			}
		}
	}
	return n, nil
}

func (r *Replica) syncStreams() error {
	if !r.a.flowOn(FlowStreams) {
		return nil
	}
	r.mu.Lock()
	since := r.st.StreamsSince
	pass := r.st.StreamsPass
	resyncDue := time.Now().Unix() >= r.st.StreamsResyncAt
	r.mu.Unlock()
	if since == 0 || pass != nil {
		return r.walk(true)
	}
	for i := 0; i < 50; i++ {
		ask := map[string]any{"since": since}
		if r.a.DP != nil {
			if t := r.a.DP.Ask(); t != nil {
				ask["tickets"] = t
			}
		}
		doc, err := r.a.Call("streams", ask, 60*time.Second)
		if err != nil {
			return err
		}
		if doc["full"] == true {
			r.mu.Lock()
			r.st.StreamsSince = 0
			r.save()
			r.mu.Unlock()
			return r.walk(true)
		}
		n, err := r.takeStreams(doc)
		if err != nil {
			return err
		}
		if n > 0 {
			r.kick()
		}
		ver, _ := num(doc["ver"])
		if ver > since {
			since = ver
			r.mu.Lock()
			r.st.StreamsSince = ver
			r.save()
			r.mu.Unlock()
			r.writeCursor(ver)
		}
		pages := false
		if t, ok := doc["tickets"].(map[string]any); ok && r.a.DP != nil {
			pages = r.a.DP.Refresh(t)
		}
		if doc["more"] != true && !pages {
			break
		}
	}
	if resyncDue {
		return r.walk(false)
	}
	return nil
}

// walk is a full pass (full=true) or the 5-minute resync over id ranges.
func (r *Replica) walk(full bool) error {
	_ = os.MkdirAll(r.streamsDir(), 0o700)
	r.mu.Lock()
	since := r.st.StreamsSince
	from := int64(0)
	var head int64
	withheld := false
	if full && r.st.StreamsPass != nil {
		from, head, withheld = r.st.StreamsPass.From, r.st.StreamsPass.Head, r.st.StreamsPass.Withheld
	}
	r.mu.Unlock()
	// XC_DM v071: the held records are read once per walk. Each call covers the
	// ids from `from` up, and takeStreams only stores ids of the range just
	// asked, so the map stays right for every later range. Re-reading them per
	// call (one file each) made a walk over 183k VOD records read ~17M files:
	// it ran nearly nonstop and held the delta sync behind it.
	held := r.heldStreams()
	for calls := 0; calls < 10000; calls++ {
		var ids []int64
		for id := range held {
			if id >= from {
				ids = append(ids, id)
			}
		}
		sort.Slice(ids, func(i, j int) bool { return ids[i] < ids[j] })
		to := int64(maxStreamID)
		if len(ids) > 2000 {
			ids = ids[:2000]
			to = ids[len(ids)-1]
		}
		hashes := map[string]string{}
		for _, id := range ids {
			hashes[strconv.FormatInt(id, 10)] = held[id]
		}
		doc, err := r.a.Call("streams", map[string]any{"since": since, "resync": map[string]any{"from": from, "to": to, "hashes": hashes}}, 60*time.Second)
		if err != nil {
			return err
		}
		if head == 0 {
			head, _ = num(doc["head"])
		}
		if _, ok := doc["withheld"]; ok {
			withheld = true
		}
		n, err := r.takeStreams(doc)
		if err != nil {
			return err
		}
		if n > 0 {
			r.kick()
		}
		next, hasNext := num(doc["next"])
		if hasNext {
			from = next
		} else {
			from = to + 1
		}
		if full {
			r.mu.Lock()
			r.st.StreamsPass = &streamsPass{Head: head, From: from, Withheld: withheld}
			r.save()
			r.mu.Unlock()
		}
		if to == maxStreamID && !hasNext {
			break
		}
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if full {
		r.st.StreamsPass = nil
		if !withheld && head > 0 {
			r.st.StreamsSince = head
			r.writeCursor(head)
			r.kick()
		}
	}
	r.st.StreamsResyncAt = time.Now().Unix() + int64(270+rand.Intn(60))
	r.save()
	return nil
}

var _ = bytes.Equal
