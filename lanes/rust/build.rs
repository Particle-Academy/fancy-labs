//! Bake the fancy-flow-rs version and commit the lane is ACTUALLY built against
//! into the binary, read from Cargo.lock at build time.
//!
//! These used to be a hand-typed constant, `0.1.0+96cec8c`, while Cargo.toml
//! pinned `8f24773`: the lane reported a commit eight commits older than the
//! code it ran, and nothing could notice, because the constant and the pin were
//! two copies of one fact. Cargo.lock is the one cargo resolves from, so it is
//! the only source here. A lock with no git commit for fancy-flow fails the
//! build rather than labelling it with a guess.

use std::fs;

fn main() {
    println!("cargo:rerun-if-changed=Cargo.lock");

    let lock = fs::read_to_string("Cargo.lock").expect("lanes/rust/Cargo.lock is missing");
    let mut version = None;
    let mut commit = None;

    for block in lock.split("[[package]]") {
        let field = |key: &str| {
            block.lines().find_map(|line| {
                let rest = line.trim().strip_prefix(key)?.trim_start().strip_prefix('=')?.trim();
                Some(rest.trim_matches('"').to_string())
            })
        };

        if field("name").as_deref() != Some("fancy-flow") {
            continue;
        }

        version = field("version");
        commit = field("source").and_then(|source| {
            let sha = source.rsplit('#').next()?.to_ascii_lowercase();
            (sha.len() == 40 && sha.chars().all(|c| c.is_ascii_hexdigit())).then_some(sha)
        });
    }

    let version = version.expect("Cargo.lock has no fancy-flow package");
    let commit = commit.expect("Cargo.lock's fancy-flow has no git commit; pin it by rev");

    println!("cargo:rustc-env=FANCY_FLOW_VERSION={version}");
    println!("cargo:rustc-env=FANCY_FLOW_COMMIT={commit}");

    // The isolated host verifies Cargo metadata binds both JSON edges to the
    // retained source before building. This file carries that checked identity.
    println!("cargo:rerun-if-changed=lab-json-source.txt");
    let selected = fs::read_to_string("lab-json-source.txt").ok();
    let fields: Vec<&str> = selected.as_deref().map(|text| text.lines().collect()).unwrap_or(vec!["", "", "", ""]);
    assert_eq!(fields.len(), 4, "The selected JSON identity needs four fields");
    if selected.is_some() {
        assert!(!fields[0].is_empty(), "The JSON version is missing");
        for (field, length) in [(fields[1], 40), (fields[2], 64), (fields[3], 64)] {
            assert!(field.len() == length && field.chars().all(|c| c.is_ascii_hexdigit()), "The selected JSON fingerprint is invalid");
        }
    }
    for (name, value) in ["FLABS_JSON_VERSION", "FLABS_JSON_COMMIT", "FLABS_JSON_SOURCE_SHA256", "FLABS_JSON_HOST_KEY"].into_iter().zip(fields) {
        println!("cargo:rustc-env={name}={value}");
    }
}
