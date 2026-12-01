package main

import (
	"strings"
	"testing"
)

func TestEvaluate(t *testing.T) {
	cases := map[string]string{
		`{"expression": "x + 2", "parameters": {"x": 40}}`:                             `42`,
		`{"expression": "x % 2", "parameters": {"x": 7}}`:                              `1`,
		`{"expression": "x / 2", "parameters": {"x": 3.0}}`:                            `1.5`,
		`{"expression": "file == nil || file.size > 1", "parameters": {"file": null}}`: `true`,
		`{"expression": "'a' + 'b'"}`:                                                  `"ab"`,
	}
	for input, want := range cases {
		got, err := evaluate([]byte(input))
		if err != nil {
			t.Errorf("%s: %v", input, err)
			continue
		}
		if string(got) != want {
			t.Errorf("%s: got %s, want %s", input, got, want)
		}
	}
}

func TestEvaluateErrors(t *testing.T) {
	cases := map[string]string{
		`{"expression": "x +", "parameters": {"x": 1}}`: "compile error",
		`{"expression": "1", "unknown": true}`:          "invalid input JSON",
		`{"parameters": {}}`:                            "missing 'expression' field",
		`{"expression": "x.y", "parameters": {"x": 1}}`: "compile error",
	}
	for input, want := range cases {
		_, err := evaluate([]byte(input))
		if err == nil || !strings.HasPrefix(err.Error(), want) {
			t.Errorf("%s: got %v, want an error starting with %q", input, err, want)
		}
	}
}
