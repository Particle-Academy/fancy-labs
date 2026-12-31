//! Lays documents out, draws them, and says what they contain.
use crate::degrade::{scan, Damage};
use crate::font::{face_count, Font};
use crate::page::{read_layout, LINE_H};
use crate::raster::{draw_text, Img, Rot};
use crate::rng::Rng;
use crate::text::{Corpus, Words, CHARS};

pub struct Family { pub name: String, pub regular: Font, pub bold: Font, pub italic: Font }

/// Loads "file" or "file#index" for each style.
pub fn load(path: &str) -> Option<Font> {
    let (p, i) = path.rsplit_once('#').map(|(p, i)| (p, i.parse().unwrap_or(0))).unwrap_or((path, 0));
    Font::parse(std::fs::read(p).ok()?, i, p.rsplit('/').next().unwrap_or(p))
}
pub fn family(name: &str, r: &str, b: &str, i: &str) -> Option<Family> {
    Some(Family { name: name.into(), regular: load(r)?, bold: load(b)?, italic: load(i)? })
}
pub fn repo_families(dir: &str) -> Vec<Family> {
    ["LiberationSans", "Tinos", "Cousine"].iter().map(|n| {
        let f = |s: &str| format!("{dir}/{n}-{s}.ttf");
        family(n, &f("Regular"), &f("Bold"), &f("Italic")).unwrap_or_else(|| panic!("font {n} is missing in {dir}"))
    }).collect()
}
/// Every usable face in the given files.
pub fn faces(paths: &[String]) -> Vec<Font> {
    let mut out = vec![];
    for p in paths {
        let Ok(d) = std::fs::read(p) else { eprintln!("no font file {p}"); continue };
        for i in 0..face_count(&d) {
            let name = format!("{}#{i}", p.rsplit('/').next().unwrap_or(p));
            match Font::parse(d.clone(), i, &name) {
                Some(f) if ('!'..='~').all(|c| f.has(c)) => out.push(f),
                _ => eprintln!("skipped {name}: no TrueType outlines or not all of ASCII"),
            }
        }
    }
    out
}

/// A piece of text in points; y is the baseline from the top of the page.
pub struct Run<'a> { pub x: f32, pub y: f32, pub size: f32, pub font: &'a Font, pub text: String }
pub struct Doc<'a> { pub w: f32, pub h: f32, pub track: f32, pub runs: Vec<Run<'a>> }

impl<'a> Doc<'a> {
    fn put(&mut self, x: f32, y: f32, size: f32, font: &'a Font, s: &str) { self.runs.push(Run { x, y, size, font, text: s.to_string() }); }
    fn right(&mut self, x: f32, y: f32, size: f32, font: &'a Font, s: &str) { let w = font.width(s) * size; self.put(x - w, y, size, font, s); }
    #[allow(clippy::too_many_arguments)]
    fn para(&mut self, x: f32, mut y: f32, width: f32, size: f32, lead: f32, font: &'a Font, s: &str) -> f32 {
        let mut line = String::new();
        for w in s.split(' ') {
            let t = if line.is_empty() { w.to_string() } else { format!("{line} {w}") };
            if font.width(&t) * size > width && !line.is_empty() { self.put(x, y, size, font, &line); y += size * lead; line = w.to_string(); } else { line = t; }
        }
        self.put(x, y, size, font, &line);
        y + size * lead
    }
    /// The right answer: rows from top to bottom, cells from left to right.
    pub fn truth(&self) -> String {
        let mut v: Vec<&Run> = self.runs.iter().collect();
        v.sort_by(|a, b| a.y.total_cmp(&b.y).then(a.x.total_cmp(&b.x)));
        let mut s = String::new();
        for (i, r) in v.iter().enumerate() {
            if i > 0 { s.push(if v[i - 1].y == r.y { ' ' } else { '\n' }); }
            s += &r.text;
        }
        s
    }
    pub fn draw(&self, dpi: f32, skew: f32) -> Img {
        let k = dpi / 72.0;
        let (w, h) = ((self.w * k).round() as usize, (self.h * k).round() as usize);
        let mut img = Img::new(w, h, 0.0);
        let rot = Rot::new(skew, w as f32 / 2.0, h as f32 / 2.0);
        for r in &self.runs { draw_text(&mut img, r.font, &r.text, r.x * k, r.y * k, r.size * k, self.track, &rot); }
        img
    }
}

pub const KINDS: [&str; 4] = ["letter", "invoice", "report", "terms"];
fn money(c: &str, pence: usize) -> String {
    let (p, q) = (pence / 100, pence % 100);
    if p >= 1000 { format!("{c}{},{:03}.{q:02}", p / 1000, p % 1000) } else { format!("{c}{p}.{q:02}") }
}
const MONTHS: [&str; 12] = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

pub fn document<'a>(kind: usize, c: &Corpus, f: &'a Family, r: &mut Rng) -> Doc<'a> {
    let mut d = Doc { w: 595.0, h: 842.0, track: 0.0, runs: vec![] };
    let (x, wide) = (62.0, 471.0);
    let mut size = r.range(10.0, 12.0);
    if f.regular.width("iiii") > 2.0 { size *= 0.88; } // fixed-width type is set a little smaller
    let lead = r.range(1.25, 1.5);
    let step = size * lead;
    let mut pool: Vec<&str> = c.prose.clone();
    let mut take = |r: &mut Rng| pool.swap_remove(r.below(pool.len()));
    let date = |r: &mut Rng| format!("{} {} {}", r.int(1, 28), r.pick(&MONTHS), r.int(2019, 2026));
    let mut y = 80.0;
    match kind {
        0 => {
            for s in [*r.pick(&c.names), *r.pick(&c.streets), *r.pick(&c.towns)] { d.put(x, y, size, &f.regular, s); y += step; }
            y += step;
            let t = date(r);
            d.right(x + wide, y, size, &f.regular, &t);
            y += 1.6 * step;
            let subject = format!("Ref. {}/{:04}: {}", r.pick(&["KD", "TR", "HW", "BX"]), r.int(1, 9999), r.pick(&c.heads));
            d.put(x, y, size, &f.bold, &subject);
            y += 1.6 * step;
            let hello = format!("Dear {},", r.pick(&c.names));
            d.put(x, y, size, &f.regular, &hello);
            y += 1.5 * step;
            for _ in 0..4 { let p = take(r); y = d.para(x, y, wide, size, lead, &f.regular, p) + 0.5 * step; }
            y += 0.5 * step;
            d.put(x, y, size, &f.regular, "Yours sincerely,");
            y += 2.2 * step;
            let n = *r.pick(&c.names);
            d.put(x, y, size, &f.italic, n);
        }
        1 => {
            let cur = *r.pick(&["£", "€", "$"]);
            d.put(x, y, size * 2.0, &f.bold, "INVOICE");
            y += 2.6 * step;
            let left = [r.pick(&c.names).to_string(), r.pick(&c.streets).to_string(), r.pick(&c.towns).to_string(), format!("Customer {}-{}", r.int(100, 999), r.int(1000, 9999))];
            let right = [format!("No. {}{:05}", r.pick(&["R-", "INV", "2026/"]), r.int(1, 99999)), format!("Date: {}", date(r)), format!("Due: {:02}/{:02}/{}", r.int(1, 28), r.int(1, 12), r.int(2020, 2027)), "billing@example.com".into()];
            for (a, b) in left.iter().zip(&right) { d.put(x, y, size, &f.regular, a); d.put(x + 290.0, y, size, &f.regular, b); y += step; }
            y += 1.4 * step;
            d.put(x, y, size, &f.bold, "Description");
            for (e, s) in [(330.0, "Qty"), (400.0, "Price"), (471.0, "Amount")] { d.right(x + e, y, size, &f.bold, s); }
            y += 1.4 * step;
            let mut items = c.items.clone();
            let mut sum = 0;
            for _ in 0..r.int(7, 12).min(items.len()) {
                let it = items.swap_remove(r.below(items.len()));
                let (q, p) = (r.int(1, 24), r.int(45, 18000));
                sum += q * p;
                d.put(x, y, size, &f.regular, it);
                for (e, s) in [(330.0, q.to_string()), (400.0, money("", p)), (471.0, money("", q * p))] { d.right(x + e, y, size, &f.regular, &s); }
                y += 1.15 * step;
            }
            y += step;
            for (n, v, b) in [("Subtotal", sum, false), ("VAT 20%", sum / 5, false), ("Total due", sum + sum / 5, true)] {
                let ft = if b { &f.bold } else { &f.regular };
                d.put(x + 270.0, y, size, ft, n);
                d.right(x + 471.0, y, size, ft, &money(cur, v));
                y += 1.15 * step;
            }
            y += 1.5 * step;
            for _ in 0..2 { let p = *r.pick(&c.small); y = d.para(x, y, wide, size * 0.76, 1.3, &f.regular, p) + 5.0; }
        }
        2 => {
            let mut heads = c.heads.clone();
            let mut head = |r: &mut Rng| heads.swap_remove(r.below(heads.len()));
            let h = head(r);
            y = d.para(x, y + 8.0, wide, size * 1.9, 1.2, &f.bold, h) + 0.6 * step;
            for k in 1..=3 {
                let h = format!("{k}. {}", head(r));
                d.put(x, y + 0.3 * step, size * 1.25, &f.bold, &h);
                y += 1.9 * step;
                for j in 0..2 { if k + j == 4 { break; } let p = take(r); y = d.para(x, y, wide, size, lead, &f.regular, p) + 0.5 * step; }
            }
            let p = *r.pick(&c.small);
            d.para(x, (y + 10.0).min(780.0), wide, size * 0.76, 1.25, &f.italic, p);
        }
        _ => {
            size *= 0.8;
            let step = size * 1.35;
            let h = *r.pick(&c.heads);
            d.put(x, y, size * 1.7, &f.bold, h);
            y += 2.4 * step;
            let mut small = c.small.clone();
            for k in 1..=6 {
                let p = if k % 2 == 0 && !small.is_empty() { small.swap_remove(r.below(small.len())) } else { take(r) };
                let t = format!("§{k} {}", r.pick(&["General", "Orders", "Delivery", "Payment", "Liability", "Privacy"]));
                d.put(x, y, size, &f.bold, &t);
                y += 1.2 * step;
                y = d.para(x, y, wide, size, 1.35, &f.regular, p) + 0.7 * step;
            }
        }
    }
    // Leave out what the font cannot draw, in the picture and in the answer alike.
    for q in d.runs.iter_mut() { let ft = q.font; q.text.retain(|c| ft.has(c)); }
    d
}

pub struct Scan { pub img: Img, pub truth: String, pub dpi: u32 }
pub fn scan_document(kind: usize, c: &Corpus, f: &Family, poor: bool, content: u64, r: &mut Rng) -> Scan {
    let doc = document(kind, c, f, &mut Rng::new(content));
    let dpi = if poor { *r.pick(&[150u32, 175, 200]) } else { 300 };
    let skew = if poor { r.range(-3.0, 3.0) } else { r.range(-0.3, 0.3) };
    let dmg = if poor { Damage::poor(r) } else { Damage::clean(r) };
    Scan { img: scan(doc.draw(dpi as f32, skew), &dmg, dpi as f32, r), truth: doc.truth(), dpi }
}

/// A line image with its label, ready for the network.
pub struct Sample { pub crop: Vec<f32>, pub cw: usize, pub label: Vec<u16> }
pub fn encode(s: &str) -> Vec<u16> {
    s.chars().filter_map(|c| CHARS.chars().position(|q| q == c).map(|i| i as u16 + 1)).collect()
}

/// Draws a small page of random lines, damages it, runs the real page steps on it, and pairs lines with text.
/// Returns how many lines were drawn; those whose layout did not come out as drawn are dropped.
pub fn practice(fonts: &[&Font], words: &Words, max_chars: usize, r: &mut Rng, out: &mut Vec<Sample>) -> usize {
    let f = *r.pick(fonts);
    let dpi = r.range(140.0, 310.0);
    let k = dpi / 72.0;
    let size = 6.5 + 7.5 * r.f() + if r.chance(0.12) { r.range(3.0, 14.0) } else { 0.0 };
    let lead = r.range(1.05, 1.7);
    let n = r.int(3, 6);
    let table = r.chance(0.12);
    let mut doc = Doc { w: 0.0, h: 0.0, track: if r.chance(0.3) { r.range(-0.035, 0.06) } else { 0.0 }, runs: vec![] };
    let joined = r.chance(0.35) && f.has('\u{FB01}') && f.has('\u{FB02}');
    let mut rows: Vec<Vec<String>> = vec![];
    let tidy = |s: String| { let t: String = s.chars().filter(|c| f.has(*c)).collect(); t.split_whitespace().collect::<Vec<_>>().join(" ") };
    let mut right = 0f32;
    let mut y = size * 1.6;
    for _ in 0..n {
        let mut x = 14.0 + if r.chance(0.1) { r.range(0.0, 40.0) } else { 0.0 };
        let mut row = vec![];
        for _ in 0..if table { r.int(2, 4) } else { 1 } {
            let t = tidy(words.line(r, if table { 12 } else { max_chars }));
            if t.is_empty() { continue; }
            // Joined letters, as word processors and browsers set them; the answer keeps both letters.
            let drawn = if joined { t.replace("fi", "\u{FB01}").replace("fl", "\u{FB02}") } else { t.clone() };
            doc.put(x, y, size, f, &drawn);
            x += (f.width(&drawn) + doc.track * drawn.chars().count() as f32) * size;
            right = right.max(x);
            x += size * r.range(3.0, 7.0);
            row.push(t);
        }
        if !row.is_empty() { rows.push(row); y += size * lead; }
    }
    doc.w = right + 14.0;
    doc.h = y + size * 0.4;
    if doc.w * k > 4000.0 { return 0; }
    let skew = if r.chance(0.5) { r.range(-3.5, 3.5) } else { r.range(-0.4, 0.4) };
    let grow = doc.w * 0.031;
    doc.h += 2.0 * grow;
    for q in doc.runs.iter_mut() { q.y += grow; }
    let dmg = Damage::any(r);
    let img = scan(doc.draw(dpi, skew), &dmg, dpi, r);
    let found = read_layout(&img);
    if found.len() != rows.len() { return n; }
    for (row, texts) in found.into_iter().zip(rows) {
        let parts: Vec<String> = if row.segs.len() == texts.len() { texts } else if row.segs.len() == 1 && texts.len() == 1 { texts } else { continue };
        for (s, t) in row.segs.into_iter().zip(parts) {
            // A wrong pairing shows up as an impossible width.
            let per = s.cw as f32 / t.chars().count() as f32;
            if per > 3.0 && per < 60.0 && s.cw < 2600 { out.push(Sample { crop: s.crop, cw: s.cw, label: encode(&t) }); }
        }
    }
    debug_assert!(LINE_H == 32);
    n
}
