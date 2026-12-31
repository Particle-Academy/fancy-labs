//! Turns ideal ink coverage into something like a scan.
use crate::raster::Img;
use crate::rng::Rng;

/// Kinds of damage used in training only, never on the test pages of src/docs.rs.
#[derive(Clone, Debug)]
pub struct Rough {
    pub spread: f32,  // above 0 the ink swells, below 0 it thins
    pub pepper: f32,  // share of pixels turned black or white
    pub bilevel: bool, // stored as pure black and white
}

#[derive(Clone, Debug)]
pub struct Damage {
    pub blur: f32,        // gaussian sigma in pixels
    pub noise: f32,       // sensor noise deviation (0..1 scale)
    pub speckle: f32,     // specks per 100x100 pixels
    pub paper: f32,       // paper brightness
    pub ink: f32,         // ink darkness (contrast), 1 = black
    pub light: f32,       // strength of uneven lighting
    pub fade: f32,        // strength of patchy fading of the ink
    pub jpeg: Option<u32>, // quality 1..100
    pub rough: Option<Rough>,
}
impl Damage {
    pub fn clean(r: &mut Rng) -> Damage {
        Damage { blur: r.range(0.35, 0.6), noise: r.range(0.01, 0.025), speckle: 0.0, paper: r.range(0.94, 0.99), ink: r.range(0.85, 0.95), light: 0.02, fade: 0.0, jpeg: None, rough: None }
    }
    pub fn poor(r: &mut Rng) -> Damage {
        Damage {
            blur: r.range(0.6, 1.0), noise: r.range(0.03, 0.07), speckle: r.range(0.2, 1.2), paper: r.range(0.75, 0.95),
            ink: r.range(0.45, 0.75), light: r.range(0.1, 0.35), fade: r.range(0.1, 0.45), jpeg: Some(r.int(18, 40) as u32), rough: None,
        }
    }
    /// Wider than both, for training.
    pub fn any(r: &mut Rng) -> Damage {
        let hard = r.f();
        let mut u = |a: f32, b: f32| { let q = r.f(); a + (b - a) * q * hard.max(0.05) };
        let (blur, noise, speckle, paper) = (u(0.3, 1.3), u(0.005, 0.1), u(0.0, 1.6), 1.0 - u(0.01, 0.35));
        let (ink, light, fade) = (0.95 - u(0.0, 0.6), u(0.0, 0.45), u(0.0, 0.55));
        let jpeg = if r.chance(0.2 + 0.6 * hard) { Some((90.0 - 75.0 * r.f() * hard.max(0.2)) as u32) } else { None };
        let rough = if r.chance(0.45) {
            Some(Rough { spread: if r.chance(0.6) { r.range(-0.5, 0.9) } else { 0.0 }, pepper: if r.chance(0.3) { r.range(0.0, 0.006) } else { 0.0 }, bilevel: r.chance(0.4) })
        } else { None };
        Damage { blur, noise, speckle, paper, ink, light, fade, jpeg, rough }
    }
}

/// Smooth random field with values in 0..1, one node per `cell` pixels.
fn field(w: usize, h: usize, cell: f32, r: &mut Rng) -> impl Fn(usize, usize) -> f32 {
    let gw = (w as f32 / cell) as usize + 3;
    let gh = (h as f32 / cell) as usize + 3;
    let g: Vec<f32> = (0..gw * gh).map(|_| r.f()).collect();
    move |x, y| {
        let (fx, fy) = (x as f32 / cell, y as f32 / cell);
        let (ix, iy) = (fx as usize, fy as usize);
        let s = |t: f32| t * t * (3.0 - 2.0 * t);
        let (tx, ty) = (s(fx - ix as f32), s(fy - iy as f32));
        let p = iy * gw + ix;
        (g[p] * (1.0 - tx) + g[p + 1] * tx) * (1.0 - ty) + (g[p + gw] * (1.0 - tx) + g[p + gw + 1] * tx) * ty
    }
}

pub fn blur(img: &mut Img, sigma: f32) {
    if sigma < 0.2 { return; }
    let n = (sigma * 3.0).ceil() as usize;
    let mut k: Vec<f32> = (0..=n).map(|i| (-((i * i) as f32) / (2.0 * sigma * sigma)).exp()).collect();
    let s = k[0] + 2.0 * k[1..].iter().sum::<f32>();
    k.iter_mut().for_each(|v| *v /= s);
    let (w, h) = (img.w, img.h);
    let mut t = vec![0.0f32; w * h];
    for y in 0..h {
        let row = &img.px[y * w..(y + 1) * w];
        let out = &mut t[y * w..(y + 1) * w];
        for (x, o) in out.iter_mut().enumerate() { *o = row[x] * k[0]; }
        for i in 1..=n {
            let q = k[i];
            for x in 0..w { out[x] += q * (row[x.saturating_sub(i)] + row[(x + i).min(w - 1)]); }
        }
    }
    for y in 0..h {
        let out = &mut img.px[y * w..(y + 1) * w];
        for (o, v) in out.iter_mut().zip(&t[y * w..]) { *o = v * k[0]; }
        for i in 1..=n {
            let (a, b) = (y.saturating_sub(i) * w, (y + i).min(h - 1) * w);
            let q = k[i];
            for x in 0..w { out[x] += q * (t[a + x] + t[b + x]); }
        }
    }
}

const QTAB: [u8; 64] = [
    16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80, 62,
    18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98, 112, 100, 103, 99,
];
/// Mixes every pixel with the darkest (k > 0) or lightest (k < 0) of its four neighbours and itself.
fn spread(ink: &mut Img, k: f32) {
    let (w, h, s) = (ink.w, ink.h, ink.px.clone());
    for y in 1..h.max(2) - 1 { for x in 1..w.max(2) - 1 {
        let p = y * w + x;
        let n = [s[p], s[p - 1], s[p + 1], s[p - w], s[p + w]];
        let e = n.iter().fold(n[0], |a, b| if k > 0.0 { a.max(*b) } else { a.min(*b) });
        ink.px[p] = s[p] + (e - s[p]) * k.abs();
    } }
}

/// The lossy step of baseline JPEG (8x8 DCT, luminance table, usual quality scaling).
pub fn jpeg(img: &mut Img, quality: u32) {
    let q = quality.clamp(1, 100);
    let scale = if q < 50 { 5000 / q } else { 200 - 2 * q };
    let qt: Vec<f32> = QTAB.iter().map(|&v| ((v as u32 * scale + 50) / 100).clamp(1, 255) as f32).collect();
    let c = [0.353_553_39f32, 0.490_392_64, 0.461_939_77, 0.415_734_81, 0.353_553_39, 0.277_785_12, 0.191_341_72, 0.097_545_16];
    // cos((2x+1)uπ/16) / 2 with the usual normalisation, from the table above.
    let mut m = [[0f32; 8]; 8];
    for u in 0..8 {
        for x in 0..8 {
            let mut k = ((2 * x + 1) * u) % 32;
            if k > 16 { k = 32 - k; }
            let (k, sign) = if k > 8 { (16 - k, -1.0) } else { (k, 1.0) };
            m[u][x] = if u == 0 { c[0] } else if k == 8 { 0.0 } else if k == 0 { sign * 0.5 } else { sign * c[k] };
        }
    }
    let (w, h) = (img.w, img.h);
    for by in (0..h).step_by(8) {
        for bx in (0..w).step_by(8) {
            let mut b = [[0f32; 8]; 8];
            for y in 0..8 {
                for x in 0..8 { b[y][x] = img.px[(by + y).min(h - 1) * w + (bx + x).min(w - 1)] * 255.0 - 128.0; }
            }
            let mut t = [[0f32; 8]; 8];
            for y in 0..8 { for u in 0..8 { let mut s = 0.0; for x in 0..8 { s += b[y][x] * m[u][x]; } t[y][u] = s; } }
            let mut f = [[0f32; 8]; 8];
            for v in 0..8 { for u in 0..8 {
                let mut s = 0.0;
                for y in 0..8 { s += t[y][u] * m[v][y]; }
                let z = qt[v * 8 + u];
                f[v][u] = (s / z).round() * z;
            } }
            for y in 0..8 { for u in 0..8 { let mut s = 0.0; for v in 0..8 { s += f[v][u] * m[v][y]; } t[y][u] = s; } }
            for y in 0..8.min(h - by) { for x in 0..8.min(w - bx) {
                let mut s = 0.0;
                for u in 0..8 { s += t[y][u] * m[u][x]; }
                img.px[(by + y) * w + bx + x] = ((s + 128.0) / 255.0).clamp(0.0, 1.0);
            } }
        }
    }
}

/// `ink` holds coverage 0..1; the result is a grey image with 1 = white.
pub fn scan(mut ink: Img, d: &Damage, dpi: f32, r: &mut Rng) -> Img {
    let (w, h) = (ink.w, ink.h);
    if d.fade > 0.0 {
        let coarse = field(w, h, dpi * 0.8, r);
        let fine = field(w, h, dpi * 0.03, r);
        for y in 0..h { for x in 0..w {
            let p = &mut ink.px[y * w + x];
            if *p > 0.0 { *p *= 1.0 - d.fade * (0.6 * coarse(x, y) + 0.4 * fine(x, y)); }
        } }
    }
    let specks = (d.speckle * (w * h) as f32 / 10_000.0) as usize;
    for _ in 0..specks {
        let (cx, cy, rad, v) = (r.below(w) as i32, r.below(h) as i32, r.range(0.4, 1.0) * dpi / 150.0, r.range(0.3, 1.0));
        let n = rad.ceil() as i32;
        for dy in -n..=n { for dx in -n..=n {
            let (x, y) = (cx + dx, cy + dy);
            if ((dx * dx + dy * dy) as f32) <= rad * rad && x >= 0 && y >= 0 && x < w as i32 && y < h as i32 {
                let p = &mut ink.px[y as usize * w + x as usize];
                *p = p.max(v);
            }
        } }
    }
    blur(&mut ink, d.blur);
    if let Some(q) = &d.rough { if q.spread != 0.0 { spread(&mut ink, q.spread); } }
    let light = field(w, h, (w.max(h) as f32 * 0.6).max(dpi), r);
    for y in 0..h { for x in 0..w {
        let p = &mut ink.px[y * w + x];
        let paper = d.paper * (1.0 - d.light * light(x, y));
        *p = (paper * (1.0 - d.ink * *p) + d.noise * r.gauss()).clamp(0.0, 1.0);
    } }
    if let Some(q) = &d.rough {
        if q.pepper > 0.0 { for p in ink.px.iter_mut() { let t = r.f(); if t < q.pepper { *p = if t < 0.6 * q.pepper { 0.15 } else { 1.0 }; } } }
        if q.bilevel {
            // Cut between the ink and the paper in the middle of the page, as a scanner would.
            let mid = d.paper * (1.0 - 0.5 * d.light) * (1.0 - d.ink * (1.0 - 0.4 * d.fade) * r.range(0.35, 0.6));
            ink.px.iter_mut().for_each(|p| *p = (*p > mid) as u8 as f32);
            return ink;
        }
    }
    if let Some(q) = d.jpeg { jpeg(&mut ink, q); }
    ink
}
