package agent

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"xcdm/xc_agent/internal/cc"
)

// ExitStopped: MAIN stopped the node (run.sh writes `stopped` and quits).
const ExitStopped = 3

var uuidRe = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

// Features the agent says at hello (cluster_nodes.features). Only what it does.
var Features = []string{"config_changed", "streams"}

func base32(b []byte) string {
	const a = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"
	var bits strings.Builder
	for _, c := range b {
		fmt.Fprintf(&bits, "%08b", c)
	}
	s := bits.String()
	var out strings.Builder
	for i := 0; i < len(s); i += 5 {
		ch := s[i:min(i+5, len(s))]
		for len(ch) < 5 {
			ch += "0"
		}
		v := 0
		for _, c := range ch {
			v = v*2 + int(c-'0')
		}
		out.WriteByte(a[v])
	}
	return out.String()
}

// SAS is EnrolmentService::sas.
func SAS(uuid string, signPub, boxPub []byte) string {
	h := cc.Sha(append(append([]byte(uuid), signPub...), boxPub...))
	e := base32(h[:15])
	parts := []string{}
	for i := 0; i < len(e); i += 4 {
		parts = append(parts, e[i:min(i+4, len(e))])
	}
	return strings.Join(parts, "-")
}

// Keygen makes the node's keys and its first per-epoch key; prints the publics.
func Keygen(statePath, uuid string, out io.Writer) error {
	if !uuidRe.MatchString(uuid) {
		return errors.New("bad uuid")
	}
	if err := os.MkdirAll(filepath.Dir(statePath), 0o700); err != nil {
		return err
	}
	pub, sk, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return err
	}
	boxSk := cc.Rand(32)
	boxPub, _ := cc.X25519Pub(boxSk)
	ephSk := cc.Rand(32)
	ephPub, _ := cc.X25519Pub(ephSk)
	s := NewState(statePath)
	s.NodeUUID = uuid
	s.NodeSignSk, s.NodeSignPub = b64(sk), b64(pub)
	s.NodeBoxSk, s.NodeBoxPub = b64(boxSk), b64(boxPub)
	s.PendingEph = b64(ephSk)
	s.InstanceID = hex.EncodeToString(cc.Rand(16))
	if err := s.Save(); err != nil {
		return err
	}
	doc, _ := json.Marshal(map[string]any{"node_uuid": uuid, "sign_pub": hex.EncodeToString(pub), "box_pub": hex.EncodeToString(boxPub),
		"eph_pub": hex.EncodeToString(ephPub), "sas": SAS(uuid, pub, boxPub)})
	fmt.Fprintln(out, string(doc))
	return nil
}

// Probe checks MAIN's signed health with the panel key from SSH.
func Probe(panelHex string, urls []string, out io.Writer) error {
	pub, err := hex.DecodeString(panelHex)
	if err != nil || len(pub) != 32 {
		return errors.New("bad panel key")
	}
	c := NewClient()
	for _, u := range urls {
		doc, _, err := c.Signed([]string{u}, "health", "", "hlt", pub)
		if err != nil {
			continue
		}
		if doc["typ"] == "xcvm-health" && doc["panel_sign_pub"] == base64.StdEncoding.EncodeToString(pub) {
			fmt.Fprintf(out, "OK %s\n", u)
			return nil
		}
	}
	return fmt.Errorf("no signed health at %s", strings.Join(urls, ", "))
}

type installDoc struct {
	ServerID     int64    `json:"server_id"`
	PanelSignPub string   `json:"panel_sign_pub"`
	PanelBoxPub  string   `json:"panel_box_pub"`
	MainURLs     []string `json:"main_urls"`
	PolicyVer    int64    `json:"policy_ver"`
	Epoch        int64    `json:"epoch"`
	TokenSealed  string   `json:"token_sealed"`
	Lease        *Lease   `json:"lease"`
}

// Install opens the first token, checks it, and saves the node's state.
func Install(statePath string, in io.Reader, out io.Writer) error {
	s, err := LoadState(statePath)
	if err != nil {
		return fmt.Errorf("no keys (keygen first): %w", err)
	}
	var d installDoc
	if err := json.NewDecoder(io.LimitReader(in, 1<<20)).Decode(&d); err != nil {
		return errors.New("bad install document")
	}
	panel, err := unb64(d.PanelSignPub, 32)
	if err != nil {
		return err
	}
	if _, err := unb64(d.PanelBoxPub, 32); err != nil {
		return err
	}
	eph, err := unb64(s.PendingEph, 32)
	if err != nil {
		return errors.New("no per-epoch key")
	}
	sealed, err := base64.StdEncoding.DecodeString(d.TokenSealed)
	if err != nil {
		return errors.New("bad token")
	}
	doc, t, err := cc.OpenToken(sealed, eph, panel, s.NodeUUID)
	if err != nil {
		return err
	}
	if doc.ServerID != d.ServerID || doc.Epoch != 1 || d.Epoch != 1 || len(d.MainURLs) == 0 {
		return errors.New("token is not this node's first")
	}
	s.ServerID, s.PanelSignPub, s.PanelBoxPub = d.ServerID, d.PanelSignPub, d.PanelBoxPub
	s.MainURLs, s.PolicyVer, s.Gen = d.MainURLs, d.PolicyVer, doc.Gen
	s.Epochs = nil
	s.keep(Epoch{Epoch: 1, T: hex.EncodeToString(t), Nbf: doc.Nbf, Exp: doc.Exp, RefreshAt: doc.RefreshAt})
	s.Current, s.PendingEph, s.Enrolled = 1, "", false
	if d.Lease != nil && verifyLease(panel, d.Lease) {
		s.Lease = d.Lease
	}
	if err := s.Save(); err != nil {
		return err
	}
	fmt.Fprintln(out, "OK")
	return nil
}

// verifyLease checks a lease's panel signature (`lea`) and notes its iat.
func verifyLease(panel []byte, l *Lease) bool {
	p, err1 := base64.StdEncoding.DecodeString(l.Payload)
	sig, err2 := base64.StdEncoding.DecodeString(l.Sig)
	if err1 != nil || err2 != nil || !cc.PanelVerify(panel, "lea", p, sig) {
		return false
	}
	var doc map[string]any
	if json.Unmarshal(p, &doc) == nil {
		if v, ok := doc["iat"].(float64); ok {
			l.Iat = int64(v)
		}
	}
	return true
}

// ── run ────────────────────────────────────────────────────────────────

type Agent struct {
	S       *State
	C       *Client
	Dir     string // config/cluster/
	Home    string // /home/xc_vm/
	Sampler *Sampler
	bootID  string
	mu      sync.Mutex
	stop    chan int
	lastOK  time.Time
	hb      time.Duration
	Out     *Outbox
	Rep     *Replica
	Reg     *Registry
	DP      *DataPlane
	helloed atomic.Bool

	// Stand-down (open-0.2.2): MAIN's cluster API answers DISABLED (the
	// admin switched it off). After StandDownAfter of that, a node that
	// still holds MAIN's database credentials writes flows.json as mode 0,
	// so its PHP works the legacy way until MAIN answers again.
	disabledSince time.Time
	standDown     atomic.Bool
}

// StandDownAfter: how long MAIN's DISABLED lasts before the node stands down.
var StandDownAfter = 60 * time.Second

// isDisabled: MAIN's cluster API is switched off (503 DISABLED).
func isDisabled(err error) bool {
	var d *Denial
	return errors.As(err, &d) && d.Reason == "DISABLED"
}

// hasDBCredentials: the node's config.ini still holds MAIN's database
// password (no strip_credentials yet), so the legacy path can run.
func hasDBCredentials(home string) bool {
	b, err := os.ReadFile(home + "config/config.ini")
	if err != nil {
		return false
	}
	for _, l := range strings.Split(string(b), "\n") {
		k, v, ok := strings.Cut(l, "=")
		if ok && strings.TrimSpace(k) == "password" {
			v = strings.Trim(strings.TrimSpace(v), "\"'")
			return v != ""
		}
	}
	return false
}

// noteDisabled counts MAIN's DISABLED answers and stands the node down once
// they have lasted StandDownAfter.
func (a *Agent) noteDisabled() {
	if a.disabledSince.IsZero() {
		a.disabledSince = time.Now()
	}
	if a.standDown.Load() || time.Since(a.disabledSince) < StandDownAfter {
		return
	}
	if !hasDBCredentials(a.Home) {
		log.Printf("stand-down: MAIN's cluster API is off, but this node holds no database credentials: it stays in mode %d", a.S.Mode)
		a.disabledSince = time.Now() // say it again after another StandDownAfter
		return
	}
	a.standDown.Store(true)
	a.writeFlows()
	log.Printf("stand-down: MAIN's cluster API is off: the node works the legacy way (flows.json mode 0) until MAIN answers again")
}

// clearDisabled: MAIN answered; a stood-down node takes its mode back.
func (a *Agent) clearDisabled() {
	a.disabledSince = time.Time{}
	if a.standDown.Swap(false) {
		a.writeFlows()
		log.Printf("stand-down over: MAIN's cluster API answers again: back to mode %d", a.S.Mode)
	}
}

// ready: enrolled, and MAIN said hello with the lanes' cursors.
func (a *Agent) ready() bool { return a.helloed.Load() }

func NewAgent(statePath string) (*Agent, error) {
	s, err := LoadState(statePath)
	if err != nil {
		return nil, err
	}
	if s.NodeUUID == "" || len(s.Epochs) == 0 {
		return nil, errors.New("not enrolled")
	}
	dir := filepath.Dir(statePath) + "/"
	home := filepath.Clean(filepath.Join(dir, "../..")) + "/"
	b, _ := os.ReadFile("/proc/sys/kernel/random/boot_id")
	return &Agent{S: s, C: NewClient(), Dir: dir, Home: home, bootID: strings.TrimSpace(string(b)),
		Sampler: &Sampler{Home: home, LocalJSON: dir + "local.json"}, stop: make(chan int, 1), hb: 2 * time.Second}, nil
}

func (a *Agent) session() (*Session, error) {
	a.S.mu.Lock()
	defer a.S.mu.Unlock()
	e := a.S.epoch(a.S.Current)
	if e == nil {
		return nil, errNoToken
	}
	t, err := hex.DecodeString(e.T)
	if err != nil {
		return nil, err
	}
	sk, err := a.S.SignKey()
	if err != nil {
		return nil, err
	}
	panel, err := a.S.PanelSign()
	if err != nil {
		return nil, err
	}
	return &Session{Node: a.S.NodeUUID, Epoch: e.Epoch, Keys: cc.SessionKeys(t), SignKey: sk, Panel: panel}, nil
}

// Call is a session op with the node's current token.
func (a *Agent) Call(op string, payload any, timeout time.Duration) (map[string]any, error) {
	s, err := a.session()
	if err != nil {
		return nil, err
	}
	a.S.mu.Lock()
	urls := append([]string{}, a.S.MainURLs...)
	a.S.mu.Unlock()
	return a.C.Call(urls, s, op, payload, timeout)
}

func (a *Agent) identity() map[string]any {
	return map[string]any{"instance_id": a.S.InstanceID, "boot_id": a.bootID, "agent_version": Version}
}

func archName() string {
	switch runtime.GOARCH {
	case "amd64":
		return "amd64"
	case "arm64":
		return "arm64"
	}
	return runtime.GOARCH
}

// adopt takes MAIN's view of the node from a reply.
func (a *Agent) adopt(doc map[string]any) {
	a.S.mu.Lock()
	oldFlows := a.S.Flows
	if v, ok := doc["state"].(string); ok {
		a.S.NodeState = v
	}
	if v, ok := num(doc["mode"]); ok {
		a.S.Mode = v
	}
	if v, ok := num(doc["flows"]); ok {
		a.S.Flows = v
	}
	if v, ok := num(doc["gen"]); ok {
		a.S.Gen = v
	}
	if p, ok := doc["policy"].(map[string]any); ok {
		ver, _ := num(p["policy_ver"])
		if ver >= a.S.PolicyVer {
			var urls []string
			if l, ok := p["main_urls"].([]any); ok {
				for _, u := range l {
					if s, ok := u.(string); ok && (strings.HasPrefix(s, "http://") || strings.HasPrefix(s, "https://")) {
						urls = append(urls, s)
					}
				}
			}
			if len(urls) > 0 {
				a.S.MainURLs = urls
				// The plain-HTTP fallback is the policy's plain URLs: a URL MAIN
				// no longer lists (an old MAIN, dropped with cluster:endpoint)
				// leaves it, so a re-key never reaches a stand-by panel that
				// still answers (2026-12-26). A policy with no plain URL
				// (https_required) keeps those known, the way back over HTTP.
				var plain []string
				for _, u := range urls {
					if strings.HasPrefix(u, "http://") {
						plain = append(plain, u)
					}
				}
				if len(plain) > 0 {
					a.S.PlainURLs = plain
				}
			}
			a.S.PolicyVer = ver
			a.S.Transport, _ = p["transport"].(string)
			if hb, ok := num(p["heartbeat_sec"]); ok && hb >= 1 && hb <= 3 {
				a.S.HeartbeatSec = hb
				a.hb = time.Duration(hb) * time.Second
			}
		}
	}
	newFlows := a.S.Flows
	a.S.mu.Unlock()
	if a.Reg != nil {
		a.Reg.Policy(doc["offline_admission"])
	}
	_ = a.S.Save()
	if a.Rep != nil && oldFlows != newFlows {
		a.Rep.FlowsChanged(oldFlows, newFlows)
	}
	a.writeFlows()
}

func contains(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

// writeFlows is config/cluster/flows.json: what PHP's NodeFlows reads.
func (a *Agent) writeFlows() {
	a.S.mu.Lock()
	mode, flows, state := a.S.Mode, a.S.Flows, a.S.NodeState
	if a.standDown.Load() {
		// Every flow off, as a legacy node: NodeFlows then runs the PHP paths.
		mode, flows, state = 0, 0, "standby"
	}
	doc, _ := json.Marshal(map[string]any{"mode": mode, "flows": flows, "state": state, "stand_down": a.standDown.Load(), "features": a.featuresLocked(),
		"node_uuid": a.S.NodeUUID, "server_id": a.S.ServerID, "agent_version": Version, "at": time.Now().Unix()})
	a.S.mu.Unlock()
	_ = WriteAtomic(a.Dir+"flows.json", doc, 0o640)
}

func (a *Agent) touchReached() {
	p := a.Dir + "reached"
	now := time.Now()
	if os.Chtimes(p, now, now) != nil {
		_ = os.WriteFile(p, nil, 0o640)
	}
}

// fatal reasons stop the node until it is enrolled again.
func stopping(err error) bool {
	var d *Denial
	if errors.As(err, &d) {
		switch d.Reason {
		case "NODE_REVOKED", "UNKNOWN_NODE", "ENROL_EXPIRED":
			return true
		}
	}
	return false
}

// errNoToken: the state names no token the agent holds. Only a re-key gets
// out of it: without a token no request reaches MAIN, so no TOKEN_EXPIRED
// would ever come back to start one (2026-12-26: DE 2 sat 10 hours so).
var errNoToken = errors.New("no token")

func needsRekey(err error) bool {
	if errors.Is(err, errNoToken) {
		return true
	}
	var d *Denial
	return errors.As(err, &d) && (d.Reason == "TOKEN_EXPIRED" || d.Reason == "LICENCE_INVALID")
}

// refresh asks the next epoch's token for a new per-epoch key.
func (a *Agent) refresh() error {
	ephSk := cc.Rand(32)
	ephPub, _ := cc.X25519Pub(ephSk)
	doc, err := a.Call("token_refresh", map[string]any{"eph_pub": b64(ephPub)}, 20*time.Second)
	if err != nil {
		return err
	}
	return a.takeToken(doc, ephSk, false)
}

// takeToken opens a token reply and makes it current. A re-key's token
// replaces every epoch held (as MAIN drops all the node's other epochs on a
// re-key), whatever its number: keep() alone ranks by number, so a re-keyed
// epoch lower than those held (a MAIN whose count is behind) was dropped while
// becoming current, leaving the agent with no token.
func (a *Agent) takeToken(doc map[string]any, ephSk []byte, rekeyed bool) error {
	sealed, ok := b64dec(doc["token_sealed"])
	if !ok {
		return errors.New("no token in reply")
	}
	panel, _ := a.S.PanelSign()
	td, t, err := cc.OpenToken(sealed, ephSk, panel, a.S.NodeUUID)
	if err != nil {
		return err
	}
	if td.ServerID != a.S.ServerID {
		return errors.New("token names another server")
	}
	a.S.mu.Lock()
	a.S.takeEpoch(Epoch{Epoch: td.Epoch, T: hex.EncodeToString(t), Nbf: td.Nbf, Exp: td.Exp, RefreshAt: td.RefreshAt}, rekeyed)
	a.S.Gen = td.Gen
	if lm, ok := doc["lease"].(map[string]any); ok {
		l := &Lease{}
		l.Payload, _ = lm["payload"].(string)
		l.Sig, _ = lm["sig"].(string)
		l.Exp, _ = num(lm["exp"])
		if verifyLease(panel, l) && (a.S.Lease == nil || l.Iat >= a.S.Lease.Iat) {
			a.S.Lease = l
		}
	}
	a.S.mu.Unlock()
	log.Printf("token: epoch %d, expires %s", td.Epoch, time.Unix(td.Exp, 0).UTC().Format(time.RFC3339))
	return a.S.Save()
}

func (a *Agent) rekey() error {
	ephSk := cc.Rand(32)
	ephPub, _ := cc.X25519Pub(ephSk)
	sk, err := a.S.SignKey()
	if err != nil {
		return err
	}
	panel, _ := a.S.PanelSign()
	box, err := a.S.PanelBox()
	if err != nil {
		return err
	}
	p := a.identity()
	p["eph_pub"] = b64(ephPub)
	a.S.mu.Lock()
	urls := append(append([]string{}, a.S.MainURLs...), a.S.PlainURLs...)
	a.S.mu.Unlock()
	doc, err := a.C.Rekey(urls, a.S.NodeUUID, sk, panel, box, p)
	if err != nil {
		return err
	}
	log.Printf("re-keyed")
	return a.takeToken(doc, ephSk, true)
}

func (a *Agent) hello() error {
	p := a.identity()
	p["features"] = a.features()
	p["arch"] = archName()
	a.S.mu.Lock()
	p["policy_ver"] = a.S.PolicyVer
	a.S.mu.Unlock()
	doc, err := a.Call("hello", p, 20*time.Second)
	if err != nil {
		return err
	}
	a.adopt(doc)
	if c, ok := doc["cursors"].(map[string]any); ok && a.Out != nil {
		a.Out.Cursors(c)
	}
	a.helloed.Store(true)
	log.Printf("hello: state %v mode %v flows %v", doc["state"], doc["mode"], doc["flows"])
	return nil
}

func (a *Agent) enrolComplete() error {
	doc, err := a.Call("enrol_complete", a.identity(), 20*time.Second)
	if err != nil {
		return err
	}
	a.S.mu.Lock()
	a.S.Enrolled = true
	a.S.mu.Unlock()
	a.adopt(doc)
	log.Printf("enrolment complete")
	return nil
}

func (a *Agent) heartbeat() error {
	a.S.mu.Lock()
	ver := a.S.PolicyVer
	a.S.mu.Unlock()
	p := map[string]any{"local_ms": time.Now().UnixMilli(), "policy_ver": ver, "telemetry": a.Sampler.Sample(), "root_ready": rootReady(a.S.NodeUUID)}
	if a.Reg != nil && a.flowOn(FlowConnections) {
		p["conn_digest"] = a.Reg.DigestNow()
	}
	if b, err := os.ReadFile(a.Dir + "audit.json"); err == nil && len(b) < 64<<10 {
		var au map[string]any
		if json.Unmarshal(b, &au) == nil {
			p["audit"] = au
		}
	}
	if a.Out != nil {
		lanes := map[string]any{}
		for _, l := range a.Out.Status() {
			m := l.(map[string]any)
			lanes[m["name"].(string)] = m
		}
		p["lanes"] = lanes
	}
	doc, err := a.Call("heartbeat", p, 15*time.Second)
	if err != nil {
		return err
	}
	pv, _ := num(doc["policy_ver"])
	if doc["want_conn_snapshot"] == true && a.Reg != nil {
		go a.Reg.Snapshot()
	}
	a.adopt(doc)
	a.touchReached()
	a.lastOK = time.Now()
	a.writeLeaseState()
	if pv > ver {
		return a.hello()
	}
	return nil
}

// rootReady: root's own pin of the panel key is in place (/etc/xc_vm/cluster).
func rootReady(node string) bool {
	b, err := os.ReadFile("/etc/xc_vm/cluster/node")
	_, err2 := os.Stat("/etc/xc_vm/cluster/main_sign.pub")
	return err == nil && err2 == nil && strings.TrimSpace(string(b)) == node
}

// Run is the agent's life: enrol, hello, heartbeats, tokens. It returns the
// process exit code.
func (a *Agent) Run() int {
	a.Out = NewOutbox(a)
	a.Rep = NewReplica(a)
	a.Reg = NewRegistry(a)
	a.DP = NewDataPlane(a)
	go a.DP.Serve()
	time.Sleep(300 * time.Millisecond)
	go a.Reg.Run()
	go a.Rep.Run()
	go a.serveLocal()
	go a.Out.Run()
	go a.runCommands()
	go a.fenceLoop()
	a.Sampler.Sample()
	backoff := time.Second
	needHello := true
	for {
		var err error
		switch {
		case !a.S.Enrolled:
			err = a.enrolComplete()
		case needHello:
			err = a.hello()
			if err == nil {
				needHello = false
			}
		default:
			if e := a.S.epoch(a.S.Current); e != nil && a.C.NowMs()/1000 >= e.RefreshAt {
				if err = a.refresh(); err != nil {
					log.Printf("refresh: %v", err)
				}
			}
			if err == nil || !needsRekey(err) {
				err = a.heartbeat()
			}
		}
		if err == nil {
			a.clearDisabled()
			backoff = time.Second
			select {
			case code := <-a.stop:
				return code
			case <-time.After(a.hb):
			}
			continue
		}
		if stopping(err) {
			log.Printf("stopped by MAIN: %v", err)
			return ExitStopped
		}
		if needsRekey(err) {
			log.Printf("%v: re-keying", err)
			if rerr := a.rekey(); rerr != nil {
				if stopping(rerr) {
					log.Printf("stopped by MAIN: %v", rerr)
					return ExitStopped
				}
				log.Printf("re-key: %v", rerr)
				time.Sleep(jitter(60 * time.Second))
			}
			needHello = true
			a.helloed.Store(false)
			continue
		}
		if isDisabled(err) {
			a.noteDisabled()
		}
		log.Printf("%v (retry in %s)", err, backoff)
		select {
		case code := <-a.stop:
			return code
		case <-time.After(jitter(backoff)):
		}
		if backoff < 30*time.Second {
			backoff *= 2
		}
	}
}

func jitter(d time.Duration) time.Duration {
	b := cc.Rand(1)
	return d + time.Duration(int64(b[0])*int64(d)/1024)
}

// features: what this agent does, `relay` only while its proxy holds the port.
func (a *Agent) features() []string {
	a.S.mu.Lock()
	defer a.S.mu.Unlock()
	return a.featuresLocked()
}

func (a *Agent) featuresLocked() []string {
	out := append([]string{}, Features...)
	if a.Rep != nil {
		// POST /v1/streams_sync (ReplicaStreamCache::FEATURE_SYNC).
		out = append(out, "streams_sync")
	}
	if a.DP != nil && a.DP.Status()["bound"] == true {
		out = append(out, "relay")
	}
	return out
}

// writeLeaseState is config/cluster/lease_state.json: the lease held and
// MAIN's clock as the agent last vouched for it (NodeLease).
func (a *Agent) writeLeaseState() {
	a.S.mu.Lock()
	var exp int64
	if a.S.Lease != nil {
		exp = a.S.Lease.Exp
	}
	gen := a.S.Gen
	a.S.mu.Unlock()
	now := time.Now().UnixMilli()
	b, _ := json.Marshal(map[string]any{"exp": exp, "gen": gen, "anchor_ms": a.C.NowMs(), "wrote_at_ms": now})
	_ = WriteAtomic(a.Dir+"lease_state.json", b, 0o640)
}
