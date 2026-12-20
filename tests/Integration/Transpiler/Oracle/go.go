// Runs transpiled patterns in the regexp package of the running Go.
//
// Reads a JSON batch on stdin:
//
//	{"cases": [{"pattern": "...", "flags": "ims", "whole": false,
//	            "subjects": [["text", 0], ...]}, ...]}
//
// and writes one result per case on stdout:
//
//	{"error": null | "message",
//	 "results": [null | [[start, end] | null, ...], ...],   (code points)
//	 "unassigned": [true | false, ...]}
//
// The flags are written before the pattern, "(?ims)", as Go takes them.
// regexp searches from the start of the text alone: every subject comes
// with the start 0.
//
// A subject holding a code point this Go's Unicode tables leave unassigned
// is flagged, so that tables older than PCRE2's are not read as a
// divergence.
//
// Run with -unicode, it writes the Unicode version of those tables alone.
package main

import (
	"encoding/json"
	"io"
	"os"
	"regexp"
	"unicode"
	"unicode/utf8"
)

type engineCase struct {
	Pattern  string  `json:"pattern"`
	Flags    string  `json:"flags"`
	Subjects [][]any `json:"subjects"`
}

type engineResult struct {
	Error      *string   `json:"error"`
	Results    [][]*span `json:"results"`
	Unassigned []bool    `json:"unassigned"`
}

type span [2]int

var assigned = []*unicode.RangeTable{unicode.L, unicode.M, unicode.N, unicode.P, unicode.S, unicode.Z, unicode.C}

func unassigned(subject string) bool {
	for _, character := range subject {
		if !unicode.In(character, assigned...) {
			return true
		}
	}

	return false
}

func run(c engineCase) engineResult {
	pattern := c.Pattern
	if c.Flags != "" {
		pattern = "(?" + c.Flags + ")" + pattern
	}

	re, err := regexp.Compile(pattern)
	if err != nil {
		message := err.Error()

		return engineResult{Error: &message, Results: [][]*span{}, Unassigned: []bool{}}
	}

	result := engineResult{Results: make([][]*span, 0, len(c.Subjects)), Unassigned: make([]bool, 0, len(c.Subjects))}
	for _, entry := range c.Subjects {
		subject, _ := entry[0].(string)
		result.Unassigned = append(result.Unassigned, unassigned(subject))
		found := re.FindStringSubmatchIndex(subject)
		if found == nil {
			result.Results = append(result.Results, nil)

			continue
		}

		spans := make([]*span, 0, len(found)/2)
		for i := 0; i < len(found); i += 2 {
			if found[i] < 0 {
				spans = append(spans, nil)

				continue
			}

			spans = append(spans, &span{utf8.RuneCountInString(subject[:found[i]]), utf8.RuneCountInString(subject[:found[i+1]])})
		}

		result.Results = append(result.Results, spans)
	}

	return result
}

func main() {
	if len(os.Args) > 1 && os.Args[1] == "-unicode" {
		os.Stdout.WriteString(unicode.Version)

		return
	}

	input, err := io.ReadAll(os.Stdin)
	if err != nil {
		panic(err)
	}

	var batch struct {
		Cases []engineCase `json:"cases"`
	}
	if err := json.Unmarshal(input, &batch); err != nil {
		panic(err)
	}

	results := make([]engineResult, 0, len(batch.Cases))
	for _, c := range batch.Cases {
		results = append(results, run(c))
	}

	output, err := json.Marshal(results)
	if err != nil {
		panic(err)
	}

	os.Stdout.Write(output)
}
