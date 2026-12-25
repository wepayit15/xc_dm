package main

import (
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"syscall"
	"testing"
	"time"
)

// open-1.2.2: the frozen-HLS rule itself.
func TestHlsFrozenRule(t *testing.T) {
	now := time.Now()
	stall, data := 120*time.Second, 20*time.Second
	cases := []struct {
		name  string
		seen  bool
		mtime time.Time
		last  time.Time
		want  bool
	}{
		{"playlist moving", true, now.Add(-10 * time.Second), now, false},
		{"frozen while data flows", true, now.Add(-130 * time.Second), now, true},
		{"frozen but no data either (the no-data check owns it)", true, now.Add(-130 * time.Second), now.Add(-60 * time.Second), false},
		{"never written this run (no HLS output)", false, now.Add(-1000 * time.Second), now, false},
		{"no data yet", true, now.Add(-130 * time.Second), time.Time{}, false},
	}
	for _, c := range cases {
		if got := hlsFrozen(c.seen, c.mtime, c.last, now, stall, data); got != c.want {
			t.Errorf("%s: got %v want %v", c.name, got, c.want)
		}
	}
	if hlsFrozen(true, now.Add(-1000*time.Second), now, now, 0, data) {
		t.Error("stall 0 (off) must never report frozen")
	}
}

// A supervised restart starts the new run with no segments of the old one,
// and leaves other streams' files alone.
func TestSupervisedRestartClearsTheOldRunsSegments(t *testing.T) {
	d, dir := testDaemon(t, true)
	match := filepath.Join(dir, "7_.m3u8")
	pid := startEncoder(t, match)
	os.WriteFile(filepath.Join(dir, "7_.pid"), []byte(strconv.Itoa(pid)), 0644)
	for _, f := range []string{"7_0.ts", "7_1.ts", "7_274.ts", "8_0.ts", "70_0.ts"} {
		os.WriteFile(filepath.Join(dir, f), []byte("x"), 0644)
	}
	feed(d)
	if code, why := d.supervise(7, spec(dir, match, encoderCmd(match))); code != http.StatusNoContent {
		t.Fatalf("adopt: want 204, got %d %s", code, why)
	}
	// Adopting a running encoder must not touch its live segments.
	if _, err := os.Stat(filepath.Join(dir, "7_274.ts")); err != nil {
		t.Fatal("adoption removed a live segment")
	}
	m := d.monitorGet(7)
	syscall.Kill(-pid, syscall.SIGKILL)
	waitFor(t, "a new encoder", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.pid != pid && m.running && m.child != nil
	})
	for _, f := range []string{"7_0.ts", "7_1.ts", "7_274.ts"} {
		if _, err := os.Stat(filepath.Join(dir, f)); err == nil {
			t.Errorf("%s of the old run is still there", f)
		}
	}
	for _, f := range []string{"8_0.ts", "70_0.ts"} {
		if _, err := os.Stat(filepath.Join(dir, f)); err != nil {
			t.Errorf("%s of another stream was removed", f)
		}
	}
}

// A confirmed encoder whose playlist stops changing while data still flows
// is restarted; one whose playlist keeps moving is left alone.
func TestFrozenPlaylistRestartsTheEncoder(t *testing.T) {
	d, dir := testDaemon(t, true)
	c := defaults().sane()
	c.SuperviseHlsStallSec = 1
	d.conf.Store(c)
	match := filepath.Join(dir, "7_.m3u8")
	pid := startEncoder(t, match)
	os.WriteFile(filepath.Join(dir, "7_.pid"), []byte(strconv.Itoa(pid)), 0644)
	feed(d)
	if code, why := d.supervise(7, spec(dir, match, encoderCmd(match))); code != http.StatusNoContent {
		t.Fatalf("adopt: want 204, got %d %s", code, why)
	}
	m := d.monitorGet(7)
	stopFeed := make(chan struct{})
	defer close(stopFeed)
	go func() { // the source stays live the whole time
		for {
			select {
			case <-stopFeed:
				return
			case <-time.After(100 * time.Millisecond):
				feed(d)
			}
		}
	}()
	// Playlist moving for a while: no restart.
	for i := 0; i < 12; i++ {
		os.WriteFile(match, []byte("#EXTM3U"), 0644)
		time.Sleep(500 * time.Millisecond)
	}
	if m.state(1)["restarts"] != 0 {
		t.Fatalf("restarted although the playlist moved: %v", m.state(1))
	}
	// Then it freezes: a restart follows.
	waitFor(t, "a restart for the frozen playlist", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.pid != pid && m.restarts == 1 && m.lastErr != ""
	})
	m.mu.Lock()
	why := m.lastErr
	m.mu.Unlock()
	if len(why) < 10 || why[:10] != "HLS output" {
		t.Fatalf("reason: %q", why)
	}
}
