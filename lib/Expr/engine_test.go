package emberexpr

import (
	"encoding/json"
	"strings"
	"testing"
	"time"
)

func eval(t *testing.T, e *Engine, req string) Response {
	t.Helper()
	var resp Response
	if err := json.Unmarshal(e.EvaluateJSON([]byte(req)), &resp); err != nil {
		t.Fatal(err)
	}
	return resp
}

func TestRulesReturnValues(t *testing.T) {
	e := NewEngine(10)
	resp := eval(t, e, `{"expressions":["document.age >= 18","operation == 'create' ? true : 'not allowed'","document.name","previous == {}"],
		"parameters":{"document":{"age":20,"name":"x"},"previous":{},"operation":"update"}}`)
	want := []string{`true`, `"not allowed"`, `"x"`, `true`}
	if len(resp.Results) != len(want) {
		t.Fatalf("got %d results: %+v", len(resp.Results), resp)
	}
	for i, w := range want {
		if resp.Results[i].Error != "" || string(resp.Results[i].Value) != w {
			t.Errorf("result %d: %+v, want %s", i, resp.Results[i], w)
		}
	}
}

func TestStopOnNotTrue(t *testing.T) {
	e := NewEngine(10)
	resp := eval(t, e, `{"expressions":["true","false","true"],"parameters":{},"stopOnNotTrue":true}`)
	if len(resp.Results) != 2 || string(resp.Results[1].Value) != "false" {
		t.Fatalf("%+v", resp)
	}
	resp = eval(t, e, `{"expressions":["true","x +","true"],"parameters":{},"stopOnNotTrue":true}`)
	if len(resp.Results) != 2 || resp.Results[1].Kind != KindCompile {
		t.Fatalf("%+v", resp)
	}
}

func TestRuntimeAndCompileErrors(t *testing.T) {
	e := NewEngine(10)
	resp := eval(t, e, `{"expressions":["1 +","document.a.b","1/0 > 'a'"],"parameters":{"document":{"a":null}}}`)
	if resp.Results[0].Kind != KindCompile {
		t.Errorf("%+v", resp.Results[0])
	}
	if resp.Results[1].Kind != KindRuntime || !strings.Contains(resp.Results[1].Error, "nil") {
		t.Errorf("%+v", resp.Results[1])
	}
	if resp.Results[2].Kind != KindCompile {
		t.Errorf("%+v", resp.Results[2])
	}
}

func TestInvalidRequest(t *testing.T) {
	e := NewEngine(10)
	resp := eval(t, e, `{not json`)
	if resp.Error == "" || len(resp.Results) != 0 {
		t.Fatalf("%+v", resp)
	}
}

func TestCacheHitsAndShape(t *testing.T) {
	e := NewEngine(10)
	req := `{"expressions":["document.a == 1"],"parameters":{"document":{"a":1}}}`
	eval(t, e, req)
	eval(t, e, req)
	s := e.Stats()
	if s.Misses != 1 || s.Hits != 1 || s.Entries != 1 {
		t.Fatalf("%+v", s)
	}
	// a parameter of another kind is another program: `previous` is an object here, but a string there
	eval(t, e, `{"expressions":["previous == nil"],"parameters":{"previous":{}}}`)
	eval(t, e, `{"expressions":["previous == nil"],"parameters":{"previous":"s"}}`)
	if e.Stats().Entries != 3 {
		t.Fatalf("%+v", e.Stats())
	}
}

func TestCacheEvictsLeastRecentlyUsed(t *testing.T) {
	e := NewEngine(2)
	for _, x := range []string{"1", "2", "1", "3"} {
		eval(t, e, `{"expressions":["`+x+`"],"parameters":{}}`)
	}
	s := e.Stats()
	if s.Entries != 2 || s.Evictions != 1 {
		t.Fatalf("%+v", s)
	}
	eval(t, e, `{"expressions":["1"],"parameters":{}}`) // still cached
	if e.Stats().Hits != 2 {
		t.Fatalf("%+v", e.Stats())
	}
	e.Reset()
	if e.Stats().Entries != 0 {
		t.Fatal("reset")
	}
}

func TestTimeoutAbandonsEvaluation(t *testing.T) {
	e := NewEngine(10)
	start := time.Now()
	// a big (but memory budget bounded) pipeline
	resp := eval(t, e, `{"timeoutMs":1,"expressions":["len(filter(1..900000, # % 7 == 0)) > 0 && len(map(1..900000, # * 2)) > 0 && sum(map(1..900000, # * #)) > 0"],"parameters":{}}`)
	if len(resp.Results) != 1 {
		t.Fatalf("%+v", resp)
	}
	if r := resp.Results[0]; r.Kind != KindTimeout && r.Error == "" && string(r.Value) != "true" {
		t.Fatalf("%+v", r)
	}
	if time.Since(start) > 5*time.Second {
		t.Fatal("did not return")
	}
}

func TestConcurrentUse(t *testing.T) {
	e := NewEngine(4)
	done := make(chan struct{})
	for i := 0; i < 8; i++ {
		go func() {
			for j := 0; j < 200; j++ {
				eval(t, e, `{"expressions":["document.n > 0"],"parameters":{"document":{"n":1}}}`)
			}
			done <- struct{}{}
		}()
	}
	for i := 0; i < 8; i++ {
		<-done
	}
}

func TestNilParametersCanBeGuarded(t *testing.T) {
	e := NewEngine(10)
	expressions := `["file == nil || file.size <= 10","file.size"]`
	resp := eval(t, e, `{"expressions":`+expressions+`,"parameters":{"file":null}}`)
	if resp.Results[0].Error != "" || string(resp.Results[0].Value) != "true" {
		t.Errorf("guarded access to a nil parameter: %+v", resp.Results[0])
	}
	if resp.Results[1].Kind != KindRuntime {
		t.Errorf("unguarded access to a nil parameter fails when it runs: %+v", resp.Results[1])
	}
	resp = eval(t, e, `{"expressions":`+expressions+`,"parameters":{"file":{"size":20}}}`)
	if string(resp.Results[0].Value) != "false" || string(resp.Results[1].Value) != "20" {
		t.Errorf("%+v", resp)
	}
}

func TestIntegersStayIntegers(t *testing.T) {
	e := NewEngine(10)
	resp := eval(t, e, `{"expressions":["document.year % 4","type(document.year)","type(document.ratio)","type(document.whole)","type(document.big)","document.list[0] % 2","type(document.nested.n)"],
		"parameters":{"document":{"year":2024,"ratio":1.5,"whole":2.0,"big":1e3,"list":[3,4.5],"nested":{"n":7}}}}`)
	want := []string{`0`, `"int"`, `"float"`, `"float"`, `"float"`, `1`, `"int"`}
	if len(resp.Results) != len(want) {
		t.Fatalf("got %d results: %+v", len(resp.Results), resp)
	}
	for i, w := range want {
		if resp.Results[i].Error != "" || string(resp.Results[i].Value) != w {
			t.Errorf("result %d: %+v, want %s", i, resp.Results[i], w)
		}
	}
}
