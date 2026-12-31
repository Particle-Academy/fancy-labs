//! Character error: edit distance over reference length, whitespace collapsed on both sides.
pub fn normalise(s: &str) -> String {
    s.split_whitespace().collect::<Vec<_>>().join(" ")
}
/// Second, looser view: typographic marks and accents folded to plain ASCII.
pub fn fold(s: &str) -> String {
    let mut o = String::new();
    for c in s.chars() {
        let t = match c {
            '\u{2018}' | '\u{2019}' | '\u{201A}' | '`' | '\u{00B4}' => "'",
            '\u{201C}' | '\u{201D}' | '\u{201E}' => "\"",
            '\u{2013}' | '\u{2014}' | '\u{2212}' => "-",
            '\u{2026}' => "...",
            'à' | 'á' | 'â' | 'ã' | 'ä' | 'å' => "a", 'ç' => "c", 'è' | 'é' | 'ê' | 'ë' => "e", 'ì' | 'í' | 'î' | 'ï' => "i",
            'ñ' => "n", 'ò' | 'ó' | 'ô' | 'õ' | 'ö' | 'ø' => "o", 'ù' | 'ú' | 'û' | 'ü' => "u", 'ý' | 'ÿ' => "y",
            'À' | 'Á' | 'Â' | 'Ã' | 'Ä' | 'Å' => "A", 'Ç' => "C", 'È' | 'É' | 'Ê' | 'Ë' => "E", 'Ì' | 'Í' | 'Î' | 'Ï' => "I",
            'Ñ' => "N", 'Ò' | 'Ó' | 'Ô' | 'Õ' | 'Ö' | 'Ø' => "O", 'Ù' | 'Ú' | 'Û' | 'Ü' => "U", 'Ý' => "Y",
            'æ' => "ae", 'Æ' => "AE", 'œ' => "oe", 'Œ' => "OE", 'ß' => "ss",
            _ => { o.push(c); continue }
        };
        o.push_str(t);
    }
    o
}
pub fn distance(a: &[char], b: &[char]) -> usize {
    let mut p: Vec<u32> = (0..=b.len() as u32).collect();
    for (i, x) in a.iter().enumerate() {
        let mut diag = p[0];
        p[0] = i as u32 + 1;
        for (j, y) in b.iter().enumerate() {
            let v = (diag + (x != y) as u32).min(p[j] + 1).min(p[j + 1] + 1);
            diag = p[j + 1];
            p[j + 1] = v;
        }
    }
    p[b.len()] as usize
}
/// (edits, reference length)
pub fn errors(truth: &str, read: &str) -> (usize, usize) {
    let t: Vec<char> = normalise(truth).chars().collect();
    let r: Vec<char> = normalise(read).chars().collect();
    (distance(&t, &r), t.len())
}
/// The edits themselves, as (expected, got) pairs; an empty side is an insertion or a deletion.
pub fn confusions(truth: &str, read: &str) -> Vec<(String, String)> {
    let a: Vec<char> = normalise(truth).chars().collect();
    let b: Vec<char> = normalise(read).chars().collect();
    let w = b.len() + 1;
    let mut d = vec![0u32; (a.len() + 1) * w];
    for j in 0..w { d[j] = j as u32; }
    for i in 1..=a.len() {
        d[i * w] = i as u32;
        for j in 1..w {
            d[i * w + j] = (d[(i - 1) * w + j - 1] + (a[i - 1] != b[j - 1]) as u32).min(d[(i - 1) * w + j] + 1).min(d[i * w + j - 1] + 1);
        }
    }
    let (mut i, mut j) = (a.len(), b.len());
    let mut out: Vec<(String, String)> = vec![];
    let (mut l, mut r) = (vec![], vec![]);
    while i > 0 || j > 0 {
        let v = d[i * w + j];
        if i > 0 && j > 0 && a[i - 1] == b[j - 1] && v == d[(i - 1) * w + j - 1] {
            if !l.is_empty() || !r.is_empty() {
                out.push((l.iter().rev().collect(), r.iter().rev().collect()));
                l.clear();
                r.clear();
            }
            i -= 1;
            j -= 1;
            continue;
        }
        if i > 0 && j > 0 && v == d[(i - 1) * w + j - 1] + 1 { i -= 1; j -= 1; l.push(a[i]); r.push(b[j]); }
        else if i > 0 && v == d[(i - 1) * w + j] + 1 { i -= 1; l.push(a[i]); }
        else { j -= 1; r.push(b[j]); }
    }
    if !l.is_empty() || !r.is_empty() { out.push((l.iter().rev().collect(), r.iter().rev().collect())); }
    out
}
