use ocr_trial::docs::*;
use ocr_trial::font::Font;
use ocr_trial::nn::*;
use ocr_trial::page::LINE_H;
use ocr_trial::raster::Img;
use ocr_trial::read::Reader;
use ocr_trial::rng::Rng;
use ocr_trial::text::*;
use ocr_trial::{gemm, score};
use std::collections::BTreeMap;
use std::fs;
use std::sync::Mutex;
use std::time::Instant;

fn main() {
    let a: Vec<String> = std::env::args().skip(1).collect();
    let mut opt: BTreeMap<String, String> = BTreeMap::new();
    let mut i = 1;
    while i + 1 < a.len() { opt.insert(a[i].trim_start_matches("--").to_string(), a[i + 1].clone()); i += 2; }
    let o = Opt(opt);
    match a.first().map(|s| s.as_str()) {
        Some("testset") => testset(&o),
        Some("train") => train(&o),
        Some("pack") => {
            let (n, _) = load_ckpt(&fs::read(o.s("in", "out/model.ckpt")).unwrap()).expect("checkpoint");
            let q = save_q8(&n);
            println!("{} weights, {} bytes, {} multiplications for an 800 px line", n.w.len(), q.len(), n.macs(800));
            fs::write(o.s("out", "out/model.q8"), q).unwrap();
        }
        Some("read") => read(&o),
        Some("score") => score_dirs(&o),
        Some("peek") => peek(&o),
        Some("tidy") => tidy(&o),
        Some("speed") => speed(),
        _ => eprintln!("testset | train | pack | read | score | peek | speed"),
    }
}
struct Opt(BTreeMap<String, String>);
impl Opt {
    fn s(&self, k: &str, d: &str) -> String { self.0.get(k).cloned().unwrap_or(d.into()) }
    fn n<T: std::str::FromStr>(&self, k: &str, d: T) -> T { self.0.get(k).and_then(|v| v.parse().ok()).unwrap_or(d) }
}

fn write_pgm(path: &str, img: &Img) {
    let mut o = format!("P5\n{} {}\n255\n", img.w, img.h).into_bytes();
    o.extend(img.to_u8());
    fs::write(path, o).unwrap();
}
fn read_pgm(path: &str) -> Img {
    let d = fs::read(path).unwrap();
    let mut it = d.splitn(4, |c| *c == b'\n' || *c == b' ');
    assert_eq!(it.next().unwrap(), b"P5");
    let mut num = || std::str::from_utf8(it.next().unwrap()).unwrap().parse::<usize>().unwrap();
    let (w, h) = (num(), num());
    let body = d.len() - w * h;
    Img::from_u8(w, h, &d[body..])
}

/// Families listed as `name|regular|bold|italic`, one per line.
fn listed_families(path: &str) -> Vec<Family> {
    let Ok(t) = fs::read_to_string(path) else { return vec![] };
    t.lines().filter(|l| l.contains('|')).map(|l| {
        let p: Vec<&str> = l.split('|').collect();
        family(p[0], p[1], p[2], p[3]).unwrap_or_else(|| panic!("cannot load {}", p[0]))
    }).collect()
}

fn testset(o: &Opt) {
    let out = o.s("out", "out/test");
    fs::create_dir_all(&out).unwrap();
    let seen = repo_families(&o.s("fonts", "fonts"));
    let unseen = listed_families(&o.s("unseen", "fonts/unseen.txt"));
    // `--corpus val` writes practice pages for tuning instead, with other words and other seeds.
    let val = o.s("corpus", "test") == "val";
    let c = if val { val_corpus() } else { test_corpus() };
    let shift = if val { 0x5EED_0000 } else { 0 };
    let per: usize = o.n("pages", 12);
    for (group, fams) in [("known", &seen), ("unseen", &unseen)] {
        if fams.is_empty() { continue; }
        for cond in ["clean", "poor"] {
            for i in 0..per {
                let f = &fams[(i + i / KINDS.len()) % fams.len()];
                let kind = i % KINDS.len();
                let mut r = Rng::new(shift + 0x7E57_0000 + i as u64 * 4 + (group == "known") as u64 * 2 + (cond == "poor") as u64);
                let s = scan_document(kind, &c, f, cond == "poor", shift + 9100 + i as u64, &mut r);
                let name = format!("{out}/{group}-{cond}-{i:02}-{}-{}-{}", f.name, KINDS[kind], s.dpi);
                write_pgm(&format!("{name}.pgm"), &s.img);
                fs::write(format!("{name}.txt"), s.truth + "\n").unwrap();
            }
        }
    }
}

struct Page { group: String, img: Img, truth: String }
fn val_pages(known: &[Family], held: &[Family], per: usize) -> Vec<Page> {
    let c = val_corpus();
    let mut v = vec![];
    for (group, fams) in [("known", known), ("unseen", held)] {
        if fams.is_empty() { continue; }
        for poor in [false, true] {
            for i in 0..per {
                let mut r = Rng::new(0xA11_0000 + i as u64 * 4 + (group == "known") as u64 * 2 + poor as u64);
                let s = scan_document(i % 4, &c, &fams[(i + i / 4) % fams.len()], poor, 500 + i as u64, &mut r);
                v.push(Page { group: format!("{group}-{}", if poor { "poor" } else { "clean" }), img: s.img, truth: s.truth });
            }
        }
    }
    v
}
fn evaluate(rd: &Reader, pages: &[Page], threads: usize) -> (BTreeMap<String, (usize, usize)>, Vec<(String, String)>) {
    let next = Mutex::new(0);
    let res = Mutex::new((BTreeMap::<String, (usize, usize)>::new(), vec![]));
    std::thread::scope(|s| for _ in 0..threads { s.spawn(|| loop {
        let i = { let mut n = next.lock().unwrap(); *n += 1; *n - 1 };
        let Some(p) = pages.get(i) else { break };
        let t = rd.page(&p.img);
        let (e, n) = score::errors(&p.truth, &t);
        let mut r = res.lock().unwrap();
        let q = r.0.entry(p.group.clone()).or_default();
        q.0 += e;
        q.1 += n;
        r.1.extend(score::confusions(&p.truth, &t));
    }); });
    res.into_inner().unwrap()
}
fn show(m: &BTreeMap<String, (usize, usize)>) -> String {
    m.iter().map(|(k, (e, n))| format!("{k} {:.2}%", 100.0 * *e as f64 / *n as f64)).collect::<Vec<_>>().join("  ")
}
fn top(c: &[(String, String)], n: usize) -> String {
    let mut m: BTreeMap<&(String, String), usize> = BTreeMap::new();
    for q in c { *m.entry(q).or_default() += 1; }
    let mut v: Vec<_> = m.into_iter().collect();
    v.sort_by_key(|q| std::cmp::Reverse(q.1));
    v.iter().take(n).map(|((a, b), n)| format!("[{a}>{b}]x{n}")).collect::<Vec<_>>().join(" ")
}

struct Worker { r: Rng, pool: Vec<Sample>, wk: Work, g: Vec<f32>, stats: Vec<f32>, loss: f64, n: usize, drawn: usize, kept: usize, frames: usize }

fn train(o: &Opt) {
    let threads: usize = o.n("threads", 4);
    let minutes: f64 = o.n("minutes", 5.0);
    let strip: usize = o.n("strip", 4096);
    let reuse: usize = o.n("reuse", 3);
    let base: f32 = o.n("lr", 2e-3);
    let out = o.s("out", "out/model");
    let dict = fs::read_to_string(o.s("dict", "/usr/share/dict/words")).unwrap_or_default();
    println!("dictionary: {} bytes", dict.len());
    let words = Words::new(&dict);
    let mut known = repo_families(&o.s("fonts", "fonts"));
    let mut held = listed_families(&o.s("held", "fonts/held.txt"));
    if held.is_empty() { held = known.split_off(2); }
    let more: Vec<String> = fs::read_to_string(o.s("more", "fonts/more.txt")).unwrap_or_default().lines().filter(|l| !l.is_empty()).map(String::from).collect();
    let extra = faces(&more);
    println!("faces for training: {} in the repository, {} on this machine; held out for validation: {}", known.len() * 4, extra.len(), held.iter().map(|f| f.name.as_str()).collect::<Vec<_>>().join(", "));
    let fdir = o.s("fonts", "fonts");
    let bi: Vec<Font> = known.iter().filter_map(|f| load(&format!("{fdir}/{}-BoldItalic.ttf", f.name))).collect();
    // Regular type is what documents mostly use; the shares below follow that.
    let mut fonts: Vec<&Font> = vec![];
    let times = (extra.len() / 16).max(1);
    for _ in 0..times { for f in &known { fonts.extend([&f.regular, &f.regular, &f.regular, &f.bold, &f.italic]); } }
    fonts.extend(bi.iter());
    fonts.extend(extra.iter());
    let val = val_pages(&known, &held, o.n("val", 8));

    let (mut net, mut adam) = match fs::read(o.s("resume", "")).ok().and_then(|d| load_ckpt(&d)) {
        Some(q) => { println!("resuming at step {}", q.1.t); q }
        None => {
            let n = Net::new(architecture(classes(), o.n("width", 192), o.n("blocks", 8), o.n("front", 32)), o.n("seed", 1));
            let k = n.w.len();
            (n, Adam::new(k))
        }
    };
    println!("{} weights, {:.0} million multiplications for an 800 px line", net.w.len(), net.macs(800) as f64 / 1e6);
    let first = adam.t == 0;
    let mut ws: Vec<Worker> = (0..threads).map(|i| Worker {
        r: Rng::new(o.n("seed", 1u64) * 1000 + i as u64 + adam.t * 77), pool: vec![], wk: Work::default(), g: vec![0.0; net.w.len()], stats: vec![0.0; net.stats.len()], loss: 0.0, n: 0, drawn: 0, kept: 0, frames: 0,
    }).collect();
    // Lines of real pages: `--real dir` holds page.pgm and page.txt.
    let mut real: Vec<Sample> = vec![];
    if let Ok(d) = fs::read_dir(o.s("real", "")) {
        let mut names: Vec<String> = d.filter_map(|e| e.unwrap().file_name().into_string().ok()).filter_map(|n| n.strip_suffix(".pgm").map(String::from)).collect();
        names.sort();
        let rd = Reader::new(net.fused());
        let sum = Mutex::new((0, 0, vec![]));
        let next = Mutex::new(0);
        std::thread::scope(|s| for _ in 0..threads { s.spawn(|| loop {
            let i = { let mut n = next.lock().unwrap(); *n += 1; *n - 1 };
            let Some(n) = names.get(i) else { break };
            let (img, t) = (read_pgm(&format!("{}/{n}.pgm", o.s("real", ""))), fs::read_to_string(format!("{}/{n}.txt", o.s("real", ""))).unwrap());
            let mut v = vec![];
            let (a, b) = real_lines(&img, &t, |c, w| rd.line(c, w, &mut Work::default()).0, &mut Rng::new(i as u64), 6, &mut v);
            let mut q = sum.lock().unwrap();
            q.0 += a; q.1 += b; q.2.extend(v);
        }); });
        let q = sum.into_inner().unwrap();
        println!("real lines: {} of {} paired with their text, from {} pages in 6 versions each", q.1, q.0, names.len());
        real = q.2;
        if o.n("minutes", 5.0f32) < 0.05 { let ch: Vec<char> = CHARS.chars().collect(); for s in real.iter().step_by(37) { println!("  {}", s.label.iter().map(|&i| ch[i as usize - 1]).collect::<String>()); } }
    }
    let mix = Mix { typed: o.n("typed", 0.0), real: if real.is_empty() { 0.0 } else { o.n("share", 0.15) }, lines: real };
    let t0 = Instant::now();
    let every: f64 = o.n("every", 15.0);
    let (mut step, mut lines, mut acc, mut accn, mut next) = (0u64, 0usize, 0.0, 0usize, every.min(3.0));
    loop {
        let el = t0.elapsed().as_secs_f64() / 60.0;
        let done = el >= minutes;
        if el >= next || done {
            next = el + every;
            let rd = Reader::new(net.fused());
            let (m, c) = evaluate(&rd, &val, threads);
            println!("{el:.1} min  step {step}  lines {lines}  loss/line {:.3}  {}", acc / accn.max(1) as f64, show(&m));
            println!("    most common mistakes: {}", top(&c, 14));
            (acc, accn) = (0.0, 0);
            fs::create_dir_all(std::path::Path::new(&out).parent().unwrap()).unwrap();
            fs::write(format!("{out}.ckpt"), save_ckpt(&net, &adam)).unwrap();
            fs::write(format!("{out}.q8"), save_q8(&net)).unwrap();
        }
        if done { break; }
        let frac = (el / minutes) as f32;
        let lr = base * if first { (step as f32 / 400.0).min(1.0) } else { 1.0 } * (0.5 + 0.5 * (std::f32::consts::PI * frac).cos()).max(0.01);
        // Short lines first: the alignment is learned within the first few hundred steps.
        let max = if first && step < 1500 { 12 + step as usize / 25 } else { 75 };
        std::thread::scope(|s| for w in ws.iter_mut() {
            let (net, fonts, words, mix) = (&net, &fonts, &words, &mix);
            s.spawn(move || work(w, net, fonts, words, mix, max, strip, reuse));
        });
        let n: usize = ws.iter().map(|w| w.n).sum();
        let (a, b) = ws.split_at_mut(1);
        for w in b.iter() { for (p, q) in a[0].g.iter_mut().zip(&w.g) { *p += q; } }
        if n == 0 { continue; }
        let k = 1.0 / n as f32;
        a[0].g.iter_mut().for_each(|v| *v *= k);
        let loss = ws.iter().map(|w| w.loss).sum::<f64>();
        adam.step(&mut net.w, &mut ws[0].g, lr, 5.0);
        let q = if first && step < 200 { 0.1 } else { 0.01 };
        for (i, v) in net.stats.iter_mut().enumerate() { *v += q * (ws.iter().map(|w| w.stats[i]).sum::<f32>() / threads as f32 - *v); }
        acc += loss;
        accn += n;
        lines += n;
        step += 1;
        if step % 200 == 0 {
            let (d, k): (usize, usize) = (ws.iter().map(|w| w.drawn).sum(), ws.iter().map(|w| w.kept).sum());
            eprintln!("{:.1} min step {step} lr {lr:.5} loss/line {:.3} lines/s {:.0} kept {:.0}%", t0.elapsed().as_secs_f64() / 60.0, loss / n as f64, lines as f64 / t0.elapsed().as_secs_f64(), 100.0 * k as f64 / d.max(1) as f64);
        }
    }
}

/// Shares of the practice lines: typewriter lines, and lines of real pages.
struct Mix { typed: f32, real: f32, lines: Vec<Sample> }

fn work(w: &mut Worker, net: &Net, fonts: &[&Font], words: &Words, mix: &Mix, max: usize, strip: usize, reuse: usize) {
    const POOL: usize = 512;
    let mut need = if w.pool.len() < POOL { if w.pool.is_empty() { 96 } else { 32 } } else { w.n.div_ceil(reuse) } as isize;
    while need > 0 {
        let mut fresh = vec![];
        let old = w.r.chance(mix.typed);
        w.drawn += if old { typed(fonts, words, max, &mut w.r, &mut fresh) } else { practice(fonts, words, max, &mut w.r, &mut fresh) };
        for q in fresh.iter_mut() { if mix.real > 0.0 && w.r.chance(mix.real) { *q = w.r.pick(&mix.lines).clone(); } }
        w.kept += fresh.len();
        need -= fresh.len() as isize;
        for s in fresh { if w.pool.len() < POOL { w.pool.push(s); } else { let i = w.r.below(POOL); w.pool[i] = s; } }
    }
    // Lines go side by side on one strip, with paper between them.
    const GAP: usize = 24;
    let mut x = T::new(1, LINE_H, strip);
    let mut placed: Vec<(usize, usize, usize)> = vec![];
    let mut at = 8;
    let mut misses = 0;
    while misses < 4 {
        let i = w.r.below(w.pool.len());
        let s = &w.pool[i];
        if at + s.cw + GAP > strip { misses += 1; continue; }
        for y in 0..LINE_H { x.d[y * strip + at..y * strip + at + s.cw].copy_from_slice(&s.crop[y * s.cw..(y + 1) * s.cw]); }
        placed.push((i, at / 4 - 1, (at + s.cw).div_ceil(4) + 1));
        at = (at + s.cw + GAP).div_ceil(4) * 4;
    }
    w.frames += strip / 4;
    let l = net.forward(x, &mut w.wk, Some(&mut w.stats));
    let mut g = T::new(l.c, 1, l.w);
    w.loss = 0.0;
    w.n = 0;
    for (i, a, b) in placed {
        if let Some(v) = ctc(&l, a, b.min(l.w), &w.pool[i].label, &mut g, 1.0) { w.loss += v as f64; w.n += 1; }
    }
    w.g.fill(0.0);
    net.backward(g, &mut w.wk, &mut w.g);
}

fn read(o: &Opt) {
    let rd = Reader::new(load_q8(&fs::read(o.s("model", "out/model.q8")).unwrap()).expect("model"));
    let (dir, out) = (o.s("in", "out/test"), o.s("out", "out/ours"));
    fs::create_dir_all(&out).unwrap();
    let mut names: Vec<String> = fs::read_dir(&dir).unwrap().filter_map(|e| e.unwrap().file_name().into_string().ok()).filter_map(|n| n.strip_suffix(".pgm").map(String::from)).collect();
    names.sort();
    let mut times = String::new();
    for n in &names {
        let img = read_pgm(&format!("{dir}/{n}.pgm"));
        let t = Instant::now();
        let s = rd.page(&img);
        times += &format!("{n} {}\n", t.elapsed().as_millis());
        fs::write(format!("{out}/{n}.txt"), s).unwrap();
    }
    fs::write(format!("{out}/times.log"), times).unwrap();
}

/// Compares every engine directory with the truth; one table by condition, one by page kind, and the mistakes.
fn score_dirs(o: &Opt) {
    let truth = o.s("truth", "out/test");
    let mut names: Vec<String> = fs::read_dir(&truth).unwrap().filter_map(|e| e.unwrap().file_name().into_string().ok()).filter_map(|n| n.strip_suffix(".txt").map(String::from)).collect();
    names.sort();
    assert!(!names.is_empty(), "no test pages");
    let engines: Vec<String> = o.s("engines", "out/ours").split(',').map(String::from).collect();
    type Sums = BTreeMap<String, (usize, usize)>;
    let mut mistakes = vec![];
    for (title, fold) in [("Characters read wrongly (whitespace collapsed, nothing else changed)", false), ("The same with accents, curly quotes and dashes folded to ASCII on both sides", true)] {
        let mut rows: Vec<(String, Sums)> = vec![];
        for e in &engines {
            let mut m = Sums::new();
            let mut all = vec![];
            for n in &names {
                let t = fs::read_to_string(format!("{truth}/{n}.txt")).unwrap();
                // A page the engine gave no answer for counts as fully wrong, never as absent.
                let r = fs::read_to_string(format!("{e}/{n}.txt")).unwrap_or_else(|_| { println!("MISSING {e}/{n}"); String::new() });
                let (t, r) = if fold { (score::fold(&t), score::fold(&r)) } else { (t, r) };
                let (a, b) = score::errors(&t, &r);
                let p: Vec<&str> = n.split('-').collect();
                for k in [format!("{}-{}", p[0], p[1]), format!("all-{}", p[1]), format!("kind {}-{}", p[4], p[1]), format!("font {}-{}", p[3], p[1])] { let q = m.entry(k).or_default(); q.0 += a; q.1 += b; }
                if !fold { println!("page {e} {n} {a}/{b} {:.2}%", 100.0 * a as f64 / b as f64); }
                all.extend(score::confusions(&t, &r));
            }
            if !fold { mistakes.push((e.clone(), top(&all, 40))); }
            rows.push((e.clone(), m));
        }
        println!("\n## {title}\n");
        println!("| Pages | characters | {} |", engines.join(" | "));
        println!("|---|---|{}", "---|".repeat(engines.len()));
        for k in rows[0].1.keys() {
            println!("| {k} | {} | {} |", rows[0].1[k].1, rows.iter().map(|r| format!("{:.2}%", 100.0 * r.1[k].0 as f64 / r.1[k].1 as f64)).collect::<Vec<_>>().join(" | "));
        }
    }
    println!("\n## Most common mistakes [expected>read]\n");
    for (e, t) in mistakes { println!("{e}: {t}\n"); }
}

/// Writes one validation page, the lines found on it, and a sheet of practice lines.
fn peek(o: &Opt) {
    let out = o.s("out", "out/peek");
    fs::create_dir_all(&out).unwrap();
    let known = repo_families(&o.s("fonts", "fonts"));
    let more: Vec<String> = fs::read_to_string(o.s("more", "")).unwrap_or_default().lines().map(String::from).collect();
    let extra = faces(&more);
    for (i, p) in val_pages(&known, &[], 4).iter().enumerate() {
        write_pgm(&format!("{out}/page{i}-{}.pgm", p.group), &p.img);
        let rows = ocr_trial::page::read_layout(&p.img);
        let segs: Vec<_> = rows.into_iter().flat_map(|r| r.segs).collect();
        println!("page {i} {}: {} rows in the text, {} segments found", p.group, p.truth.lines().count(), segs.len());
        let w = segs.iter().map(|s| s.cw).max().unwrap_or(1);
        let mut im = Img::new(w, segs.len() * 34, 0.5);
        for (j, s) in segs.iter().enumerate() { for y in 0..LINE_H { for x in 0..s.cw { im.px[(j * 34 + y) * w + x] = 1.0 - s.crop[y * s.cw + x].min(1.0); } } }
        write_pgm(&format!("{out}/lines{i}.pgm"), &im);
    }
    let words = Words::new("");
    let fonts: Vec<&Font> = if extra.is_empty() { known.iter().map(|f| &f.regular).collect() } else { extra.iter().collect() };
    let mut r = Rng::new(5);
    let (mut v, mut drawn) = (vec![], 0);
    let t = Instant::now();
    while v.len() < o.n("lines", 60) { drawn += if o.n("typed", 0.0f32) > 0.0 { typed(&fonts, &words, 60, &mut r, &mut v) } else { practice(&fonts, &words, 60, &mut r, &mut v) }; }
    println!("practice: {} of {drawn} lines kept, {:.1} ms each", v.len(), t.elapsed().as_secs_f64() * 1000.0 / v.len() as f64);
    let ch: Vec<char> = CHARS.chars().collect();
    let mut im = Img::new(1600, 60 * 34, 0.5);
    for (j, s) in v.iter().take(60).enumerate() {
        println!("{j}: {}", s.label.iter().map(|&i| ch[i as usize - 1]).collect::<String>());
        for y in 0..LINE_H { for x in 0..s.cw.min(1600) { im.px[(j * 34 + y) * 1600 + x] = 1.0 - s.crop[y * s.cw + x].min(1.0); } }
    }
    write_pgm(&format!("{out}/practice.pgm"), &im);
}

/// Our lighting and skew correction alone, so that Tesseract can be tried on the same cleaned pages.
fn tidy(o: &Opt) {
    let (dir, out) = (o.s("in", "out/test"), o.s("out", "out/tidied"));
    fs::create_dir_all(&out).unwrap();
    for e in fs::read_dir(&dir).unwrap() {
        let n = e.unwrap().file_name().into_string().unwrap();
        if !n.ends_with(".pgm") { continue; }
        let (mut ink, bin) = ocr_trial::page::straighten(&read_pgm(&format!("{dir}/{n}")));
        // A second version for Tesseract's benefit: noise smoothed and contrast stretched to the full range.
        let mut soft = ink.clone();
        ocr_trial::degrade::blur(&mut soft, 0.8);
        let dark = bin.iter().filter(|b| **b).count().max(1);
        let level = soft.px.iter().zip(&bin).filter(|q| *q.1).map(|q| q.0).sum::<f32>() / dark as f32;
        soft.px.iter_mut().for_each(|v| *v = 1.0 - ((*v / level - 0.35) / 0.65).clamp(0.0, 1.0));
        fs::create_dir_all(format!("{out}-smooth")).unwrap();
        write_pgm(&format!("{out}-smooth/{n}"), &soft);
        ink.px.iter_mut().for_each(|v| *v = 1.0 - *v);
        write_pgm(&format!("{out}/{n}"), &ink);
    }
}

fn speed() {
    let (m, n, k) = (192, 384, 192);
    let (a, b, mut c) = (vec![0.5; m * k], vec![0.5; k * n], vec![0.0; m * n]);
    let mut pk = gemm::Pack::default();
    let t = Instant::now();
    let mut q = 0;
    while t.elapsed().as_millis() < 500 { gemm::gemm(m, n, k, gemm::M { d: &a, rs: k, cs: 1 }, gemm::M { d: &b, rs: n, cs: 1 }, &mut c, n, &mut pk); q += 1; }
    println!("{:.1} billion multiply-adds per second on one thread", q as f64 * (m * n * k) as f64 / t.elapsed().as_secs_f64() / 1e9);
}
