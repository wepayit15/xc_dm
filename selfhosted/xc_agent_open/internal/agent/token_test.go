package agent

import (
	"errors"
	"testing"
)

// 2026-12-26, DE 2: holding epochs 419 and 418, a re-key answered by a MAIN
// whose count was behind returned epoch 308. keep() ranked it below the two
// held and dropped it while it became current: the agent had no token, sent
// nothing, so nothing ever started another re-key.
func TestRekeyedLowerEpochIsKeptAndCurrent(t *testing.T) {
	s := &State{Epochs: []Epoch{{Epoch: 419}, {Epoch: 418}}, Current: 419}
	s.takeEpoch(Epoch{Epoch: 308}, true)
	if s.Current != 308 || s.epoch(s.Current) == nil {
		t.Fatalf("current %d not held: %+v", s.Current, s.Epochs)
	}
	if len(s.Epochs) != 1 {
		t.Fatalf("a re-key keeps only its own epoch, got %+v", s.Epochs)
	}
}

func TestRefreshKeepsTheTwoNewest(t *testing.T) {
	s := &State{Epochs: []Epoch{{Epoch: 418}, {Epoch: 417}}, Current: 418}
	s.takeEpoch(Epoch{Epoch: 419}, false)
	if s.Current != 419 || s.epoch(419) == nil || s.epoch(418) == nil || s.epoch(417) != nil {
		t.Fatalf("refresh: %+v current %d", s.Epochs, s.Current)
	}
}

func TestNoTokenStartsARekey(t *testing.T) {
	if !needsRekey(errNoToken) {
		t.Fatal("no token must start a re-key")
	}
	if needsRekey(errors.New("dial tcp: timeout")) {
		t.Fatal("a transport error must not start a re-key")
	}
	if !needsRekey(&Denial{Status: 401, Reason: "TOKEN_EXPIRED"}) {
		t.Fatal("TOKEN_EXPIRED must start a re-key")
	}
}

func TestDenialShowsMainsDetail(t *testing.T) {
	d := &Denial{Status: 401, Reason: "TOKEN_EXPIRED", Doc: map[string]any{"detail": "NO_EPOCH"}}
	if d.Error() != "MAIN refused (401 TOKEN_EXPIRED: NO_EPOCH)" {
		t.Fatal(d.Error())
	}
}

// A URL the policy stops listing leaves the plain-HTTP fallback (the old MAIN
// after cluster:endpoint drop); an HTTPS-only policy keeps the known ones.
func TestPolicyReplacesThePlainFallback(t *testing.T) {
	a := &Agent{S: &State{PlainURLs: []string{"http://new:80/cluster/v1/", "http://old:80/cluster/v1/"}}}
	a.adopt(map[string]any{"policy": map[string]any{"policy_ver": float64(3), "main_urls": []any{"http://new:80/cluster/v1/"}}})
	if len(a.S.PlainURLs) != 1 || a.S.PlainURLs[0] != "http://new:80/cluster/v1/" {
		t.Fatalf("plain fallback: %v", a.S.PlainURLs)
	}
	a.adopt(map[string]any{"policy": map[string]any{"policy_ver": float64(4), "main_urls": []any{"https://main:443/cluster/v1/"}}})
	if len(a.S.PlainURLs) != 1 || len(a.S.MainURLs) != 1 || a.S.MainURLs[0] != "https://main:443/cluster/v1/" {
		t.Fatalf("https_required: main %v plain %v", a.S.MainURLs, a.S.PlainURLs)
	}
}
