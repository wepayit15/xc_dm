package agent

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"sync"
)

// Lease is the newest lease MAIN handed the node (LeaseService::wire), as
// PHP's NodeLease reads it from agent.json.
type Lease struct {
	Payload string `json:"payload"`
	Sig     string `json:"sig"`
	Exp     int64  `json:"exp"`
	Iat     int64  `json:"iat,omitempty"`
}

// Epoch is one token the node holds.
type Epoch struct {
	Epoch     int64  `json:"epoch"`
	T         string `json:"t"` // hex, the token value
	Nbf       int64  `json:"nbf"`
	Exp       int64  `json:"exp"`
	RefreshAt int64  `json:"refresh_at"`
}

// State is config/cluster/agent.json. The fields PHP reads keep the panel's
// names and encodings (base64 keys, main_urls, policy_ver, lease, node_uuid).
type State struct {
	NodeUUID     string   `json:"node_uuid"`
	ServerID     int64    `json:"server_id"`
	PanelSignPub string   `json:"panel_sign_pub"`
	PanelBoxPub  string   `json:"panel_box_pub"`
	NodeSignSk   string   `json:"node_sign_sk"`
	NodeSignPub  string   `json:"node_sign_pub"`
	NodeBoxSk    string   `json:"node_box_sk"`
	NodeBoxPub   string   `json:"node_box_pub"`
	MainURLs     []string `json:"main_urls"`
	PlainURLs    []string `json:"plain_urls,omitempty"`
	PolicyVer    int64    `json:"policy_ver"`
	Transport    string   `json:"transport,omitempty"`
	HeartbeatSec int64    `json:"heartbeat_sec,omitempty"`
	InstanceID   string   `json:"instance_id"`
	Enrolled     bool     `json:"enrolled"`
	Current      int64    `json:"epoch"`
	Epochs       []Epoch  `json:"epochs"`
	// PendingEph is a per-epoch key waiting for its token: keygen's (epoch
	// 1), or one a refresh or re-key sent.
	PendingEph string `json:"pending_eph_sk,omitempty"`
	Lease      *Lease `json:"lease,omitempty"`
	CmdSeq     int64  `json:"cmd_seq"`
	Mode       int64  `json:"mode"`
	Flows      int64  `json:"flows"`
	NodeState  string `json:"state"`
	Gen        int64  `json:"gen,omitempty"`
	Fence      *Fence `json:"fence,omitempty"`

	path string
	mu   sync.Mutex
}

func b64(b []byte) string { return base64.StdEncoding.EncodeToString(b) }

func unb64(s string, n int) ([]byte, error) {
	b, err := base64.StdEncoding.DecodeString(s)
	if err != nil || (n > 0 && len(b) != n) {
		return nil, errors.New("bad key in state")
	}
	return b, nil
}

func LoadState(path string) (*State, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	s := &State{}
	if err := json.Unmarshal(raw, s); err != nil {
		return nil, err
	}
	s.path = path
	return s, nil
}

func NewState(path string) *State { return &State{path: path} }

// Save writes the state atomically, 0600.
func (s *State) Save() error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.saveLocked()
}

func (s *State) saveLocked() error {
	raw, err := json.MarshalIndent(s, "", " ")
	if err != nil {
		return err
	}
	return WriteAtomic(s.path, raw, 0o600)
}

func WriteAtomic(path string, data []byte, mode os.FileMode) error {
	dir := filepath.Dir(path)
	f, err := os.CreateTemp(dir, ".tmp-"+filepath.Base(path)+"-")
	if err != nil {
		return err
	}
	tmp := f.Name()
	if _, err := f.Write(data); err != nil {
		f.Close()
		os.Remove(tmp)
		return err
	}
	if err := f.Chmod(mode); err != nil {
		f.Close()
		os.Remove(tmp)
		return err
	}
	f.Close()
	return os.Rename(tmp, path)
}

func (s *State) SignKey() (ed25519.PrivateKey, error) {
	b, err := unb64(s.NodeSignSk, 64)
	return ed25519.PrivateKey(b), err
}

func (s *State) PanelSign() ([]byte, error) { return unb64(s.PanelSignPub, 32) }
func (s *State) PanelBox() ([]byte, error)  { return unb64(s.PanelBoxPub, 32) }

func (s *State) epoch(n int64) *Epoch {
	for i := range s.Epochs {
		if s.Epochs[i].Epoch == n {
			return &s.Epochs[i]
		}
	}
	return nil
}

// takeEpoch makes a new token current (caller holds mu). A re-keyed token
// replaces every epoch held, whatever its number; a refreshed one joins the
// two newest. Either way the current epoch is one the state holds.
func (s *State) takeEpoch(e Epoch, rekeyed bool) {
	if rekeyed {
		s.Epochs = []Epoch{e}
	} else {
		s.keep(e)
	}
	s.Current = e.Epoch
}

// keep adds an epoch and keeps at most the two newest.
func (s *State) keep(e Epoch) {
	out := []Epoch{e}
	for _, x := range s.Epochs {
		if x.Epoch != e.Epoch {
			out = append(out, x)
		}
	}
	for i := 0; i < len(out); i++ {
		for j := i + 1; j < len(out); j++ {
			if out[j].Epoch > out[i].Epoch {
				out[i], out[j] = out[j], out[i]
			}
		}
	}
	if len(out) > 2 {
		out = out[:2]
	}
	s.Epochs = out
}

func removeIfExists(p string) error {
	if err := os.Remove(p); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}
