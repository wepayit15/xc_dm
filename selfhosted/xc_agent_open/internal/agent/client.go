package agent

import (
	"bytes"
	"crypto/ed25519"
	"crypto/tls"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"xcdm/xc_agent/internal/cc"
)

const Proto = 1

var AgentName = "xc_agent/" + Version

// Version is the open agent's version, reported at hello as agent_version.
var Version = "open-0.2.9"

// Denial is a panel-signed refusal (`den`).
type Denial struct {
	Status int
	Reason string
	Doc    map[string]any
}

func (d *Denial) Error() string {
	// MAIN's detail (the refused check, e.g. why a token is "expired") is in
	// the signed denial: logging it shows the cause the next time a node is
	// refused (2026-12-26: DE 2's token 419 refused with no recorded reason).
	if det, ok := d.Doc["detail"].(string); ok && det != "" {
		return fmt.Sprintf("MAIN refused (%d %s: %s)", d.Status, d.Reason, det)
	}
	return fmt.Sprintf("MAIN refused (%d %s)", d.Status, d.Reason)
}

// TransportError is anything MAIN did not answer with a signed reply.
type TransportError struct{ Err string }

func (e *TransportError) Error() string { return "transport: " + e.Err }

type Client struct {
	HTTP     *http.Client
	offsetMs atomic.Int64
	urlMu    sync.Mutex
	good     string
}

func NewClient() *Client {
	tr := &http.Transport{
		MaxIdleConnsPerHost: 4,
		IdleConnTimeout:     60 * time.Second,
		TLSClientConfig:     &tls.Config{MinVersion: tls.VersionTLS12},
	}
	return &Client{HTTP: &http.Client{Transport: tr, Timeout: 40 * time.Second}}
}

// NowMs is MAIN's clock as the agent last learned it.
func (c *Client) NowMs() int64 { return time.Now().UnixMilli() + c.offsetMs.Load() }

func (c *Client) learnClock(mainMs int64, sentLocal, gotLocal int64) {
	if mainMs <= 0 {
		return
	}
	mid := (sentLocal + gotLocal) / 2
	c.offsetMs.Store(mainMs - mid)
}

func (c *Client) OffsetMs() int64 { return c.offsetMs.Load() }

// urls in the order to try: the last one that answered first.
func (c *Client) urls(list []string) []string {
	c.urlMu.Lock()
	g := c.good
	c.urlMu.Unlock()
	out := []string{}
	if g != "" {
		for _, u := range list {
			if u == g {
				out = append(out, g)
			}
		}
	}
	for _, u := range list {
		if u != g {
			out = append(out, u)
		}
	}
	return out
}

func (c *Client) Good() string { c.urlMu.Lock(); defer c.urlMu.Unlock(); return c.good }

type rawRes struct {
	status int
	h      http.Header
	body   []byte
}

func (c *Client) send(method, base, op, query string, hdr map[string]string, body []byte, timeout time.Duration) (*rawRes, error) {
	u := strings.TrimRight(base, "/") + "/" + op
	if query != "" {
		u += "?" + query
	}
	req, err := http.NewRequest(method, u, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	for k, v := range hdr {
		req.Header.Set(k, v)
	}
	cl := *c.HTTP
	if timeout > 0 {
		cl.Timeout = timeout
	}
	res, err := cl.Do(req)
	if err != nil {
		return nil, err
	}
	defer res.Body.Close()
	b, err := io.ReadAll(io.LimitReader(res.Body, 64<<20))
	if err != nil {
		return nil, err
	}
	return &rawRes{res.StatusCode, res.Header, b}, nil
}

// denial reads a signed refusal; nil when the reply is not one.
func denial(r *rawRes, panelPub []byte, node string, nonce []byte) *Denial {
	sigTxt := r.h.Get("X-XCVM-Panel-Sig")
	if sigTxt == "" {
		return nil
	}
	sig, ok := cc.B64URLDecode(sigTxt)
	if !ok || !cc.PanelVerify(panelPub, "den", r.body, sig) {
		return nil
	}
	var d map[string]any
	if json.Unmarshal(r.body, &d) != nil || d["typ"] != "xcvm-denial" {
		return nil
	}
	if nonce != nil {
		if rn, _ := d["req_nonce"].(string); rn != "" && rn != hex.EncodeToString(nonce) {
			return nil
		}
		if dn, _ := d["node"].(string); dn != "" && dn != node {
			return nil
		}
	}
	reason, _ := d["reason"].(string)
	return &Denial{Status: r.status, Reason: reason, Doc: d}
}

// Signed fetches a panel-signed GET document (health, challenge).
func (c *Client) Signed(urls []string, op, query, tag string, panelPub []byte) (map[string]any, string, error) {
	var last error = &TransportError{"no MAIN URL"}
	for _, base := range c.urls(urls) {
		t0 := time.Now().UnixMilli()
		r, err := c.send("GET", base, op, query, nil, nil, 15*time.Second)
		if err != nil {
			last = &TransportError{err.Error()}
			continue
		}
		t1 := time.Now().UnixMilli()
		if d := denial(r, panelPub, "", nil); d != nil {
			return nil, base, d
		}
		sig, ok := cc.B64URLDecode(r.h.Get("X-XCVM-Panel-Sig"))
		if r.status != 200 || !ok || !cc.PanelVerify(panelPub, tag, r.body, sig) {
			last = &TransportError{fmt.Sprintf("%s at %s: status %d, unsigned or bad signature", op, base, r.status)}
			continue
		}
		var doc map[string]any
		dec := json.NewDecoder(bytes.NewReader(r.body))
		dec.UseNumber()
		if dec.Decode(&doc) != nil {
			last = &TransportError{"bad json"}
			continue
		}
		if ms, ok := num(doc["main_time_ms"]); ok {
			c.learnClock(ms, t0, t1)
		}
		c.urlMu.Lock()
		c.good = base
		c.urlMu.Unlock()
		return doc, base, nil
	}
	return nil, "", last
}

func num(x any) (int64, bool) {
	switch v := x.(type) {
	case json.Number:
		n, err := v.Int64()
		return n, err == nil
	case float64:
		return int64(v), true
	case int64:
		return v, true
	}
	return 0, false
}

// Session is what a session request needs.
type Session struct {
	Node    string
	Epoch   int64
	Keys    cc.Keys
	SignKey ed25519.PrivateKey
	Panel   []byte
}

func (c *Client) headers(node string, epoch int64, ts int64, nonce []byte) map[string]string {
	return map[string]string{
		"X-XCVM-Proto": strconv.Itoa(Proto), "X-XCVM-Agent": AgentName, "X-XCVM-Node": node,
		"X-XCVM-Epoch": strconv.FormatInt(epoch, 10), "X-XCVM-Ts": strconv.FormatInt(ts, 10),
		"X-XCVM-Nonce": hex.EncodeToString(nonce), "Content-Type": "application/octet-stream",
	}
}

// Call runs one session op: BOXed and MAC'd up, MAC-checked and opened down.
func (c *Client) Call(urls []string, s *Session, op string, payload any, timeout time.Duration) (map[string]any, error) {
	plain, err := json.Marshal(payload)
	if err != nil {
		return nil, err
	}
	var last error = &TransportError{"no MAIN URL"}
	for _, base := range c.urls(urls) {
		nonce := cc.Rand(16)
		ts := c.NowMs()
		path := cc.PathPrefix + op
		ctx := cc.RequestCtx(cc.Req{Proto: Proto, Agent: AgentName, Method: "POST", Path: path, ContentType: "application/octet-stream", Node: s.Node, Epoch: uint64(s.Epoch), TsMs: uint64(ts), Nonce: nonce})
		body := cc.Box(s.Keys.EncUp, ctx, plain)
		h := c.headers(s.Node, s.Epoch, ts, nonce)
		h["X-XCVM-Sig"] = hex.EncodeToString(cc.MAC(s.Keys.MacUp, ctx, body))
		h["X-XCVM-Node-Sig"] = hex.EncodeToString(cc.NodeSign(s.SignKey, "request", append(append([]byte{}, ctx...), cc.Sha(body)...)))
		t0 := time.Now().UnixMilli()
		r, err := c.send("POST", base, op, "", h, body, timeout)
		if err != nil {
			last = &TransportError{err.Error()}
			continue
		}
		t1 := time.Now().UnixMilli()
		if r.status != 200 {
			if d := denial(r, s.Panel, s.Node, nonce); d != nil {
				if ms, ok := num(d.Doc["main_time_ms"]); ok && d.Reason == "CLOCK" {
					c.learnClock(ms, t0, t1)
				}
				c.urlMu.Lock()
				c.good = base
				c.urlMu.Unlock()
				return nil, d
			}
			last = &TransportError{fmt.Sprintf("%s at %s: status %d (%s)", op, base, r.status, trunc(r.body))}
			continue
		}
		rts, _ := strconv.ParseInt(r.h.Get("X-XCVM-Ts"), 10, 64)
		rn, err1 := hex.DecodeString(r.h.Get("X-XCVM-Nonce"))
		mac, err2 := hex.DecodeString(r.h.Get("X-XCVM-Sig"))
		if err1 != nil || err2 != nil || len(rn) != 16 {
			last = &TransportError{"reply headers"}
			continue
		}
		rctx := cc.ResponseCtx(ctx, 200, r.h.Get("Content-Type"), uint64(rts), rn)
		if !cc.VerifyMAC(s.Keys.MacDown, rctx, r.body, mac) {
			last = &TransportError{"reply MAC"}
			continue
		}
		out, ok := cc.BoxOpen(s.Keys.EncDown, rctx, r.body)
		if !ok {
			last = &TransportError{"reply BOX"}
			continue
		}
		var doc map[string]any
		dec := json.NewDecoder(bytes.NewReader(out))
		dec.UseNumber()
		if dec.Decode(&doc) != nil {
			last = &TransportError{"reply json"}
			continue
		}
		if ms, ok := num(doc["main_time_ms"]); ok {
			c.learnClock(ms, t0, t1)
		}
		c.urlMu.Lock()
		c.good = base
		c.urlMu.Unlock()
		return doc, nil
	}
	return nil, last
}

func trunc(b []byte) string {
	if len(b) > 160 {
		b = b[:160]
	}
	return string(b)
}

// Rekey runs GET challenge + POST token_rekey; returns the signed `pre` doc.
func (c *Client) Rekey(urls []string, node string, sk ed25519.PrivateKey, panelSign, panelBox []byte, payload map[string]any) (map[string]any, error) {
	ch, _, err := c.Signed(urls, "challenge", "cn="+url.QueryEscape(node), "hlt", panelSign)
	if err != nil {
		return nil, err
	}
	if ch["typ"] != "xcvm-challenge" || ch["cn"] != node {
		return nil, &TransportError{"challenge document"}
	}
	if lic, ok := ch["licence_ok"].(bool); ok && !lic {
		return nil, &Denial{Status: 403, Reason: "LICENCE_INVALID"}
	}
	payload["challenge"] = ch["challenge"]
	plain, _ := json.Marshal(payload)
	var last error
	for _, base := range c.urls(urls) {
		nonce := cc.Rand(16)
		ts := c.NowMs()
		ctx := cc.RequestCtx(cc.Req{Proto: Proto, Agent: AgentName, Method: "POST", Path: cc.PathPrefix + "token_rekey", ContentType: "application/octet-stream", Node: node, Epoch: 0, TsMs: uint64(ts), Nonce: nonce})
		body, err := cc.Seal(panelBox, "rekey", ctx, plain)
		if err != nil {
			return nil, err
		}
		h := c.headers(node, 0, ts, nonce)
		h["X-XCVM-Node-Sig"] = hex.EncodeToString(cc.NodeSign(sk, "request", append(append([]byte{}, ctx...), cc.Sha(body)...)))
		r, err := c.send("POST", base, "token_rekey", "", h, body, 20*time.Second)
		if err != nil {
			last = &TransportError{err.Error()}
			continue
		}
		if r.status != 200 {
			if d := denial(r, panelSign, node, nonce); d != nil {
				return nil, d
			}
			last = &TransportError{fmt.Sprintf("token_rekey: status %d", r.status)}
			continue
		}
		sig, ok := cc.B64URLDecode(r.h.Get("X-XCVM-Panel-Sig"))
		if !ok || !cc.PanelVerify(panelSign, "pre", r.body, sig) {
			last = &TransportError{"re-key reply signature"}
			continue
		}
		var doc map[string]any
		dec := json.NewDecoder(bytes.NewReader(r.body))
		dec.UseNumber()
		if dec.Decode(&doc) != nil || doc["typ"] != "xcvm-rekey" || doc["node"] != node || doc["req_nonce"] != hex.EncodeToString(nonce) {
			last = &TransportError{"re-key reply document"}
			continue
		}
		return doc, nil
	}
	if last == nil {
		last = errors.New("no MAIN URL")
	}
	return nil, last
}

func b64dec(x any) ([]byte, bool) {
	s, ok := x.(string)
	if !ok {
		return nil, false
	}
	b, err := base64.StdEncoding.DecodeString(s)
	return b, err == nil
}
