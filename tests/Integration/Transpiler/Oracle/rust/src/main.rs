// Runs transpiled patterns in the regex crate this program is built with.
//
// Reads a JSON batch on stdin:
//   {"cases": [{"pattern": "...", "flags": "ims", "whole": false,
//               "subjects": [["text", startInCodePoints], ...]}, ...]}
// and writes one result per case on stdout:
//   {"error": null | "message",
//    "results": [null | [[start, end] | null, ...], ...],   (code points)
//    "unassigned": [true | false, ...]}
//
// The flags are written before the pattern, "(?ims)", as the crate takes
// them. The size the crate allows a compiled pattern is raised from its
// 10 MiB, as a program raises it for a pattern that repeats an item some
// thousand times: the limit is the program's to set, not the pattern's.
//
// A subject holding a code point the crate's Unicode tables leave
// unassigned is flagged, so that tables older than PCRE2's are not read as
// a divergence.
//
// Run with --unicode, it writes the Unicode version of the crate's tables
// alone: the newest age the crate knows, which it names in no other way.

use regex::{Regex, RegexBuilder};
use serde_json::{json, Value};
use std::io::{Read, Write};

/// The byte each character of the subject starts at, and the end.
fn starts(subject: &str) -> Vec<usize> {
    let mut offsets: Vec<usize> = subject.char_indices().map(|(offset, _)| offset).collect();
    offsets.push(subject.len());

    offsets
}

fn run(case: &Value, unassigned: &Regex) -> Value {
    let flags = case["flags"].as_str().unwrap_or("");
    let mut pattern = String::new();
    if !flags.is_empty() {
        pattern.push_str(&format!("(?{flags})"));
    }
    pattern.push_str(case["pattern"].as_str().unwrap_or(""));

    let regex = match RegexBuilder::new(&pattern).size_limit(1 << 30).build() {
        Ok(regex) => regex,
        Err(error) => return json!({"error": error.to_string(), "results": [], "unassigned": []}),
    };

    let mut results = Vec::new();
    let mut flagged = Vec::new();
    for entry in case["subjects"].as_array().unwrap_or(&Vec::new()) {
        let subject = entry[0].as_str().unwrap_or("");
        let offsets = starts(subject);
        let start = offsets[(entry[1].as_u64().unwrap_or(0) as usize).min(offsets.len() - 1)];
        flagged.push(unassigned.is_match(subject));

        let mut locations = regex.capture_locations();
        if regex
            .captures_read_at(&mut locations, subject, start)
            .is_none()
        {
            results.push(Value::Null);

            continue;
        }

        let spans: Vec<Value> = (0..locations.len())
            .map(|group| match locations.get(group) {
                Some((from, to)) => json!([
                    offsets.binary_search(&from).unwrap(),
                    offsets.binary_search(&to).unwrap()
                ]),
                None => Value::Null,
            })
            .collect();
        results.push(Value::Array(spans));
    }

    json!({"error": null, "results": results, "unassigned": flagged})
}

/// The newest Unicode version whose age the crate reads, "16.0.0".
fn unicode_version() -> String {
    for major in (1..=40).rev() {
        for minor in (0..=9).rev() {
            if Regex::new(&format!(r"\p{{Age={major}.{minor}}}")).is_ok() {
                return format!("{major}.{minor}.0");
            }
        }
    }

    String::new()
}

fn main() {
    if std::env::args().nth(1).as_deref() == Some("--unicode") {
        print!("{}", unicode_version());

        return;
    }

    let mut input = String::new();
    std::io::stdin()
        .read_to_string(&mut input)
        .expect("a batch on the standard input");
    let batch: Value = serde_json::from_str(&input).expect("a JSON batch");
    let unassigned = Regex::new(r"\p{Cn}").expect("the unassigned code points");

    let results: Vec<Value> = batch["cases"]
        .as_array()
        .unwrap_or(&Vec::new())
        .iter()
        .map(|case| run(case, &unassigned))
        .collect();
    std::io::stdout()
        .write_all(Value::Array(results).to_string().as_bytes())
        .expect("the results on the standard output");
}
