use ocr_trial::docs::*;
use ocr_trial::font::Font;
use ocr_trial::gemm::{gemm, Pack, M};
use ocr_trial::nn::*;
use ocr_trial::page::*;
use ocr_trial::raster::*;
use ocr_trial::rng::Rng;
use ocr_trial::score::*;
use ocr_trial::text::*;

fn sans() -> Font { load("fonts/LiberationSans-Regular.ttf").unwrap() }

#[test]
fn raster_area_of_known_shapes() {
    let mut img = Img::new(40, 40, 0.0);
    let mut r = Raster::new(40, 40);
    // A 10.5 by 20.25 rectangle at a fractional position, with a hole of 4 by 4 wound the other way.
    r.contour(&[(3.25, 5.5, true), (13.75, 5.5, true), (13.75, 25.75, true), (3.25, 25.75, true)]);
    r.contour(&[(6.0, 10.0, true), (6.0, 14.0, true), (10.0, 14.0, true), (10.0, 10.0, true)]);
    r.finish(&mut img, 0, 0);
    let a: f32 = img.px.iter().sum();
    assert!((a - (10.5 * 20.25 - 16.0)).abs() < 0.05, "{a}");
    assert!((img.px[5 * 40 + 8] - 0.5).abs() < 1e-3);
    assert!(img.px[12 * 40 + 8].abs() < 1e-3, "the hole must be empty");
    // A circle from quadratic arcs with only off-curve points (all on-curve points implied).
    let mut img = Img::new(60, 60, 0.0);
    let mut r = Raster::new(60, 60);
    let k = 20.0 * (std::f32::consts::PI / 8.0).tan();
    let c: Vec<(f32, f32, bool)> = [(20.0, k), (k, 20.0), (-k, 20.0), (-20.0, k), (-20.0, -k), (-k, -20.0), (k, -20.0), (20.0, -k)].iter().map(|p| (30.0 + p.0, 30.0 + p.1, false)).collect();
    r.contour(&c);
    r.finish(&mut img, 0, 0);
    let a: f32 = img.px.iter().sum();
    assert!((a - std::f32::consts::PI * 400.0).abs() < 12.0, "{a}");
}

#[test]
fn glyphs_have_their_shape_and_size() {
    let f = sans();
    assert!((f.advance(f.gid('A')) - 0.667).abs() < 0.001 && (f.advance(f.gid('i')) - 0.222).abs() < 0.001);
    assert!(f.has('é') && f.has('€') && !f.has('\u{4E00}'));
    let bounds = |c| { let mut im = Img::new(200, 200, 0.0); draw_text(&mut im, &f, c, 50.0, 150.0, 100.0, 0.0, &Rot::new(0.0, 0.0, 0.0)); let ys: Vec<usize> = (0..200).filter(|y| im.px[y * 200..(y + 1) * 200].iter().any(|v| *v > 0.5)).collect(); (ys[0], *ys.last().unwrap()) };
    let (h, x, e) = (bounds("H"), bounds("x"), bounds("é"));
    assert!((h.1 as i32 - 149).abs() <= 1 && (h.0 as i32 - 81).abs() <= 1, "{h:?}");
    assert!((x.0 as i32 - 97).abs() <= 1, "{x:?}");
    assert!(e.0 < 80, "a composite glyph must have its accent: {e:?}");
}

#[test]
fn gemm_equals_the_plain_loops() {
    let mut r = Rng::new(1);
    for (m, n, k) in [(1, 1, 1), (7, 17, 5), (13, 40, 300), (100, 33, 9), (6, 16, 257)] {
        let a: Vec<f32> = (0..m * k).map(|_| r.gauss()).collect();
        let b: Vec<f32> = (0..n * k).map(|_| r.gauss()).collect();
        let mut c = vec![1.0; m * n];
        gemm(m, n, k, M { d: &a, rs: k, cs: 1 }, M { d: &b, rs: 1, cs: k }, &mut c, n, &mut Pack::default());
        for i in 0..m { for j in 0..n {
            let s: f32 = 1.0 + (0..k).map(|p| a[i * k + p] * b[j * k + p]).sum::<f32>();
            assert!((s - c[i * n + j]).abs() < 1e-3 * (1.0 + s.abs()), "{m} {n} {k}");
        } }
    }
}

/// Small net with every kind of layer; loss = sum of output times a fixed random tensor.
#[test]
fn gradients_match_numerical_ones() {
    let layers = vec![
        Layer::Conv { i: 1, o: 4, kh: 3, kw: 3, sh: 2, sw: 2, ph: 1, pw: 1 }, Layer::Norm { c: 4 }, Layer::Relu,
        Layer::Conv { i: 4, o: 6, kh: 4, kw: 3, sh: 1, sw: 1, ph: 0, pw: 1 }, Layer::Norm { c: 6 },
        Layer::Push, Layer::Depth { c: 6, k: 3, dil: 2 }, Layer::Norm { c: 6 }, Layer::Conv { i: 6, o: 6, kh: 1, kw: 1, sh: 1, sw: 1, ph: 0, pw: 0 }, Layer::Relu, Layer::Add,
        Layer::Conv { i: 6, o: 3, kh: 1, kw: 1, sh: 1, sw: 1, ph: 0, pw: 0 },
    ];
    let mut net = Net::new(layers, 3);
    let mut r = Rng::new(9);
    let mut x = T::new(1, 8, 26);
    x.d.iter_mut().for_each(|v| *v = r.gauss());
    let mut wk = Work::default();
    let mut st = vec![0.0; net.stats.len()];
    let y = net.forward(x.clone(), &mut wk, Some(&mut st));
    let mut t = T::new(y.c, y.h, y.w);
    t.d.iter_mut().for_each(|v| *v = r.gauss());
    let mut g = vec![0.0; net.w.len()];
    net.backward(t.clone(), &mut wk, &mut g);
    let mut loss = |net: &Net| -> f64 { net.forward(x.clone(), &mut wk, Some(&mut st)).d.iter().zip(&t.d).map(|(a, b)| *a as f64 * *b as f64).sum() };
    let (mut dot, mut na, mut nb) = (0f64, 0f64, 0f64);
    let mut far = 0;
    for i in 0..net.w.len() {
        let w = net.w[i];
        let e = 2e-3;
        net.w[i] = w + e;
        let a = loss(&net);
        net.w[i] = w - e;
        let b = loss(&net);
        net.w[i] = w;
        let n = (a - b) / (2.0 * e as f64);
        let q = g[i] as f64;
        dot += n * q; na += n * n; nb += q * q;
        if (n - q).abs() > 0.03 * (1.0 + n.abs().max(q.abs())) { far += 1; }
    }
    let cos = dot / (na * nb).sqrt();
    assert!(cos > 0.9995 && (na / nb - 1.0).abs() < 0.01, "cosine {cos}, size {}", na / nb);
    // A step across a Relu corner can spoil a single number, not many.
    assert!(far * 50 < net.w.len(), "{far} of {} weights are off", net.w.len());
}

#[test]
fn ctc_equals_brute_force() {
    let (k, n) = (3usize, 5usize);
    let mut r = Rng::new(4);
    for label in [vec![1u16, 2], vec![1, 1], vec![2], vec![2, 1, 2], vec![]] {
        let mut l = T::new(k, 1, n + 2);
        l.d.iter_mut().for_each(|v| *v = r.gauss());
        let brute = |l: &T| -> f64 {
            let mut total = 0.0;
            for code in 0..k.pow(n as u32) {
                let path: Vec<usize> = (0..n).map(|t| code / k.pow(t as u32) % k).collect();
                let mut out = vec![];
                for t in 0..n { if path[t] != 0 && (t == 0 || path[t] != path[t - 1]) { out.push(path[t] as u16); } }
                if out != label { continue; }
                total += (0..n).map(|t| {
                    let z: f64 = (0..k).map(|c| (l.d[c * l.w + 1 + t] as f64).exp()).sum();
                    (l.d[path[t] * l.w + 1 + t] as f64).exp() / z
                }).product::<f64>();
            }
            -total.ln()
        };
        let mut g = T::new(k, 1, n + 2);
        let loss = ctc(&l, 1, n + 1, &label, &mut g, 1.0).unwrap() as f64;
        assert!((loss - brute(&l)).abs() < 1e-5, "{label:?}: {loss} against {}", brute(&l));
        for i in 0..l.d.len() {
            let v = l.d[i];
            l.d[i] = v + 1e-3; let a = brute(&l);
            l.d[i] = v - 1e-3; let b = brute(&l);
            l.d[i] = v;
            assert!(((a - b) / 2e-3 - g.d[i] as f64).abs() < 1e-3, "gradient {i} of {label:?}");
        }
    }
    let l = T::new(k, 1, 3);
    assert!(ctc(&l, 0, 3, &[1, 1, 1], &mut l.clone(), 1.0).is_none(), "three equal letters need five frames");
}

#[test]
fn folding_and_quantising_keep_the_output() {
    let mut net = Net::new(architecture(20, 96, 3, 16), 2);
    let mut r = Rng::new(1);
    net.stats.iter_mut().for_each(|v| *v = 0.5 + r.f());
    let mut x = T::new(1, 32, 200);
    x.d.iter_mut().for_each(|v| *v = r.f());
    let mut wk = Work::default();
    let a = net.forward(x.clone(), &mut wk, None);
    let b = net.fused().forward(x.clone(), &mut wk, None);
    let big = a.d.iter().fold(0f32, |m, v| m.max(v.abs()));
    assert!(a.d.iter().zip(&b.d).all(|(p, q)| (p - q).abs() < 1e-3 * big));
    let q = save_q8(&net);
    assert!(q.len() < net.w.len() * 5 / 4);
    let c = load_q8(&q).unwrap().forward(x, &mut wk, None);
    assert!(a.d.iter().zip(&c.d).all(|(p, q)| (p - q).abs() < 0.05 * big));
    assert!(load_q8(&q[..q.len() - 1]).is_none() && load_q8(b"OCR8").is_none());
    let (n2, _) = load_ckpt(&save_ckpt(&net, &Adam::new(net.w.len()))).unwrap();
    assert!(n2.w == net.w && n2.stats == net.stats && n2.layers == net.layers);
}

#[test]
fn scorer_knows_good_from_bad() {
    assert_eq!(errors("kitten", "sitting"), (3, 6));
    assert_eq!(errors("a  b\n c", " a b c "), (0, 5));
    assert_eq!(errors("abc", ""), (3, 3));
    assert_eq!(errors("ab", "xxxxxx"), (6, 2)); // worse than 100% is possible and must show
    assert_eq!(errors("Total: £5", "total: E5"), (2, 9)); // case and currency both count
    assert_eq!(errors("a b", "ab"), (1, 3)); // a lost space counts
    assert_eq!(errors("é", "e"), (1, 1));
    assert_eq!(errors(&fold("é “x” –"), &fold("e \"x\" -")).0, 0);
    assert_eq!(confusions("modern 1", "modem l"), vec![("1".into(), "l".into()), ("rn".into(), "m".into())]);
}

#[test]
fn skew_is_found() {
    let f = repo_families("fonts");
    for deg in [-3.0f32, -0.7, 0.0, 1.3, 3.0] {
        let d = document(0, &val_corpus(), &f[0], &mut Rng::new(3));
        let img = d.draw(100.0, deg);
        let bin: Vec<bool> = img.px.iter().map(|v| *v > 0.5).collect();
        let a = skew(&bin, img.w, img.h);
        assert!((a - deg).abs() < 0.06, "{deg} read as {a}");
    }
}

#[test]
fn every_line_is_found_in_order() {
    let f = repo_families("fonts");
    let c = val_corpus();
    let mut wrong = vec![];
    for i in 0..24u64 {
        let poor = i % 2 == 1;
        let kind = (i / 2 % 4) as usize;
        let s = scan_document(kind, &c, &f[(i % 3) as usize], poor, i, &mut Rng::new(i));
        let rows = read_layout(&s.img);
        let want = s.truth.lines().count();
        assert!(rows.windows(2).all(|w| w[0].top <= w[1].top + 8));
        if rows.len() != want { wrong.push(format!("page {i} ({}, poor {poor}): {} rows for {want}", KINDS[kind], rows.len())); for r in &rows { println!("{i}: {}..{} {:?}", r.top, r.bottom, r.segs.iter().map(|s| (s.x0, s.x1)).collect::<Vec<_>>()); } println!("{}", s.truth); }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

#[test]
fn texts_do_not_overlap_and_can_be_written() {
    let (t, v) = (test_corpus(), val_corpus());
    let flat = |c: &Corpus| [&c.prose, &c.small, &c.heads, &c.items, &c.names, &c.streets, &c.towns].iter().flat_map(|l| l.iter().map(|s| s.to_string())).collect::<Vec<_>>();
    let grams = |s: &[String]| s.iter().flat_map(|l| { let w: Vec<&str> = l.split_whitespace().collect(); w.windows(4).map(|g| g.join(" ").to_lowercase()).collect::<Vec<_>>() }).collect::<std::collections::HashSet<_>>();
    let (ft, fv) = (flat(&t), flat(&v));
    for l in ft.iter().chain(&fv) { for c in l.chars() { assert!(CHARS.contains(c), "{c:?} is not in the character set"); } }
    assert!(grams(&ft).is_disjoint(&grams(&fv)));
    let words = Words::new("");
    let mut r = Rng::new(11);
    let train: Vec<String> = (0..20_000).map(|_| words.line(&mut r, 75)).collect();
    let shared: Vec<_> = grams(&ft).intersection(&grams(&train)).cloned().collect();
    assert!(shared.is_empty(), "{shared:?}");
}

#[test]
fn pages_are_repeatable() {
    let f = repo_families("fonts");
    let a = scan_document(1, &test_corpus(), &f[1], true, 5, &mut Rng::new(8));
    let b = scan_document(1, &test_corpus(), &f[1], true, 5, &mut Rng::new(8));
    assert!(a.img.to_u8() == b.img.to_u8() && a.truth == b.truth);
}
